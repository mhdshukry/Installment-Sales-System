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

class StockApprovalService
{
    public function propose(User $actor, array $data): array
    {
        Gate::forUser($actor)->authorize('inventory.adjust');

        return app(IdempotencyService::class)->run($actor, 'inventory.propose', $data['idempotency_key'], $data, function () use ($actor, $data) {
            $location = InventoryLocation::findOrFail($data['location_id']);
            BranchAccess::ensure($actor, $location->branch_id);
            abort_unless($location->type === 'warehouse', 422, 'Adjustments require a warehouse.');
            if (! empty($data['destination_id'])) {
                $destination = InventoryLocation::findOrFail($data['destination_id']);
                BranchAccess::ensure($actor, $destination->branch_id);
                abort_unless($destination->type === 'warehouse', 422, 'Transfers require warehouses.');
            }
            $reference = (string) Str::uuid();
            $id = DB::table('stock_adjustment_requests')->insertGetId(['reference' => $reference, 'branch_id' => $location->branch_id, 'created_by' => $actor->id,
                'payload' => json_encode($data, JSON_THROW_ON_ERROR), 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
            app(AuditService::class)->record($actor->id, $location->branch_id, 'inventory.propose', 'stock_adjustment', $id);

            return ['id' => $id, 'reference' => $reference, 'status' => 'pending'];
        });
    }

    public function proposeTransferBatch(User $actor, array $data): array
    {
        Gate::forUser($actor)->authorize('inventory.adjust');
        Gate::forUser($actor)->authorize('inventory.transfer');

        return app(IdempotencyService::class)->run($actor, 'inventory.transfer.batch', $data['idempotency_key'], $data, function () use ($actor, $data) {
            $location = InventoryLocation::findOrFail($data['location_id']);
            BranchAccess::ensure($actor, $location->branch_id);
            abort_unless($location->type === 'warehouse', 422, 'Transfers require warehouses.');

            $destination = InventoryLocation::findOrFail($data['destination_id']);
            BranchAccess::ensure($actor, $destination->branch_id);
            abort_unless($destination->type === 'warehouse', 422, 'Transfers require warehouses.');

            $items = $data['items'];
            $productIds = array_map(fn ($item) => (int) $item['product_id'], $items);
            $products = Product::whereIn('id', $productIds)->get()->keyBy('id');
            $balances = StockBalance::where('inventory_location_id', $location->id)
                ->whereIn('product_id', $productIds)
                ->get()
                ->keyBy('product_id');

            foreach ($items as $item) {
                $pid = (int) $item['product_id'];
                $product = $products->get($pid);
                if (! $product || ! $product->active) {
                    throw ValidationException::withMessages([
                        'items' => ["Product #{$pid} is inactive or missing."],
                    ]);
                }
                $balance = $balances->get($pid);
                $available = $balance
                    ? Decimal::scaled($balance->quantity, 3) - Decimal::scaled($balance->reserved, 3) - Decimal::scaled($balance->quarantined, 3)
                    : 0;
                $requested = Decimal::scaled((string) $item['quantity'], 3);
                if ($requested <= 0 || $requested > $available) {
                    $availUnits = number_format(max(0, $available) / 1000, 3, '.', '');
                    throw ValidationException::withMessages([
                        'items' => ["Insufficient available stock for {$product->name} ({$product->sku}). Available: {$availUnits}."],
                    ]);
                }
            }

            $created = [];
            $totalLines = count($items);
            foreach ($items as $idx => $item) {
                $subPayload = [
                    'location_id' => (int) $data['location_id'],
                    'destination_id' => (int) $data['destination_id'],
                    'product_id' => (int) $item['product_id'],
                    'quantity' => $item['quantity'],
                    'direction' => 'out',
                    'reason' => $totalLines > 1
                        ? "{$data['reason']} [Line ".($idx + 1)."/{$totalLines}]"
                        : $data['reason'],
                    'idempotency_key' => $this->deriveSubUuid($data['idempotency_key'], $idx),
                ];
                if (! empty($item['tracking'])) {
                    $subPayload['tracking'] = $item['tracking'];
                }

                $reference = (string) Str::uuid();
                $id = DB::table('stock_adjustment_requests')->insertGetId([
                    'reference' => $reference,
                    'branch_id' => $location->branch_id,
                    'created_by' => $actor->id,
                    'payload' => json_encode($subPayload, JSON_THROW_ON_ERROR),
                    'status' => 'pending',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                app(AuditService::class)->record($actor->id, $location->branch_id, 'inventory.propose', 'stock_adjustment', $id);
                $created[] = ['id' => $id, 'reference' => $reference, 'product_id' => (int) $item['product_id'], 'status' => 'pending'];
            }

            return [
                'count' => count($created),
                'requests' => $created,
            ];
        });
    }

    private function deriveSubUuid(string $seedUuid, int $index): string
    {
        $hash = substr(sha1($seedUuid.':'.$index), 0, 32);

        return sprintf(
            '%s-%s-4%s-%s-%s',
            substr($hash, 0, 8),
            substr($hash, 8, 4),
            substr($hash, 13, 3),
            dechex((hexdec(substr($hash, 16, 2)) & 0x3f) | 0x80).substr($hash, 18, 2),
            substr($hash, 20, 12)
        );
    }

    public function approve(User $actor, int $id, string $key): array
    {
        Gate::forUser($actor)->authorize('inventory.approve');

        return app(IdempotencyService::class)->run($actor, 'inventory.approve', $key, ['request_id' => $id], function () use ($actor, $id) {
            $request = DB::table('stock_adjustment_requests')->where('id', $id)->lockForUpdate()->first();
            abort_unless($request, 404);
            BranchAccess::ensure($actor, $request->branch_id);
            abort_if($request->created_by === $actor->id, 403, 'Maker cannot approve their own stock adjustment.');
            abort_unless($request->status === 'pending', 409, 'Request already processed.');
            $result = app(StockService::class)->adjust($actor, json_decode($request->payload, true, flags: JSON_THROW_ON_ERROR));
            DB::table('stock_adjustment_requests')->where('id', $id)->update(['approved_by' => $actor->id, 'status' => 'approved', 'updated_at' => now()]);

            return $result + ['request_id' => $id, 'status' => 'approved'];
        });
    }

    public function reject(User $actor, int $id, ?string $reason = null): array
    {
        Gate::forUser($actor)->authorize('inventory.approve');

        $request = DB::table('stock_adjustment_requests')->where('id', $id)->lockForUpdate()->first();
        abort_unless($request, 404);
        BranchAccess::ensure($actor, $request->branch_id);
        abort_unless($request->status === 'pending', 409, 'Request already processed.');

        DB::table('stock_adjustment_requests')->where('id', $id)->update([
            'approved_by' => $actor->id,
            'status' => 'rejected',
            'updated_at' => now(),
        ]);

        app(AuditService::class)->record($actor->id, $request->branch_id, 'inventory.reject', 'stock_adjustment', $id, ['reason' => $reason]);

        return ['request_id' => $id, 'status' => 'rejected'];
    }
}
