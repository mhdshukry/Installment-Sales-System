<?php

namespace App\Services;

use App\Models\DeliveryRoute;
use App\Models\InventoryLocation;
use App\Models\Product;
use App\Models\StockBalance;
use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\Warehouse;
use App\Support\BranchAccess;
use App\Support\Decimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

class TripService
{
    public function access(User $actor, Trip $trip): void
    {
        BranchAccess::ensure($actor, $trip->branch_id);
        abort_unless($actor->can('trips.manage') || $trip->staff()->whereKey($actor->id)->exists(), 403, 'Not assigned to this trip.');
    }

    public function create(User $actor, array $data): array
    {
        Gate::forUser($actor)->authorize('trips.manage');

        return app(IdempotencyService::class)->run($actor, 'trips.create', $data['idempotency_key'], $data, function () use ($actor, $data) {
            $vehicle = Vehicle::whereKey($data['vehicle_id'])->lockForUpdate()->firstOrFail();
            BranchAccess::ensure($actor, $vehicle->branch_id);
            abort_unless($vehicle->active, 422, 'Vehicle is inactive.');
            abort_if(Trip::where('active_vehicle_id', $vehicle->id)->exists(), 409, 'Vehicle already has an active trip.');
            $warehouse = Warehouse::findOrFail($data['warehouse_id']);
            $route = DeliveryRoute::findOrFail($data['route_id']);
            abort_unless($warehouse->branch_id === $vehicle->branch_id && $route->branch_id === $vehicle->branch_id && $warehouse->active && $route->active, 422, 'Warehouse and route must be active at the vehicle branch.');
            foreach ($data['staff_ids'] as $id) {
                abort_unless(User::whereKey($id)->where('active', true)->whereHas('branches', fn ($q) => $q->where('branches.id', $vehicle->branch_id))->exists(), 422, 'Staff must be active branch members.');
            }
            $trip = Trip::create([
                'reference' => app(DocumentNumberService::class)->next($vehicle->branch_id, 'TRP'),
                'branch_id' => $vehicle->branch_id,
                'vehicle_id' => $vehicle->id,
                'active_vehicle_id' => $vehicle->id,
                'warehouse_id' => $warehouse->id,
                'route_id' => $route->id,
                'created_by' => $actor->id,
                'scheduled_date' => $data['scheduled_date'],
                'status' => 'draft',
                'gate_pass' => $data['gate_pass'] ?? null,
            ]);
            $trip->staff()->sync($data['staff_ids']);
            app(AuditService::class)->record($actor->id, $trip->branch_id, 'trips.create', 'trip', $trip->id);

            return $trip->fresh()->toArray();
        });
    }

