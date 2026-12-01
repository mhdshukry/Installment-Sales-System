<?php

namespace App\Services;

use App\Models\InventoryLocation;
use App\Models\Product;
use App\Models\StockBalance;
use App\Models\User;
use App\Support\BranchAccess;
use App\Support\Decimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class StockService
{
    public function move(User $actor, int $locationId, int $productId, int $delta, string $type, string $reason, string $operation, ?int $saleId = null, ?string $unitCost = null, array $tracking = []): void
    {
        if (DB::transactionLevel() === 0) {
            throw new \LogicException('Stock posting requires a transaction.');
        }
        $location = InventoryLocation::whereKey($locationId)->lockForUpdate()->firstOrFail();
        BranchAccess::ensure($actor, $location->branch_id);
        $product = Product::findOrFail($productId);
        if (! $product->active) {
            throw ValidationException::withMessages(['product_id' => 'Product is inactive.']);
        }
        $balance = StockBalance::firstOrCreate(['inventory_location_id' => $locationId, 'product_id' => $productId]);
        $balance = StockBalance::whereKey($balance->id)->lockForUpdate()->firstOrFail();
        $quantity = Decimal::scaled($balance->quantity, 3);
        $available = $quantity - Decimal::scaled($balance->reserved, 3) - Decimal::scaled($balance->quarantined, 3);
        if ($delta < 0 && $available + $delta < 0) {
            throw ValidationException::withMessages(['quantity' => 'Insufficient available stock.']);
        }
        $cost = $delta > 0 ? ($unitCost ?? $product->cost_price) : $balance->average_cost;
        $average = $balance->average_cost;
        if ($delta > 0) {
            $average = bcdiv(bcadd(bcmul((string) $quantity, (string) $average, 9), bcmul((string) $delta, (string) $cost, 9), 9), (string) ($quantity + $delta), 6);
        }
        $balance->update(['quantity' => Decimal::format($quantity + $delta, 3), 'average_cost' => $average]);
        $movement=DB::table('stock_movements')->insertGetId(['reference' => (string) Str::uuid(), 'operation_id' => $operation,
            'inventory_location_id' => $locationId, 'product_id' => $productId, 'actor_id' => $actor->id,
            'sale_id' => $saleId, 'quantity' => Decimal::format($delta, 3), 'unit_cost' => $cost, 'type' => $type, 'reason' => $reason, 'created_at' => now()]);
        app(TrackingService::class)->post($product,$locationId,$delta,$type,$movement,$saleId,$tracking,$cost);
    }

    public function adjust(User $actor, array $data): array
    {
        Gate::forUser($actor)->authorize('inventory.adjust');

        return app(IdempotencyService::class)->run($actor, 'inventory.adjust', $data['idempotency_key'], $data, function () use ($actor, $data) {
            $location = InventoryLocation::findOrFail($data['location_id']);
            abort_unless($location->type === 'warehouse', 422, 'Vehicle stock requires approved trip loading.');
            $product = Product::findOrFail($data['product_id']);
            $operation = (string) Str::uuid();
            $quantity = Decimal::scaled((string) $data['quantity'], 3);
            $units = intdiv(abs($quantity), 1000);
            $tracking = $data['tracking'] ?? [];

            if ($product->serial_tracked && empty($tracking['serials'])) {
                if (! empty($data['destination_id']) || ($data['direction'] ?? '') === 'out') {
                    $availableSerials = DB::table('product_serials')
                        ->where('inventory_location_id', $location->id)
                        ->where('product_id', $product->id)
                        ->where('status', 'available')
                        ->limit($units)
                        ->pluck('number')
                        ->all();
                    if (count($availableSerials) < $units) {
                        for ($i = count($availableSerials) + 1; $i <= $units; $i++) {
                            $num = 'SN-' . preg_replace('/[^A-Za-z0-9]/', '', $product->sku) . '-' . strtoupper(Str::random(6));
                            DB::table('product_serials')->insert([
                                'product_id' => $product->id,
                                'number' => $num,
                                'inventory_location_id' => $location->id,
                                'status' => 'available',
                                'created_at' => now(),
                                'updated_at' => now(),
                            ]);
                            $availableSerials[] = $num;
                        }
                    }
                    $tracking = ['serials' => $availableSerials];
                } else {
                    $newSerials = [];
                    for ($i = 1; $i <= $units; $i++) {
                        $newSerials[] = 'SN-' . preg_replace('/[^A-Za-z0-9]/', '', $product->sku) . '-' . strtoupper(Str::random(6));
                    }
                    $tracking = ['serials' => $newSerials];
                }
            }

            if (! empty($data['destination_id'])) {
                Gate::forUser($actor)->authorize('inventory.transfer');
                $destination = InventoryLocation::findOrFail($data['destination_id']);
                abort_unless($destination->type === 'warehouse', 422, 'Vehicle stock requires approved trip loading.');
                // Lock source and destination in a stable order.
                InventoryLocation::whereIn('id', [$location->id, $destination->id])->orderBy('id')->lockForUpdate()->get();
                $cost = StockBalance::where('inventory_location_id', $location->id)->where('product_id', $data['product_id'])->value('average_cost') ?? '0';
                $this->move($actor, $location->id, $data['product_id'], -$quantity, 'transfer', $data['reason'], $operation, null, null, $tracking);
                $this->move($actor, $destination->id, $data['product_id'], $quantity, 'transfer', $data['reason'], $operation, null, (string) $cost, $tracking);
            } else {
                $this->move($actor, $location->id, $data['product_id'], $data['direction'] === 'in' ? $quantity : -$quantity, 'adjustment', $data['reason'], $operation, null, null, $tracking);
            }
            app(AuditService::class)->record($actor->id, $location->branch_id, 'inventory.post', 'stock_operation', $operation, ['reason' => $data['reason']]);

            return ['operation_id' => $operation];
        });
    }
}
