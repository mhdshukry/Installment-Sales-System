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
            $location = InventoryLocation::with('warehouse')->findOrFail($data['location_id']);
            BranchAccess::ensure($actor, $location->branch_id);
            abort_unless($location->type === 'warehouse', 422, 'Adjustments require a warehouse.');
            if (! empty($data['destination_id'])) {
                Gate::forUser($actor)->authorize('inventory.transfer');
                $destination = InventoryLocation::with('warehouse')->findOrFail($data['destination_id']);
                BranchAccess::ensure($actor, $destination->branch_id);
                abort_unless($destination->type === 'warehouse', 422, 'Transfers require warehouses.');
                $data['source_role'] = $location->facilityRole();
                $data['destination_role'] = $destination->facilityRole();
                $data['transfer_batch_key'] = $data['idempotency_key'];
            }
            $this->reserveAndValidatePayload($data);
            $reference = (string) Str::uuid();
            $id = DB::table('stock_adjustment_requests')->insertGetId(['reference' => $reference, 'branch_id' => $location->branch_id, 'created_by' => $actor->id,
                'payload' => json_encode($data, JSON_THROW_ON_ERROR), 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
            app(AuditService::class)->record($actor->id, $location->branch_id, 'inventory.propose', 'stock_adjustment', $id);

            return ['id' => $id, 'reference' => $reference, 'status' => 'pending'];
        });
    }

    public function proposeTransferBatch(User $actor, array $data): array
    {
        Gate::forUser($actor)->authorize('inventory.transfer');

        return app(IdempotencyService::class)->run($actor, 'inventory.transfer.batch', $data['idempotency_key'], $data, function () use ($actor, $data) {
            $location = InventoryLocation::with('warehouse')->findOrFail($data['location_id']);
            BranchAccess::ensure($actor, $location->branch_id);
            abort_unless($location->type === 'warehouse', 422, 'Transfers require fixed showroom/warehouse facilities.');

            $destination = InventoryLocation::with('warehouse')->findOrFail($data['destination_id']);
            BranchAccess::ensure($actor, $destination->branch_id);
            abort_unless($destination->type === 'warehouse', 422, 'Transfers require fixed showroom/warehouse facilities.');

            $sourceRole = $location->facilityRole();
            $destinationRole = $destination->facilityRole();

            $items = $data['items'];
            $productIds = array_map(fn ($item) => (int) $item['product_id'], $items);
            $products = Product::whereIn('id', $productIds)->get()->keyBy('id');
            $balances = StockBalance::where('inventory_location_id', $location->id)
                ->whereIn('product_id', $productIds)
                ->lockForUpdate()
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
                $this->validateTrackingForProposal($product, (int) $location->id, $requested, true, $item['tracking'] ?? []);
            }

            $created = [];
            $totalLines = count($items);
            foreach ($items as $idx => $item) {
                $subPayload = [
                    'location_id' => (int) $data['location_id'],
                    'destination_id' => (int) $data['destination_id'],
                    'source_role' => $sourceRole,
                    'destination_role' => $destinationRole,
                    'transfer_batch_key' => $data['idempotency_key'],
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

                $balance = $balances->get((int) $item['product_id']);
                if ($balance) {
                    $requested = Decimal::scaled((string) $item['quantity'], 3);
                    $balance->update([
                        'reserved' => Decimal::format(Decimal::scaled($balance->reserved, 3) + $requested, 3),
                    ]);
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
            $payload = json_decode($request->payload, true, flags: JSON_THROW_ON_ERROR);
            $this->releaseReservation($payload);
            $result = app(StockService::class)->adjust($actor, $payload, true);
            DB::table('stock_adjustment_requests')->where('id', $id)->update(['approved_by' => $actor->id, 'status' => 'approved', 'updated_at' => now()]);

            return $result + ['request_id' => $id, 'status' => 'approved'];
        });
    }

    public function reject(User $actor, int $id, ?string $reason = null): array
    {
        Gate::forUser($actor)->authorize('inventory.approve');

        return DB::transaction(function () use ($actor, $id, $reason) {
            $request = DB::table('stock_adjustment_requests')->where('id', $id)->lockForUpdate()->first();
            abort_unless($request, 404);
            BranchAccess::ensure($actor, $request->branch_id);
            abort_unless($request->status === 'pending', 409, 'Request already processed.');

            $payload = json_decode($request->payload, true, flags: JSON_THROW_ON_ERROR);
            $this->releaseReservation($payload);
            if ($reason !== null && trim($reason) !== '') {
                $payload['rejection_reason'] = trim($reason);
            }

            DB::table('stock_adjustment_requests')->where('id', $id)->update([
                'approved_by' => $actor->id,
                'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
                'status' => 'rejected',
                'updated_at' => now(),
            ]);

            app(AuditService::class)->record($actor->id, $request->branch_id, 'inventory.reject', 'stock_adjustment', $id, ['reason' => $reason]);

            return ['request_id' => $id, 'status' => 'rejected'];
        });
    }

    public function approveBatch(User $actor, array $ids, string $key): array
    {
        Gate::forUser($actor)->authorize('inventory.approve');

        return app(IdempotencyService::class)->run($actor, 'inventory.transfer.batch_approve', $key, ['ids' => $ids], function () use ($actor, $ids, $key) {
            $results = [];
            foreach (array_values(array_unique(array_map('intval', $ids))) as $idx => $id) {
                $results[] = $this->approve($actor, $id, $this->deriveSubUuid($key, $idx));
            }

            return ['count' => count($results), 'approved' => $results];
        });
    }

    public function rejectBatch(User $actor, array $ids, ?string $reason = null): array
    {
        Gate::forUser($actor)->authorize('inventory.approve');

        return DB::transaction(function () use ($actor, $ids, $reason) {
            $results = [];
            foreach (array_values(array_unique(array_map('intval', $ids))) as $id) {
                $results[] = $this->reject($actor, $id, $reason);
            }

            return ['count' => count($results), 'rejected' => $results];
        });
    }

    public function reReserveForUpdate(array $oldPayload, array $newPayload): void
    {
        $this->releaseReservation($oldPayload);
        $this->reserveAndValidatePayload($newPayload);
    }

    private function requiresOutboundReservation(array $payload): bool
    {
        return ! empty($payload['destination_id']) || ($payload['direction'] ?? 'out') === 'out';
    }

    private function reserveAndValidatePayload(array $payload): void
    {
        $product = Product::findOrFail((int) $payload['product_id']);
        if (! $product->active) {
            throw ValidationException::withMessages(['product_id' => 'Product is inactive.']);
        }
        $isOutbound = $this->requiresOutboundReservation($payload);
        $requested = Decimal::scaled((string) $payload['quantity'], 3);
        $locationId = (int) $payload['location_id'];

        $this->validateTrackingForProposal($product, $locationId, $requested, $isOutbound, $payload['tracking'] ?? []);

        if (! $isOutbound) {
            return;
        }

        $balance = StockBalance::firstOrCreate([
            'inventory_location_id' => $locationId,
            'product_id' => $product->id,
        ]);
        $balance = StockBalance::whereKey($balance->id)->lockForUpdate()->firstOrFail();
        $available = Decimal::scaled($balance->quantity, 3) - Decimal::scaled($balance->reserved, 3) - Decimal::scaled($balance->quarantined, 3);
        if ($requested <= 0 || $requested > $available) {
            $availUnits = number_format(max(0, $available) / 1000, 3, '.', '');
            throw ValidationException::withMessages([
                'quantity' => ["Insufficient available stock for {$product->name} ({$product->sku}). Available: {$availUnits}."],
            ]);
        }

        $balance->update([
            'reserved' => Decimal::format(Decimal::scaled($balance->reserved, 3) + $requested, 3),
        ]);
    }

    private function releaseReservation(array $payload): void
    {
        if (! $this->requiresOutboundReservation($payload)) {
            return;
        }
        $locationId = (int) ($payload['location_id'] ?? 0);
        $productId = (int) ($payload['product_id'] ?? 0);
        if (! $locationId || ! $productId) {
            return;
        }
        $balance = StockBalance::where('inventory_location_id', $locationId)
            ->where('product_id', $productId)
            ->lockForUpdate()
            ->first();
        if (! $balance) {
            return;
        }
        $requested = Decimal::scaled((string) ($payload['quantity'] ?? 0), 3);
        $nextReserved = max(0, Decimal::scaled($balance->reserved, 3) - $requested);
        $balance->update(['reserved' => Decimal::format($nextReserved, 3)]);
    }

    private function validateTrackingForProposal(Product $product, int $locationId, int $requestedScaled, bool $isOutbound, array $tracking): void
    {
        if ($product->serial_tracked) {
            $serials = $tracking['serials'] ?? [];
            if ($requestedScaled % 1000 !== 0 || count($serials) !== intdiv($requestedScaled, 1000) || count(array_unique($serials)) !== count($serials)) {
                throw ValidationException::withMessages([
                    'tracking' => ["{$product->name} ({$product->sku}) requires one unique serial number per unit."],
                ]);
            }
            if ($isOutbound && $serials !== []) {
                $existingCount = DB::table('product_serials')
                    ->where('product_id', $product->id)
                    ->where('inventory_location_id', $locationId)
                    ->where('status', 'available')
                    ->whereIn('number', $serials)
                    ->count();
                if ($existingCount !== count($serials)) {
                    throw ValidationException::withMessages([
                        'tracking' => ["One or more selected serials for {$product->name} are unavailable at origin location."],
                    ]);
                }
            }
        } elseif ($product->batch_tracked) {
            $batches = $tracking['batches'] ?? [];
            $sum = 0;
            $seen = [];
            foreach ($batches as $entry) {
                $num = (string) ($entry['number'] ?? '');
                $qtyScaled = Decimal::scaled((string) ($entry['quantity'] ?? 0), 3);
                if ($num === '' || $qtyScaled <= 0 || in_array($num, $seen, true)) {
                    throw ValidationException::withMessages([
                        'tracking' => ["Batch allocations for {$product->name} must be positive and unique."],
                    ]);
                }
                $seen[] = $num;
                $sum += $qtyScaled;
                if ($isOutbound) {
                    $batchAvail = DB::table('batch_balances as bb')
                        ->join('product_batches as pb', 'pb.id', '=', 'bb.product_batch_id')
                        ->where('pb.product_id', $product->id)
                        ->where('pb.number', $num)
                        ->where('bb.inventory_location_id', $locationId)
                        ->value('bb.quantity');
                    if (Decimal::scaled((string) ($batchAvail ?? 0), 3) < $qtyScaled) {
                        throw ValidationException::withMessages([
                            'tracking' => ["Insufficient stock in batch {$num} for {$product->name}."],
                        ]);
                    }
                }
            }
            if ($sum !== $requestedScaled) {
                throw ValidationException::withMessages([
                    'tracking' => ["Batch allocations for {$product->name} must equal the movement quantity."],
                ]);
            }
        }
    }
}