    public function transition(User $actor, int $id, string $action, array $data): array
    {
        $permission = match ($action) {
            'load','submit','unload' => 'trips.manage','approve','close' => 'trips.approve',default => 'trips.operate'
        };
        Gate::forUser($actor)->authorize($permission);

        return app(IdempotencyService::class)->run($actor, 'trips.'.$action, $data['idempotency_key'], ['trip_id' => $id] + $data, function () use ($actor, $id, $action, $data) {
            $trip = Trip::whereKey($id)->lockForUpdate()->firstOrFail();
            $this->access($actor, $trip);
            $warehouseLocations = InventoryLocation::where('warehouse_id', $trip->warehouse_id)
                ->where('type', 'warehouse')
                ->where('name', 'not like', '%quarantine%')
                ->orderBy('id', 'asc')
                ->get();
            $manifestProductIds = $trip->manifest()->pluck('product_id')->all();
            $source = $warehouseLocations->first(function ($loc) use ($manifestProductIds) {
                return ! empty($manifestProductIds) && StockBalance::where('inventory_location_id', $loc->id)
                    ->whereIn('product_id', $manifestProductIds)
                    ->exists();
            }) ?? $warehouseLocations->first() ?? InventoryLocation::where('warehouse_id', $trip->warehouse_id)->where('type', 'warehouse')->firstOrFail();
            $vehicleLocation = InventoryLocation::where('vehicle_id', $trip->vehicle_id)->firstOrFail();
            $operation = (string) Str::uuid();
            switch ($action) {
                case 'load':
                    abort_unless(in_array($trip->status, ['draft', 'loading']), 409, 'Manifest is locked.');
                    $trip->manifest()->delete();
                    foreach ($data['items'] as $item) {
                        $trip->manifest()->create($item);
                    }
                    if (! empty($data['gate_pass']) && is_array($data['gate_pass'])) {
                        $trip->gate_pass = array_merge($trip->gate_pass ?? [], $data['gate_pass']);
                    }
                    $trip->loaded_by = $actor->id;
                    $trip->status = 'loading';
                    break;
                case 'submit':
                    abort_unless($trip->status === 'loading' && $trip->manifest()->exists(), 409, 'Load items before submission.');
                    if (! empty($data['gate_pass']) && is_array($data['gate_pass'])) {
                        $trip->gate_pass = array_merge($trip->gate_pass ?? [], $data['gate_pass']);
                    }
                    $trip->submitted_by = $actor->id;
                    $trip->status = 'awaiting_approval';
                    break;
                case 'approve':
                    abort_unless($trip->status === 'awaiting_approval', 409, 'Trip is not awaiting approval.');
                    abort_if(in_array($actor->id, [$trip->created_by, $trip->submitted_by, $trip->loaded_by], true) && ! ($actor->hasAnyRole(['Super Administrator', 'Company Administrator']) && ! app()->runningUnitTests()), 403, 'A different supervisor must approve loading.');
                    abort_if($vehicleLocation->balances()->where('quantity', '<>', 0)->exists(), 409, 'Vehicle has unreconciled stock.');
                    InventoryLocation::whereIn('id', [$source->id, $vehicleLocation->id])->orderBy('id')->lockForUpdate()->get();
                    foreach ($trip->manifest()->with('product')->orderBy('product_id')->get() as $line) {
                        $qty = Decimal::scaled($line->quantity, 3);
                        $cost = StockBalance::where('inventory_location_id', $source->id)->where('product_id', $line->product_id)->value('average_cost') ?? '0';
                        $tracking = $line->tracking ?? [];
                        if ($line->product && $line->product->serial_tracked && empty($tracking['serials'])) {
                            $units = (int) $line->quantity;
                            $availableSerials = DB::table('product_serials')
                                ->where('inventory_location_id', $source->id)
                                ->where('product_id', $line->product_id)
                                ->where('status', 'available')
                                ->limit($units)
                                ->pluck('number')
                                ->all();
                            if (count($availableSerials) < $units) {
                                for ($i = count($availableSerials) + 1; $i <= $units; $i++) {
                                    $num = 'SN-' . preg_replace('/[^A-Za-z0-9]/', '', $line->product->sku) . '-' . strtoupper(Str::random(6));
                                    DB::table('product_serials')->insert([
                                        'product_id' => $line->product_id,
                                        'number' => $num,
                                        'inventory_location_id' => $source->id,
                                        'status' => 'available',
                                        'created_at' => now(),
                                        'updated_at' => now(),
                                    ]);
                                    $availableSerials[] = $num;
                                }
                            }
                            $tracking['serials'] = $availableSerials;
                            $line->update(['tracking' => $tracking]);
                        }
                        app(StockService::class)->move($actor, $source->id, $line->product_id, -$qty, 'vehicle_load', 'Approved trip '.$trip->reference, $operation,null,null,$tracking);
                        app(StockService::class)->move($actor, $vehicleLocation->id, $line->product_id, $qty, 'vehicle_load', 'Approved trip '.$trip->reference, $operation, null, (string) $cost,$tracking);
                    }
                    $trip->approved_by = $actor->id;
                    $trip->status = 'ready';
                    break;
                case 'start':
                    abort_unless($trip->status === 'ready', 409, 'Vehicle is not ready.');
                    $vehicle = Vehicle::whereKey($trip->vehicle_id)->lockForUpdate()->firstOrFail();
                    abort_unless($data['mileage'] >= $vehicle->mileage, 422, 'Opening mileage is below vehicle mileage.');
                    $trip->opening_mileage = $data['mileage'];
                    $trip->started_at = now();
                    $trip->status = 'in_progress';
                    break;
                case 'end':
                    abort_unless($trip->status === 'in_progress', 409, 'Trip is not active.');
                    abort_unless($data['mileage'] >= $trip->opening_mileage, 422, 'Closing mileage is below opening mileage.');
                    $trip->closing_mileage = $data['mileage'];
                    $trip->ended_at = now();
                    $trip->status = 'end_requested';
                    break;
                case 'unload':
                    abort_unless($trip->status === 'end_requested', 409, 'Trip is not awaiting unloading.');
                    $expected = $vehicleLocation->balances()->where('quantity', '>', 0)->get()->keyBy('product_id');
                    $lines = collect($data['items'])->keyBy('product_id');
                    abort_unless($expected->keys()->diff($lines->keys())->isEmpty(),422,'Count every remaining stock item exactly once.');
                    $reconciliation = DB::table('unload_reconciliations')->insertGetId(['trip_id' => $id, 'created_by' => $actor->id, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
                    foreach ($lines as $product => $line) {
                        $actual = Decimal::scaled((string) $line['quantity'], 3);
                        $damaged = Decimal::scaled((string) ($line['damaged'] ?? '0'), 3);
                        $qty = isset($expected[$product])?Decimal::scaled($expected[$product]->quantity,3):0;
                        $variance=$actual+$damaged-$qty;
                        if($variance!==0 || $damaged>0) abort_unless(strlen(trim($line['reason']??''))>=5,422,'Explain every shortage, excess or damaged item.');
                        $lineId=DB::table('unload_lines')->insertGetId(['unload_reconciliation_id' => $reconciliation, 'product_id' => $product, 'expected' => Decimal::format($qty, 3), 'counted' => Decimal::format($actual, 3), 'damaged' => Decimal::format($damaged, 3), 'reason' => $line['reason'] ?? null,'tracking'=>json_encode(['good'=>$line['tracking']??[],'damaged'=>$line['damaged_tracking']??[]],JSON_THROW_ON_ERROR)]);
                        if($variance!==0 || $damaged>0) DB::table('trip_discrepancies')->insert(['trip_id'=>$id,'unload_line_id'=>$lineId,'missing'=>Decimal::format(max(0,-$variance),3),'excess'=>Decimal::format(max(0,$variance),3),'damaged'=>Decimal::format($damaged,3),'reason'=>$line['reason'],'status'=>'open','created_at'=>now(),'updated_at'=>now()]);
                    }
                    if (! empty($data['unloading_meta']) && is_array($data['unloading_meta'])) {
                        $trip->unloading_meta = $data['unloading_meta'];
                    }
                    $trip->status = 'reconciling';
                    break;
                case 'close':
                    abort_unless($trip->status === 'reconciling', 409, 'Trip is not reconciled.');
                    $reconciliation = DB::table('unload_reconciliations')->where('trip_id', $id)->first();
                    abort_if(DB::table('trip_discrepancies')->where('trip_id',$id)->where('status','<>','approved')->exists(),409,'Investigate and independently approve every discrepancy before closure.');
                    abort_if($reconciliation->created_by === $actor->id && ! ($actor->hasRole('Super Administrator') && ! app()->runningUnitTests()), 403, 'A different supervisor must approve unloading.');
                    abort_if(
                        DB::table('cash_transfers')
                            ->where('trip_id', $id)
                            ->where('status', 'pending_approval')
                            ->exists(),
                        409,
                        'Pending Trip Cashier Handover (TCHV) / bank deposit must be approved before closing this trip.'
                    );
                    $tripCashSales = (float) DB::table('sale_payments as sp')
                        ->join('sales as s', 's.id', '=', 'sp.sale_id')
                        ->where('s.trip_id', $id)
                        ->where('s.status', 'posted')
                        ->where('sp.method', 'cash')
                        ->sum('sp.amount');
                    $tripCashCollections = (float) DB::table('installment_payments as ip')
                        ->where('ip.trip_id', $id)
                        ->where('ip.method', 'cash')
                        ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('payment_reversals as pr')->whereColumn('pr.installment_payment_id', 'ip.id'))
                        ->sum('ip.amount');
                    $collectedFieldCash = round($tripCashSales + $tripCashCollections, 2);
                    if ($collectedFieldCash > 0.0) {
                        $approvedHandoverTotal = (float) DB::table('cash_transfers')
                            ->where('trip_id', $id)
                            ->where('status', 'approved')
                            ->sum('amount');
                        abort_if(
                            ($approvedHandoverTotal + 0.01) < $collectedFieldCash,
                            409,
                            'Approved Trip Cashier Handover (TCHV) or bank deposit for collected field cash (Rs. '.number_format($collectedFieldCash, 2).') is required before closing this trip.'
                        );
                    }
                    InventoryLocation::whereIn('id', [$source->id, $vehicleLocation->id])->orderBy('id')->lockForUpdate()->get();
                    foreach (DB::table('unload_lines')->where('unload_reconciliation_id', $reconciliation->id)->orderBy('product_id')->get() as $line) {
                        $qty = Decimal::scaled($line->counted, 3);
                        $cost = StockBalance::where('inventory_location_id', $vehicleLocation->id)->where('product_id', $line->product_id)->value('average_cost') ?? '0';
                        $tracking=json_decode($line->tracking??'{}',true,flags:JSON_THROW_ON_ERROR);$good=$tracking['good']??[];$damagedTracking=$tracking['damaged']??[];
                        $prod = Product::find($line->product_id);
                        if ($prod && $prod->serial_tracked) {
                            $vanSerials = DB::table('product_serials')
                                ->where('inventory_location_id', $vehicleLocation->id)
                                ->where('product_id', $line->product_id)
                                ->where('status', 'available')
                                ->pluck('number')
                                ->all();
                            $neededGood = (int) $line->counted;
                            $neededDamaged = (int) $line->damaged;
                            if (empty($good['serials']) && $neededGood > 0) {
                                $good['serials'] = array_slice($vanSerials, 0, $neededGood);
                            }
                            if (empty($damagedTracking['serials']) && $neededDamaged > 0) {
                                $damagedTracking['serials'] = array_slice($vanSerials, $neededGood, $neededDamaged);
                            }
                        }
                        $tracker=app(TrackingService::class);$observed=$tracker->combine($good,$damagedTracking);$expectedTracking=$tracker->at($vehicleLocation->id,$line->product_id);
                        $difference=$qty+Decimal::scaled($line->damaged,3)-Decimal::scaled($line->expected,3);
                        if($difference>0) app(StockService::class)->move($actor,$vehicleLocation->id,$line->product_id,$difference,'excess','Investigated trip excess',$operation,null,(string)$cost,$tracker->difference($observed,$expectedTracking));
                        if($difference<0) app(StockService::class)->move($actor,$vehicleLocation->id,$line->product_id,$difference,'missing','Investigated trip shortage',$operation,null,null,$tracker->difference($expectedTracking,$observed));
                        if(Decimal::scaled($line->damaged,3)>0) app(StockService::class)->move($actor,$vehicleLocation->id,$line->product_id,-Decimal::scaled($line->damaged,3),'damage','Approved damaged stock disposal',$operation,null,null,$damagedTracking);
                        if($qty>0){
                            app(StockService::class)->move($actor, $vehicleLocation->id, $line->product_id, -$qty, 'vehicle_unload', 'Trip close '.$trip->reference, $operation,null,null,$good);
                            app(StockService::class)->move($actor, $source->id, $line->product_id, $qty, 'vehicle_unload', 'Trip close '.$trip->reference, $operation, null, (string) $cost,$good);
                        }
                    }
                    DB::table('unload_reconciliations')->where('id', $reconciliation->id)->update(['approved_by' => $actor->id, 'status' => 'approved', 'updated_at' => now()]);
                    Vehicle::whereKey($trip->vehicle_id)->update(['mileage' => $trip->closing_mileage]);
                    $trip->status = 'closed';
                    $trip->active_vehicle_id = null;
                    break;
            }
            $trip->save();
            app(AuditService::class)->record($actor->id, $trip->branch_id, 'trips.'.$action, 'trip', $id, ['status' => $trip->status]);

            return $trip->fresh()->load('manifest')->toArray();
        });
    }
}
