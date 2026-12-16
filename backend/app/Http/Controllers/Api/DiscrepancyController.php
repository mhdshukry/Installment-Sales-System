<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Trip;
use App\Services\AuditService;
use App\Services\IdempotencyService;
use App\Services\TripService;
use App\Support\BranchAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class DiscrepancyController extends Controller
{
    public function all(Request $r)
    {
        $user = $r->user();
        abort_unless(
            $user && ($user->can('trips.view') || $user->can('inventory.investigate') || $user->can('inventory.approve') || $user->can('finance.view')),
            403,
            'This action is unauthorized.'
        );

        $query = DB::table('trip_discrepancies as d')
            ->join('trips as t', 't.id', '=', 'd.trip_id')
            ->leftJoin('vehicles as v', 'v.id', '=', 't.vehicle_id')
            ->leftJoin('unload_lines as ul', 'ul.id', '=', 'd.unload_line_id')
            ->leftJoin('products as p', 'p.id', '=', 'ul.product_id')
            ->leftJoin('users as u1', 'u1.id', '=', 'd.investigated_by')
            ->leftJoin('users as u2', 'u2.id', '=', 'd.approved_by')
            ->select(
                'd.*',
                't.reference as trip_reference',
                't.scheduled_date',
                't.status as trip_status',
                'v.registration_number as vehicle_reg',
                'p.name as product_name',
                'p.sku as product_sku',
                'u1.name as investigator_name',
                'u2.name as approver_name'
            );

        if (! $r->user()->hasRole('Super Administrator')) {
            $query->whereIn('t.branch_id', $r->user()->branches()->select('branches.id'));
        }

        if ($r->filled('branch_id')) {
            $bId = (int) $r->query('branch_id');
            BranchAccess::ensure($r->user(), $bId);
            $query->where('t.branch_id', $bId);
        }

        if ($r->filled('trip_id')) {
            $query->where('d.trip_id', (int) $r->query('trip_id'));
        }

        if ($r->filled('status')) {
            $query->where('d.status', (string) $r->query('status'));
        }

        return $query->latest('d.id')->paginate($r->integer('per_page', 50));
    }

    public function show(Request $r, int $id)
    {
        $user = $r->user();
        abort_unless(
            $user && ($user->can('trips.view') || $user->can('inventory.investigate') || $user->can('inventory.approve') || $user->can('finance.view')),
            403,
            'This action is unauthorized.'
        );

        $row = DB::table('trip_discrepancies as d')
            ->join('trips as t', 't.id', '=', 'd.trip_id')
            ->leftJoin('branches as b', 'b.id', '=', 't.branch_id')
            ->leftJoin('warehouses as w', 'w.id', '=', 't.warehouse_id')
            ->leftJoin('routes as r', 'r.id', '=', 't.route_id')
            ->leftJoin('vehicles as v', 'v.id', '=', 't.vehicle_id')
            ->leftJoin('unload_lines as ul', 'ul.id', '=', 'd.unload_line_id')
            ->leftJoin('unload_reconciliations as ur', 'ur.id', '=', 'ul.unload_reconciliation_id')
            ->leftJoin('products as p', 'p.id', '=', 'ul.product_id')
            ->leftJoin('users as u1', 'u1.id', '=', 'd.investigated_by')
            ->leftJoin('users as u2', 'u2.id', '=', 'd.approved_by')
            ->leftJoin('users as ur_maker', 'ur_maker.id', '=', 'ur.created_by')
            ->leftJoin('users as ur_checker', 'ur_checker.id', '=', 'ur.approved_by')
            ->where('d.id', $id)
            ->select(
                'd.*',
                't.reference as trip_reference',
                't.branch_id',
                't.warehouse_id',
                't.route_id',
                't.vehicle_id',
                't.scheduled_date',
                't.status as trip_status',
                't.opening_mileage',
                't.closing_mileage',
                't.started_at',
                't.ended_at',
                'b.name as branch_name',
                'w.name as warehouse_name',
                'w.code as warehouse_code',
                'r.name as route_name',
                'r.code as route_code',
                'v.registration_number as vehicle_reg',
                'v.make as vehicle_make',
                'v.model as vehicle_model',
                'ul.product_id',
                'ul.expected as expected_qty',
                'ul.counted as counted_qty',
                'ul.damaged as line_damaged_qty',
                'ul.reason as unload_line_reason',
                'ul.tracking as unload_tracking',
                'ur.status as reconciliation_status',
                'ur_maker.name as reconciliation_created_by_name',
                'ur_checker.name as reconciliation_approved_by_name',
                'p.name as product_name',
                'p.sku as product_sku',
                'p.barcode as product_barcode',
                'p.cash_price as product_cash_price',
                'u1.name as investigator_name',
                'u2.name as approver_name'
            )
            ->first();

        abort_unless($row, 404, 'Discrepancy record not found.');

        $trip = Trip::findOrFail((int) $row->trip_id);
        app(TripService::class)->access($r->user(), $trip);

        $tracking = null;
        if (! empty($row->unload_tracking)) {
            $decoded = json_decode((string) $row->unload_tracking, true);
            if (is_array($decoded)) {
                $tracking = $decoded;
            }
        }

        $auditEvents = DB::table('audit_events as a')
            ->leftJoin('users as u', 'u.id', '=', 'a.actor_id')
            ->where('a.subject_type', 'discrepancy')
            ->where('a.subject_id', (string) $id)
            ->select('a.id', 'a.action', 'a.created_at', 'u.name as actor_name')
            ->orderByDesc('a.id')
            ->get();

        $payload = (array) $row;
        unset($payload['unload_tracking']);
        $payload['tracking'] = $tracking;
        $payload['audit_events'] = $auditEvents;

        return response()->json($payload);
    }

    public function index(Request $r, int $id)
    {
        $user = $r->user();
        abort_unless(
            $user && ($user->can('trips.view') || $user->can('inventory.investigate') || $user->can('inventory.approve') || $user->can('finance.view')),
            403,
            'This action is unauthorized.'
        );
        $trip = Trip::findOrFail($id);
        app(TripService::class)->access($r->user(), $trip);

        return DB::table('trip_discrepancies as d')
            ->leftJoin('unload_lines as ul', 'ul.id', '=', 'd.unload_line_id')
            ->leftJoin('products as p', 'p.id', '=', 'ul.product_id')
            ->leftJoin('users as u1', 'u1.id', '=', 'd.investigated_by')
            ->leftJoin('users as u2', 'u2.id', '=', 'd.approved_by')
            ->where('d.trip_id', $id)
            ->select(
                'd.*',
                'p.name as product_name',
                'p.sku as product_sku',
                'u1.name as investigator_name',
                'u2.name as approver_name'
            )
            ->orderBy('d.id')
            ->get();
    }

    public function investigate(Request $r, int $id, IdempotencyService $keys)
    {
        return $this->act($r, $id, 'investigate', $keys);
    }

    public function approve(Request $r, int $id, IdempotencyService $keys)
    {
        return $this->act($r, $id, 'approve', $keys);
    }

    public function act(Request $r, int $id, string $action, IdempotencyService $keys)
    {
        Gate::authorize($action === 'investigate' ? 'inventory.investigate' : 'inventory.approve');
        $data = $r->validate([
            'idempotency_key' => 'required|uuid',
            'investigation' => $action === 'investigate' ? 'required|string|min:10|max:4000' : 'sometimes|string|max:4000',
        ]);

        return $keys->run($r->user(), 'discrepancy.'.$action, $data['idempotency_key'], ['id' => $id] + $data, function () use ($r, $id, $action, $data) {
            $row = DB::table('trip_discrepancies')->where('id', $id)->lockForUpdate()->first();
            abort_unless($row, 404);
            $trip = Trip::findOrFail($row->trip_id);
            app(TripService::class)->access($r->user(), $trip);
            abort_unless($trip->status === 'reconciling', 409, 'Trip is not reconciling.');

            if ($action === 'investigate') {
                abort_unless($row->status === 'open', 409, 'Discrepancy already investigated.');
                $changes = [
                    'investigation' => $data['investigation'],
                    'investigated_by' => $r->user()->id,
                    'status' => 'investigated',
                ];
            } else {
                abort_unless($row->status === 'investigated', 409, 'Investigation is required.');
                $maker = DB::table('unload_reconciliations')->where('trip_id', $trip->id)->value('created_by');
                abort_if(
                    in_array($r->user()->id, [$maker, $row->investigated_by], true) && ! $r->user()->hasRole('Super Administrator'),
                    403,
                    'An independent supervisor must approve the investigation.'
                );
                $changes = [
                    'approved_by' => $r->user()->id,
                    'status' => 'approved',
                ];
            }

            DB::table('trip_discrepancies')->where('id', $id)->update($changes + ['updated_at' => now()]);
            app(AuditService::class)->record($r->user()->id, $trip->branch_id, 'discrepancy.'.$action, 'discrepancy', $id);

            return ['id' => $id, 'status' => $changes['status']];
        });
    }
}
