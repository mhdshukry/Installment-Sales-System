<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\InventoryLocation;
use App\Models\Trip;
use App\Services\TripService;
use App\Services\AuditService;
use App\Support\BranchAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class TripController extends Controller
{
    public function index(Request $r)
    {
        Gate::authorize('trips.view');
        $query = BranchAccess::query(Trip::query(), $r->user())
            ->with(['vehicle', 'route', 'warehouse', 'staff', 'manifest.product']);
        if ($r->filled('branch_id')) {
            $bId = $r->integer('branch_id');
            BranchAccess::ensure($r->user(), $bId);
            $query->where('branch_id', $bId);
        }
        if (! $r->user()->can('trips.manage')) {
            $query->whereHas('staff', fn ($q) => $q->where('users.id', $r->user()->id));
        }

        $paginated = $query->latest('id')->paginate(50);
        $tripIds = collect($paginated->items())->pluck('id')->all();

        if ($tripIds !== []) {
            $discCounts = \Illuminate\Support\Facades\DB::table('trip_discrepancies')
                ->whereIn('trip_id', $tripIds)
                ->selectRaw("trip_id, COUNT(*) as total_count, SUM(CASE WHEN status != 'approved' THEN 1 ELSE 0 END) as pending_count")
                ->groupBy('trip_id')
                ->get()
                ->keyBy('trip_id');

            foreach ($paginated->items() as $trip) {
                $row = $discCounts->get($trip->id);
                $trip->setAttribute('discrepancies_count', (int) ($row->total_count ?? 0));
                $trip->setAttribute('discrepancies_pending', (int) ($row->pending_count ?? 0));
            }
        }

        return $paginated;
    }

    public function show(Request $r, int $id, TripService $service)
    {
        Gate::authorize('trips.view');
        $trip = Trip::with(['vehicle', 'route', 'warehouse', 'staff', 'manifest.product'])->findOrFail($id);
        $service->access($r->user(), $trip);

        return $trip;
    }

    public function inventory(Request $r, int $id, TripService $service)
    {
        Gate::authorize('trips.view');
        $trip = Trip::findOrFail($id);
        $service->access($r->user(), $trip);
        $items = [];
        if ($trip->status === 'in_progress') {
            $location = InventoryLocation::where('vehicle_id', $trip->vehicle_id)->firstOrFail();
            $items = $location->balances()->with('product:id,sku,name,cash_price')->where('quantity', '>', 0)->whereIn('product_id', $trip->manifest()->select('product_id'))->get();
        }

        return ['trip_id' => $trip->id, 'status' => $trip->status, 'sellable_items' => $items];
    }

    public function store(Request $r, TripService $service)
    {
        $data = $r->validate(['vehicle_id' => 'required|integer|exists:vehicles,id', 'warehouse_id' => 'required|integer|exists:warehouses,id', 'route_id' => 'required|integer|exists:routes,id',
            'scheduled_date' => 'required|date_format:Y-m-d|after_or_equal:today', 'staff_ids' => 'required|array|min:1|max:20', 'staff_ids.*' => 'required|integer|distinct|exists:users,id', 'idempotency_key' => 'required|uuid']);

        return response()->json($service->create($r->user(), $data), 201);
    }

    public function update(Request $r, int $id, TripService $service)
    {
        Gate::authorize('trips.manage');
        $data = $r->validate(['scheduled_date' => 'required|date_format:Y-m-d|after_or_equal:today']);

        return DB::transaction(function () use ($r, $id, $service, $data) {
            $trip = Trip::whereKey($id)->lockForUpdate()->firstOrFail();
            $service->access($r->user(), $trip);
            abort_unless(in_array($trip->status, ['draft', 'planned'], true), 409, 'Only draft or planned trips can be rescheduled.');
            $trip->scheduled_date = $data['scheduled_date'];
            $trip->save();
            app(AuditService::class)->record($r->user()->id, $trip->branch_id, 'trips.reschedule', 'trip', $trip->id, $data);

            return $trip->fresh()->load(['vehicle', 'route', 'warehouse', 'staff']);
        });
    }

    public function transition(Request $r, int $id, string $action, TripService $service)
    {
        $rules = ['idempotency_key' => 'required|uuid'];
        if (in_array($action, ['start', 'end'])) {
            $rules['mileage'] = 'required|integer|min:0|max:99999999';
        }
        if (in_array($action, ['load', 'unload'])) {
            $rules += ['items' => $action === 'load' ? 'required|array|min:1|max:100' : 'present|array|max:100', 'items.*.product_id' => 'required|integer|distinct|exists:products,id',
                'items.*.quantity' => $action === 'load' ? 'required|numeric|gt:0|max:100000|decimal:0,3' : 'required|numeric|min:0|max:100000|decimal:0,3'];
            $rules += \App\Support\TrackingRules::for('items.*.tracking');
            if($action==='unload') $rules += ['items.*.damaged'=>'sometimes|numeric|min:0|max:100000|decimal:0,3','items.*.reason'=>'nullable|string|max:2000']+\App\Support\TrackingRules::for('items.*.damaged_tracking');
        }

        return response()->json($service->transition($r->user(), $id, $action, $r->validate($rules)));
    }

    public function destroy(Request $r, int $id)
    {
        Gate::authorize('trips.manage');
        $trip = Trip::findOrFail($id);
        BranchAccess::ensure($r->user(), (int) $trip->branch_id);
        abort_unless(in_array($trip->status, ['draft', 'planned']), 422, 'Only draft or planned trips can be deleted.');

        DB::transaction(function () use ($trip) {
            $trip->manifest()->delete();
            DB::table('trip_staff')->where('trip_id', $trip->id)->delete();
            $trip->delete();
        });

        return response()->json(['message' => 'Trip deleted successfully.']);
    }

    public function transitDamages(Request $r, int $id, TripService $service)
    {
        Gate::authorize('trips.view');
        $trip = Trip::findOrFail($id);
        $service->access($r->user(), $trip);

        $damages = DB::table('trip_transit_damages as td')
            ->join('products as p', 'p.id', '=', 'td.product_id')
            ->leftJoin('users as u', 'u.id', '=', 'td.reported_by')
            ->where('td.trip_id', $trip->id)
            ->select('td.*', 'p.name as product_name', 'p.sku as product_sku', 'u.name as reporter_name')
            ->latest('td.id')
            ->get();

        return response()->json(['data' => $damages]);
    }

    public function logTransitDamage(Request $r, int $id, TripService $service)
    {
        Gate::authorize('trips.view');
        $trip = Trip::findOrFail($id);
        $service->access($r->user(), $trip);

        $data = $r->validate([
            'product_id' => 'required|integer|exists:products,id',
            'quantity' => 'required|numeric|gt:0|max:100000',
            'reason' => 'required|string|min:5|max:2000',
            'serial_number' => 'nullable|string|max:100',
        ]);

        $damage = DB::transaction(function () use ($r, $trip, $data) {
            $recordId = DB::table('trip_transit_damages')->insertGetId([
                'trip_id' => $trip->id,
                'product_id' => $data['product_id'],
                'reported_by' => $r->user()->id,
                'quantity' => $data['quantity'],
                'serial_number' => $data['serial_number'] ?? null,
                'reason' => $data['reason'],
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            app(AuditService::class)->record($r->user()->id, $trip->branch_id, 'trip.transit_damage', 'trip', $trip->id, [
                'damage_id' => $recordId,
                'product_id' => $data['product_id'],
                'quantity' => $data['quantity'],
                'reason' => $data['reason'],
            ]);

            return DB::table('trip_transit_damages')->where('id', $recordId)->first();
        });

        return response()->json($damage, 201);
    }
}
