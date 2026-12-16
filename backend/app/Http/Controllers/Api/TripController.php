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
        $user = $r->user();
        abort_unless(
            $user && (
                $user->can('trips.view')
                || $user->can('trips.manage')
                || $user->can('trips.approve')
                || $user->can('trips.operate')
                || $user->can('inventory.investigate')
                || $user->can('inventory.approve')
                || $user->can('finance.view')
            ),
            403,
            'This action is unauthorized.'
        );
        $query = BranchAccess::query(Trip::query(), $user)
            ->with(['vehicle', 'route', 'warehouse', 'staff', 'manifest.product']);
        if ($r->filled('branch_id')) {
            $bId = $r->integer('branch_id');
            BranchAccess::ensure($user, $bId);
            $query->where('branch_id', $bId);
        }
        $canViewAllBranchTrips = $user->can('trips.manage')
            || $user->can('trips.approve')
            || $user->can('inventory.approve')
            || $user->can('inventory.investigate')
            || $user->can('finance.view');
        if (! $canViewAllBranchTrips) {
            $query->whereHas('staff', fn ($q) => $q->where('users.id', $user->id));
        }

        $perPage = min(100, max(1, $r->integer('per_page', 50)));
        $paginated = $query->latest('id')->paginate($perPage);
        $this->enrichTripMetrics($paginated->items());

        return $paginated;
    }

    public function show(Request $r, int $id, TripService $service)
    {
        $user = $r->user();
        abort_unless(
            $user && (
                $user->can('trips.view')
                || $user->can('trips.manage')
                || $user->can('trips.approve')
                || $user->can('trips.operate')
                || $user->can('inventory.investigate')
                || $user->can('inventory.approve')
                || $user->can('finance.view')
            ),
            403,
            'This action is unauthorized.'
        );
        $trip = Trip::with([
            'branch',
            'vehicle',
            'route',
            'warehouse',
            'staff.roles',
            'staff.staffProfile',
            'creator',
            'submittedBy',
            'approvedBy',
            'manifest.product.category',
            'manifest.product.brand',
        ])->findOrFail($id);
        $service->access($r->user(), $trip);
        $this->enrichTripMetrics([$trip]);

        $warehouseLocationId = InventoryLocation::where('warehouse_id', $trip->warehouse_id)
            ->where('type', 'warehouse')
            ->value('id');
        if ($warehouseLocationId) {
            $productIds = $trip->manifest->pluck('product_id')->unique()->filter()->values();
            if ($productIds->isNotEmpty()) {
                $balances = DB::table('stock_balances')
                    ->where('inventory_location_id', $warehouseLocationId)
                    ->whereIn('product_id', $productIds)
                    ->get()
                    ->keyBy('product_id');
                foreach ($trip->manifest as $line) {
                    $bal = $balances->get($line->product_id);
                    $available = $bal
                        ? max(0, (float) $bal->quantity - (float) $bal->reserved - (float) $bal->quarantined)
                        : 0;
                    $line->setAttribute('warehouse_available_qty', $available);
                }
            }
        }

        return $trip;
    }

    /**
     * Compute financial, discrepancy, and route-stop metrics for a collection of trips in batched queries.
     *
     * @param array<int, Trip> $trips
     */
    private function enrichTripMetrics(array $trips): void
    {
        if ($trips === []) {
            return;
        }

        $tripIds = collect($trips)->pluck('id')->all();
        $routeIds = collect($trips)->pluck('route_id')->filter()->unique()->values()->all();

        $discCounts = DB::table('trip_discrepancies')
            ->whereIn('trip_id', $tripIds)
            ->selectRaw("trip_id, COUNT(*) as total_count, SUM(CASE WHEN status != 'approved' THEN 1 ELSE 0 END) as pending_count")
            ->groupBy('trip_id')
            ->get()
            ->keyBy('trip_id');

        $salesTotals = DB::table('sales')
            ->whereIn('trip_id', $tripIds)
            ->where('status', 'posted')
            ->selectRaw('trip_id, COALESCE(SUM(total), 0) as sold_total')
            ->groupBy('trip_id')
            ->get()
            ->keyBy('trip_id');

        $collectedTotals = DB::table('sale_payments as sp')
            ->join('sales as s', 's.id', '=', 'sp.sale_id')
            ->whereIn('s.trip_id', $tripIds)
            ->where('s.status', 'posted')
            ->selectRaw('s.trip_id, COALESCE(SUM(sp.amount), 0) as collected_total')
            ->groupBy('s.trip_id')
            ->get()
            ->keyBy('trip_id');

        $tripCollectionTotals = DB::table('installment_payments as ip')
            ->whereIn('ip.trip_id', $tripIds)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('payment_reversals as pr')->whereColumn('pr.installment_payment_id', 'ip.id'))
            ->selectRaw('ip.trip_id, COALESCE(SUM(ip.amount), 0) as installment_collected_total')
            ->groupBy('ip.trip_id')
            ->get()
            ->keyBy('trip_id');

        $visitCounts = DB::table('trip_stop_visits')
            ->whereIn('trip_id', $tripIds)
            ->where('visited', true)
            ->selectRaw('trip_id, COUNT(*) as visited_count')
            ->groupBy('trip_id')
            ->get()
            ->keyBy('trip_id');

        $routeStopCounts = $routeIds !== []
            ? DB::table('route_stops')
                ->whereIn('route_id', $routeIds)
                ->selectRaw('route_id, COUNT(*) as stop_count')
                ->groupBy('route_id')
                ->get()
                ->keyBy('route_id')
            : collect();

        $lastGpsByTrip = DB::table('gps_locations')
            ->whereIn('trip_id', $tripIds)
            ->selectRaw('trip_id, MAX(captured_at) as last_gps_at')
            ->groupBy('trip_id')
            ->get()
            ->keyBy('trip_id');

        foreach ($trips as $trip) {
            $disc = $discCounts->get($trip->id);
            $trip->setAttribute('discrepancies_count', (int) ($disc->total_count ?? 0));
            $trip->setAttribute('discrepancies_pending', (int) ($disc->pending_count ?? 0));

            $loadedValue = (float) ($trip->manifest ?? collect())->sum(
                fn ($line) => (float) ($line->quantity ?? 0) * (float) ($line->product->cash_price ?? 0)
            );
            $soldValue = (float) ($salesTotals->get($trip->id)->sold_total ?? 0);
            $salePaidValue = (float) ($collectedTotals->get($trip->id)->collected_total ?? 0);
            $installmentCollectedValue = (float) ($tripCollectionTotals->get($trip->id)->installment_collected_total ?? 0);
            $collectedValue = $salePaidValue + $installmentCollectedValue;

            $planningStops = is_array($trip->route?->planning['stops'] ?? null)
                ? count($trip->route->planning['stops'])
                : 0;
            $dbStops = (int) ($routeStopCounts->get($trip->route_id)->stop_count ?? 0);
            $totalStops = $planningStops > 0 ? $planningStops : $dbStops;
            $completedStops = (int) ($visitCounts->get($trip->id)->visited_count ?? 0);
            $progressPercent = $totalStops > 0
                ? (int) min(100, round(($completedStops / $totalStops) * 100))
                : 0;

            $lastGpsAt = $lastGpsByTrip->get($trip->id)->last_gps_at ?? null;
            $gpsStatus = 'offline';
            if ($trip->status === 'in_progress' && $lastGpsAt) {
                $ageMinutes = now()->diffInMinutes(\Carbon\Carbon::parse($lastGpsAt));
                $gpsStatus = $ageMinutes <= 15 ? 'online' : 'delayed';
            } elseif ($lastGpsAt) {
                $gpsStatus = 'offline';
            }

            $trip->setAttribute('loaded_value', round($loadedValue, 2));
            $trip->setAttribute('sold_value', round($soldValue, 2));
            $trip->setAttribute('collected_value', round($collectedValue, 2));
            $trip->setAttribute('total_stops', $totalStops);
            $trip->setAttribute('completed_stops', $completedStops);
            $trip->setAttribute('progress_percent', $progressPercent);
            $trip->setAttribute('last_gps_at', $lastGpsAt);
            $trip->setAttribute('gps_status', $gpsStatus);
        }
    }

    public function inventory(Request $r, int $id, TripService $service)
    {
        Gate::authorize('trips.view');
        $trip = Trip::with([
            'manifest.product:id,sku,barcode,name,cash_price,serial_tracked',
            'warehouse:id,name,code,warehouse_type',
            'vehicle:id,registration_number,make,model',
            'route:id,name',
        ])->findOrFail($id);
        $service->access($r->user(), $trip);
        $items = [];
        $unloadingItems = [];
        $latestReconciliation = null;

        $location = InventoryLocation::where('vehicle_id', $trip->vehicle_id)->first();

        if ($trip->status === 'in_progress' && $location) {
            $items = $location->balances()
                ->with('product:id,sku,barcode,name,cash_price,serial_tracked')
                ->where('quantity', '>', 0)
                ->whereIn('product_id', $trip->manifest()->select('product_id'))
                ->get();
        }

        if (in_array($trip->status, ['in_progress', 'end_requested', 'reconciling', 'closed'], true)) {
            $balancesByProduct = $location
                ? $location->balances()
                    ->with('product:id,sku,barcode,name,cash_price,serial_tracked')
                    ->whereIn('product_id', $trip->manifest()->select('product_id'))
                    ->get()
                    ->keyBy('product_id')
                : collect();

            $soldByProduct = DB::table('sale_items as si')
                ->join('sales as s', 's.id', '=', 'si.sale_id')
                ->where('s.trip_id', $trip->id)
                ->where('s.status', 'posted')
                ->groupBy('si.product_id')
                ->selectRaw('si.product_id, COALESCE(SUM(si.quantity), 0) as sold_qty')
                ->pluck('sold_qty', 'product_id');

            $reportedDamagesByProduct = DB::table('trip_transit_damages')
                ->where('trip_id', $trip->id)
                ->groupBy('product_id')
                ->selectRaw('product_id, COALESCE(SUM(quantity), 0) as damaged_qty')
                ->pluck('damaged_qty', 'product_id');

            $latestReconciliation = DB::table('unload_reconciliations')
                ->where('trip_id', $trip->id)
                ->orderByDesc('id')
                ->first();

            $unloadLinesByProduct = $latestReconciliation
                ? DB::table('unload_lines')
                    ->where('unload_reconciliation_id', $latestReconciliation->id)
                    ->get()
                    ->keyBy('product_id')
                : collect();

            $serialsByProduct = $location
                ? DB::table('product_serials')
                    ->where('inventory_location_id', $location->id)
                    ->where('status', 'available')
                    ->get()
                    ->groupBy('product_id')
                    ->map(fn ($rows) => $rows->pluck('number')->values()->all())
                : collect();

            foreach ($trip->manifest as $line) {
                $pid = (int) $line->product_id;
                $bal = $balancesByProduct->get($pid);
                $loadedQty = (float) ($line->quantity ?? 0);
                $soldQty = (float) ($soldByProduct->get($pid) ?? 0);
                $vehicleQty = $bal ? max(0.0, (float) $bal->quantity) : max(0.0, $loadedQty - $soldQty);
                $reportedDamaged = (float) ($reportedDamagesByProduct->get($pid) ?? 0);
                $unloadLine = $unloadLinesByProduct->get($pid);

                $expectedQty = $unloadLine ? (float) $unloadLine->expected : $vehicleQty;
                $countedQty = $unloadLine ? (float) $unloadLine->counted : $expectedQty;
                $damagedQty = $unloadLine ? (float) $unloadLine->damaged : min($expectedQty, $reportedDamaged);

                $unloadingItems[] = [
                    'product_id' => $pid,
                    'product' => $line->product,
                    'loaded_qty' => $loadedQty,
                    'sold_qty' => $soldQty,
                    'expected_qty' => $expectedQty,
                    'counted_qty' => $countedQty,
                    'damaged_qty' => $damagedQty,
                    'damage_reason' => $unloadLine?->reason ?? ($reportedDamaged > 0 ? 'Driver reported in-transit damage' : null),
                    'serials' => $serialsByProduct->get($pid, []),
                ];
            }

            if ($location) {
                $manifestIds = $trip->manifest->pluck('product_id')->map(fn ($idVal) => (int) $idVal)->all();
                $extraBalances = $location->balances()
                    ->with('product:id,sku,barcode,name,cash_price,serial_tracked')
                    ->where('quantity', '>', 0)
                    ->whereNotIn('product_id', $manifestIds ?: [0])
                    ->get();
                foreach ($extraBalances as $eb) {
                    $pid = (int) $eb->product_id;
                    $qty = (float) $eb->quantity;
                    $unloadingItems[] = [
                        'product_id' => $pid,
                        'product' => $eb->product,
                        'loaded_qty' => $qty,
                        'sold_qty' => (float) ($soldByProduct->get($pid) ?? 0),
                        'expected_qty' => $qty,
                        'counted_qty' => $qty,
                        'damaged_qty' => 0.0,
                        'damage_reason' => null,
                        'serials' => $serialsByProduct->get($pid, []),
                    ];
                }
            }
        }

        $discrepanciesTotal = (int) DB::table('trip_discrepancies')->where('trip_id', $trip->id)->count();
        $discrepanciesPending = (int) DB::table('trip_discrepancies')
            ->where('trip_id', $trip->id)
            ->where('status', '<>', 'approved')
            ->count();
        $pendingCashHandovers = (int) DB::table('cash_transfers')
            ->where('trip_id', $trip->id)
            ->where('status', 'pending_approval')
            ->count();

        return [
            'trip_id' => $trip->id,
            'status' => $trip->status,
            'warehouse_name' => $trip->warehouse?->name,
            'vehicle_registration' => $trip->vehicle?->registration_number,
            'route_name' => $trip->route?->name,
            'opening_mileage' => $trip->opening_mileage,
            'closing_mileage' => $trip->closing_mileage,
            'gate_pass' => $trip->gate_pass,
            'unloading_meta' => $trip->unloading_meta,
            'has_unload_submission' => $latestReconciliation !== null,
            'unload_status' => $latestReconciliation?->status,
            'discrepancies_total' => $discrepanciesTotal,
            'discrepancies_pending' => $discrepanciesPending,
            'pending_cash_handovers' => $pendingCashHandovers,
            'sellable_items' => $items,
            'unloading_items' => $unloadingItems,
        ];
    }

    public function store(Request $r, TripService $service)
    {
        $data = $r->validate(['vehicle_id' => 'required|integer|exists:vehicles,id', 'warehouse_id' => 'required|integer|exists:warehouses,id', 'route_id' => 'required|integer|exists:routes,id',
            'scheduled_date' => 'required|date_format:Y-m-d|after_or_equal:today', 'staff_ids' => 'required|array|min:1|max:20', 'staff_ids.*' => 'required|integer|distinct|exists:users,id',
            'gate_pass' => 'nullable|array', 'idempotency_key' => 'required|uuid']);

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
        if (in_array($action, ['load', 'submit'])) {
            $rules['gate_pass'] = 'nullable|array';
        }
        if (in_array($action, ['load', 'unload'])) {
            $rules += ['items' => $action === 'load' ? 'required|array|min:1|max:100' : 'present|array|max:100', 'items.*.product_id' => 'required|integer|distinct|exists:products,id',
                'items.*.quantity' => $action === 'load' ? 'required|numeric|gt:0|max:100000|decimal:0,3' : 'required|numeric|min:0|max:100000|decimal:0,3'];
            $rules += \App\Support\TrackingRules::for('items.*.tracking');
            if($action==='unload') $rules += ['items.*.damaged'=>'sometimes|numeric|min:0|max:100000|decimal:0,3','items.*.reason'=>'nullable|string|max:2000','unloading_meta'=>'nullable|array']+\App\Support\TrackingRules::for('items.*.damaged_tracking');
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
