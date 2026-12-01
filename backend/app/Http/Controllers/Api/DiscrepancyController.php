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
        Gate::authorize('trips.view');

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

    public function index(Request $r, int $id)
    {
        Gate::authorize('trips.view');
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
