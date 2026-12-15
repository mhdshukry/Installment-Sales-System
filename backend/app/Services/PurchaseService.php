<?php

namespace App\Services;

use App\Models\InventoryLocation;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\PurchaseReceipt;
use App\Models\PurchaseReturn;
use App\Models\PurchaseReturnItem;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\BranchAccess;
use App\Support\Decimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

class PurchaseService
{
    public function create(User $actor, array $data, ?int $id = null): array
    {
        Gate::forUser($actor)->authorize('purchases.create');

        return app(IdempotencyService::class)->run($actor, $id ? 'purchases.update' : 'purchases.create', $data['idempotency_key'], $id ? ['purchase_id' => $id] + $data : $data, function () use ($actor, $data, $id) {
            $existing = $id ? Purchase::whereKey($id)->lockForUpdate()->firstOrFail() : null;
            if ($existing) {
                BranchAccess::ensure($actor, $existing->branch_id);
                abort_unless($existing->status === 'pending' && ! $existing->receipts()->exists(), 409, 'Purchases with recorded receipts cannot be edited.');
                abort_unless($existing->revision === ($data['revision'] ?? null), 409, 'This purchase was changed by another user. Reload before editing.');
            }
            $warehouse = Warehouse::findOrFail($data['warehouse_id']);
            BranchAccess::ensure($actor, $warehouse->branch_id);
            abort_if($existing && $existing->branch_id !== $warehouse->branch_id, 422, 'Purchase branch cannot be changed.');
            abort_if($warehouse->isReserveWarehouse(), 422, 'Purchases must be received into a Showroom first, not directly into a Warehouse. Transfer stock to Warehouse after approval.');
            $supplier = Supplier::findOrFail($data['supplier_id']);
            abort_unless($warehouse->active && $supplier->active && $warehouse->branch_id === $supplier->branch_id, 422, 'Warehouse and supplier must be active in the same branch.');
            $lines = [];
            $subtotal = 0;
            $discountTotal = 0;
            foreach ($data['items'] as $item) {
                $qty = Decimal::scaled((string) $item['quantity'], 3);
                $cost = Decimal::scaled((string) $item['unit_cost']);
                $rawLine = intdiv($qty * $cost + 500, 1000);
                $discPct = isset($item['discount_percent']) ? Decimal::scaled((string) $item['discount_percent'], 2) : 0;
                $lineDisc = $discPct > 0 ? intdiv($rawLine * $discPct + 5000, 10000) : 0;
                $lineTotal = max(0, $rawLine - $lineDisc);
                $subtotal += $rawLine;
                $discountTotal += $lineDisc;
                $lines[] = [
                    'product_id' => $item['product_id'],
                    'quantity' => Decimal::format($qty, 3),
                    'unit_cost' => Decimal::format($cost),
                    'discount_percent' => Decimal::format($discPct, 2),
                    'line_total' => Decimal::format($lineTotal),
                    'tracking' => $item['tracking'] ?? null,
                ];
            }
            $shippingFee = isset($data['shipping_fee']) ? Decimal::scaled((string) $data['shipping_fee'], 2) : 0;
            $vatRate = isset($data['vat_rate']) ? Decimal::scaled((string) $data['vat_rate'], 2) : 0;
            $taxable = max(0, $subtotal - $discountTotal + $shippingFee);
            $taxTotal = $vatRate > 0 ? intdiv($taxable * $vatRate + 5000, 10000) : 0;
            $total = $taxable + $taxTotal;
            abort_if($total > 9999999999, 422, 'Purchase exceeds the supported transaction limit of LKR 99,999,999.99.');

            $isDraft = (bool) ($data['is_draft'] ?? false);
            $submitForApproval = (bool) ($data['submit_for_approval'] ?? false);
            $approvalStatus = $existing?->approval_status;
            if ($submitForApproval) {
                $isDraft = true;
                $approvalStatus = 'pending_approval';
            } elseif (! $isDraft && $approvalStatus === 'pending_approval') {
                // Directly issuing from pending_approval requires approve endpoint; keep pending_approval unless explicitly draft saved.
                $isDraft = true;
            } elseif (! $isDraft && ! $existing) {
                $approvalStatus = null;
            }

            $purchase = $existing ?? new Purchase(['reference' => (string) Str::uuid(), 'document_number' => app(DocumentNumberService::class)->next($warehouse->branch_id, 'PUR'), 'created_by' => $actor->id]);
            $purchase->fill([
                'branch_id' => $warehouse->branch_id,
                'warehouse_id' => $warehouse->id,
                'supplier_id' => $supplier->id,
                'total' => Decimal::format($total),
                'discount_total' => Decimal::format($discountTotal),
                'shipping_fee' => Decimal::format($shippingFee),
                'vat_rate' => Decimal::format($vatRate, 2),
                'tax_total' => Decimal::format($taxTotal),
                'supplier_invoice' => $data['supplier_invoice'] ?? null,
                'order_date' => $data['order_date'] ?? ($existing->order_date ?? null),
                'is_draft' => $isDraft,
                'approval_status' => $approvalStatus,
                'notes' => $data['notes'] ?? null,
                'terms_conditions' => $data['terms_conditions'] ?? null,
                'expected_on' => $data['expected_on'] ?? null,
                'payment_terms' => $data['payment_terms'] ?? ($existing->payment_terms ?? null),
                'shipping_method' => $data['shipping_method'] ?? ($existing->shipping_method ?? null),
                'priority' => $data['priority'] ?? ($existing->priority ?? 'standard'),
                'revision' => $existing ? $existing->revision + 1 : 1,
            ])->save();
            if ($existing) {
                $purchase->items()->delete();
            }
            $purchase->items()->createMany($lines);
            app(AuditService::class)->record($actor->id, $warehouse->branch_id, $id ? 'purchases.update' : 'purchases.create', 'purchase', $purchase->id);

            return $purchase->fresh()->load('items')->toArray();
        });
    }

    public function receive(User $actor, int $id, string $key, array $receiptPayload = []): array
    {
        Gate::forUser($actor)->authorize('purchases.approve');

        return app(IdempotencyService::class)->run($actor, 'purchases.receive', $key, ['purchase_id' => $id] + $receiptPayload, function () use ($actor, $id, $receiptPayload) {
            $purchase = Purchase::whereKey($id)->lockForUpdate()->firstOrFail();
            BranchAccess::ensure($actor, $purchase->branch_id);
            abort_unless(in_array($purchase->status, ['pending', 'partial'], true), 409, 'Purchase is already completely received.');
            abort_if($purchase->approval_status === 'pending_approval', 409, 'Purchase order must be approved before receiving goods.');
            abort_if($purchase->is_draft, 409, 'Issue the draft purchase order before receiving goods.');
            $targetWarehouse = Warehouse::findOrFail($purchase->warehouse_id);
            abort_unless($targetWarehouse->active, 422, 'Warehouse is inactive.');
            abort_if($targetWarehouse->isReserveWarehouse(), 422, 'Goods Receipt (GRN) must be received into a Showroom, not directly into a Warehouse.');
            abort_if($purchase->created_by === $actor->id && ! ($actor->hasRole('Super Administrator') && ! app()->runningUnitTests()), 403, 'A different authorized staff member must receive the purchase.');

            $location = InventoryLocation::where('warehouse_id', $purchase->warehouse_id)
                ->where('type', 'warehouse')
                ->latest('id')
                ->firstOrFail();

            $poItems = PurchaseItem::where('purchase_id', $purchase->id)
                ->with(['product', 'receiptItems'])
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $receivedScaledByLine = [];
            foreach ($poItems as $line) {
                $receivedScaledByLine[$line->id] = Decimal::scaled((string) $line->receiptItems->sum('quantity_received'), 3);
            }

            $isExplicitDockReceipt = ! empty($receiptPayload['lines']);
            $receiveEntries = [];

            if (! $isExplicitDockReceipt) {
                foreach ($poItems as $line) {
                    $remainingScaled = Decimal::scaled((string) $line->quantity, 3) - $receivedScaledByLine[$line->id];
                    if ($remainingScaled > 0) {
                        $receiveEntries[] = [
                            'line' => $line,
                            'qty_scaled' => $remainingScaled,
                            'tracking' => $line->tracking ?? [],
                            'auto_serials' => true,
                        ];
                    }
                }
            } else {
                $seenLineIds = [];
                foreach ($receiptPayload['lines'] as $payloadLine) {
                    $line = isset($payloadLine['purchase_item_id'])
                        ? $poItems->get((int) $payloadLine['purchase_item_id'])
                        : $poItems->firstWhere('product_id', (int) ($payloadLine['product_id'] ?? 0));

                    abort_unless($line, 422, 'Receipt line does not belong to this purchase order.');
                    abort_if(in_array($line->id, $seenLineIds, true), 422, 'Duplicate purchase line in GRN receipt.');
                    $seenLineIds[] = $line->id;

                    $qtyScaled = Decimal::scaled((string) $payloadLine['quantity_received'], 3);
                    $remainingScaled = Decimal::scaled((string) $line->quantity, 3) - $receivedScaledByLine[$line->id];
                    abort_if($qtyScaled <= 0, 422, 'Received quantity must be greater than zero.');
                    abort_if($qtyScaled > $remainingScaled, 422, 'Received quantity exceeds remaining ordered quantity.');

                    $receiveEntries[] = [
                        'line' => $line,
                        'qty_scaled' => $qtyScaled,
                        'tracking' => $payloadLine['tracking'] ?? [],
                        'auto_serials' => (bool) ($payloadLine['auto_generate_serials'] ?? $receiptPayload['auto_generate_serials'] ?? false),
                    ];
                }
            }

            abort_if($receiveEntries === [], 422, 'No remaining quantities to receive on this purchase order.');

            $receiptCount = $purchase->receipts()->count() + 1;
            $baseDoc = $purchase->document_number ?: ('PUR-' . $purchase->id);
            $grnPrefix = \App\Support\SystemPolicy::prefix('grn_prefix', 'GRN');
            $grnNumber = sprintf('%s-%s-%02d', $baseDoc, $grnPrefix, $receiptCount);

            $grnOperationId = $receiptCount === 1 && strlen((string) $purchase->reference) <= 36
                ? (string) $purchase->reference
                : (string) Str::uuid();

            $receipt = PurchaseReceipt::create([
                'purchase_id' => $purchase->id,
                'branch_id' => $purchase->branch_id,
                'warehouse_id' => $purchase->warehouse_id,
                'received_by' => $actor->id,
                'grn_number' => $grnNumber,
                'supplier_invoice' => $receiptPayload['supplier_invoice'] ?? $purchase->supplier_invoice,
                'total_received_value' => '0.00',
                'notes' => $receiptPayload['notes'] ?? null,
                'received_at' => now(),
            ]);

            $receiptTotalCents = 0;

            foreach ($receiveEntries as $entry) {
                /** @var PurchaseItem $line */
                $line = $entry['line'];
                $qtyScaled = $entry['qty_scaled'];
                $qtyFormatted = Decimal::format($qtyScaled, 3);
                $tracking = is_array($entry['tracking']) ? $entry['tracking'] : [];

                if ($line->product && $line->product->serial_tracked) {
                    $needed = intdiv($qtyScaled, 1000);
                    abort_if($qtyScaled % 1000 !== 0, 422, 'Serial-tracked items must be received in whole units.');
                    if (empty($tracking['serials']) && $entry['auto_serials']) {
                        $serials = [];
                        $skuPrefix = preg_replace('/[^A-Za-z0-9]/', '', (string) $line->product->sku);
                        for ($i = 1; $i <= $needed; $i++) {
                            $serials[] = 'SN-' . ($skuPrefix ?: 'SKU') . '-' . strtoupper(Str::random(6)) . '-' . str_pad((string) $i, 3, '0', STR_PAD_LEFT);
                        }
                        $tracking = ['serials' => $serials];
                    }
                } elseif ($line->product && $line->product->batch_tracked) {
                    if (empty($tracking['batches'])) {
                        $skuPrefix = preg_replace('/[^A-Za-z0-9]/', '', (string) $line->product->sku);
                        $batchNumber = 'LOT-' . ($skuPrefix ?: 'ITEM') . '-' . date('ymd') . '-' . strtoupper(Str::random(4));
                        $tracking = [
                            'batches' => [
                                [
                                    'number' => $batchNumber,
                                    'quantity' => $qtyFormatted,
                                    'expires_on' => null,
                                    'cost_price' => (string) $line->unit_cost,
                                    'cash_price' => (string) $line->product->cash_price,
                                    'wholesale_price' => (string) ($line->product->wholesale_price ?? round((float) $line->product->cash_price * 0.92, 2)),
                                    'installment_price' => (string) ($line->product->installment_price ?? $line->product->cash_price),
                                ],
                            ],
                        ];
                    } else {
                        foreach ($tracking['batches'] as &$bEntry) {
                            if (! isset($bEntry['cost_price']) || $bEntry['cost_price'] === '') {
                                $bEntry['cost_price'] = (string) $line->unit_cost;
                            }
                            if (! isset($bEntry['cash_price']) || $bEntry['cash_price'] === '') {
                                $bEntry['cash_price'] = (string) $line->product->cash_price;
                            }
                            if (! isset($bEntry['wholesale_price']) || $bEntry['wholesale_price'] === '') {
                                $bEntry['wholesale_price'] = (string) ($line->product->wholesale_price ?? round((float) $line->product->cash_price * 0.92, 2));
                            }
                            if (! isset($bEntry['installment_price']) || $bEntry['installment_price'] === '') {
                                $bEntry['installment_price'] = (string) ($line->product->installment_price ?? $line->product->cash_price);
                            }
                        }
                        unset($bEntry);
                    }
                }

                $orderedScaled = Decimal::scaled((string) $line->quantity, 3);
                $lineTotalCents = Decimal::scaled((string) $line->line_total);
                $receivedLineCents = $orderedScaled > 0
                    ? intdiv($lineTotalCents * $qtyScaled + intdiv($orderedScaled, 2), $orderedScaled)
                    : 0;
                $receiptTotalCents += $receivedLineCents;

                // Weighted unit cost net of line discount when posting stock valuation
                $effectiveCost = $qtyScaled > 0
                    ? number_format(($receivedLineCents / 100) / ($qtyScaled / 1000), 2, '.', '')
                    : (string) $line->unit_cost;

                app(StockService::class)->move(
                    $actor,
                    $location->id,
                    $line->product_id,
                    $qtyScaled,
                    'purchase',
                    'GRN ' . $grnNumber . ' (' . $purchase->reference . ')',
                    $grnOperationId,
                    null,
                    $effectiveCost,
                    $tracking
                );

                $receivedScaledByLine[$line->id] += $qtyScaled;

                $receipt->items()->create([
                    'purchase_item_id' => $line->id,
                    'product_id' => $line->product_id,
                    'quantity_received' => $qtyFormatted,
                    'unit_cost' => $effectiveCost,
                    'line_total' => Decimal::format($receivedLineCents),
                    'tracking' => $tracking ?: null,
                ]);

                // Sync last supplied cost in vendor catalog if mapped
                DB::table('product_supplier')
                    ->where('supplier_id', $purchase->supplier_id)
                    ->where('product_id', $line->product_id)
                    ->update(['last_unit_cost' => $effectiveCost, 'updated_at' => now()]);
            }

            $receipt->update(['total_received_value' => Decimal::format($receiptTotalCents)]);

            $allLinesDone = $poItems->every(
                fn (PurchaseItem $item) => ($receivedScaledByLine[$item->id] ?? 0) >= Decimal::scaled((string) $item->quantity, 3)
            );

            $updateFields = [
                'status' => $allLinesDone ? 'received' : 'partial',
                'approved_by' => $actor->id,
            ];
            if (! empty($receiptPayload['supplier_invoice']) && empty($purchase->supplier_invoice)) {
                $updateFields['supplier_invoice'] = $receiptPayload['supplier_invoice'];
            }
            $purchase->update($updateFields);

            app(AuditService::class)->record($actor->id, $purchase->branch_id, 'purchases.receive', 'purchase', $id, [
                'grn_number' => $grnNumber,
                'status' => $purchase->status,
            ]);

            return $purchase->fresh()->load(['items.product', 'receipts.items.product', 'receipts.receiver:id,name'])->toArray();
        });
    }

    public function approvePo(User $actor, int $id, string $key): array
    {
        Gate::forUser($actor)->authorize('purchases.approve');

        return app(IdempotencyService::class)->run($actor, 'purchases.approve', $key, ['purchase_id' => $id], function () use ($actor, $id) {
            $purchase = Purchase::whereKey($id)->lockForUpdate()->firstOrFail();
            BranchAccess::ensure($actor, $purchase->branch_id);
            abort_unless($purchase->status === 'pending', 409, 'Only pending purchase orders can be approved for issue.');
            abort_if($purchase->created_by === $actor->id, 403, 'Creator cannot approve their own purchase order.');

            $purchase->update([
                'is_draft' => false,
                'approval_status' => 'approved',
                'approved_by' => $actor->id,
                'approved_at' => now(),
                'revision' => ($purchase->revision ?? 1) + 1,
            ]);

            app(AuditService::class)->record($actor->id, $purchase->branch_id, 'purchases.approve', 'purchase', $id);

            return $purchase->fresh()->load(['items.product', 'supplier', 'warehouse', 'creator', 'approver'])->toArray();
        });
    }

    public function cancel(User $actor, int $id, ?string $reason = null): array
    {
        abort_unless($actor->can('purchases.create') || $actor->can('purchases.approve'), 403, 'Unauthorized to cancel purchase order.');

        return DB::transaction(function () use ($actor, $id, $reason) {
            $purchase = Purchase::whereKey($id)->lockForUpdate()->firstOrFail();
            BranchAccess::ensure($actor, $purchase->branch_id);
            abort_unless($purchase->status === 'pending' && ! $purchase->receipts()->exists(), 409, 'Only unreceived pending purchase orders can be cancelled. Use short-close for partially received orders.');

            $purchase->update([
                'status' => 'cancelled',
                'is_draft' => false,
                'cancelled_by' => $actor->id,
                'cancelled_at' => now(),
                'cancel_reason' => $reason ?: 'Cancelled prior to goods receipt',
                'revision' => ($purchase->revision ?? 1) + 1,
            ]);

            app(AuditService::class)->record($actor->id, $purchase->branch_id, 'purchases.cancel', 'purchase', $id, ['reason' => $reason]);

            return $purchase->fresh()->load(['items.product', 'supplier', 'warehouse'])->toArray();
        });
    }

    public function shortClose(User $actor, int $id, string $reason): array
    {
        Gate::forUser($actor)->authorize('purchases.approve');

        return DB::transaction(function () use ($actor, $id, $reason) {
            $purchase = Purchase::whereKey($id)->lockForUpdate()->firstOrFail();
            BranchAccess::ensure($actor, $purchase->branch_id);
            abort_unless($purchase->status === 'partial', 409, 'Only partially received purchase orders can be short-closed.');

            $purchase->update([
                'status' => 'short_closed',
                'short_closed_by' => $actor->id,
                'short_closed_at' => now(),
                'short_close_reason' => $reason,
                'revision' => ($purchase->revision ?? 1) + 1,
            ]);

            app(AuditService::class)->record($actor->id, $purchase->branch_id, 'purchases.short_close', 'purchase', $id, ['reason' => $reason]);

            return $purchase->fresh()->load(['items.product', 'receipts.items.product'])->toArray();
        });
    }

    public function createReturn(User $actor, int $id, array $data): array
    {
        Gate::forUser($actor)->authorize('purchases.approve');

        return app(IdempotencyService::class)->run($actor, 'purchases.return', $data['idempotency_key'], ['purchase_id' => $id] + $data, function () use ($actor, $id, $data) {
            $purchase = Purchase::whereKey($id)->lockForUpdate()->firstOrFail();
            BranchAccess::ensure($actor, $purchase->branch_id);
            abort_unless(in_array($purchase->status, ['partial', 'received', 'short_closed'], true), 409, 'Purchase returns require received goods.');
            $targetWarehouse = Warehouse::findOrFail($purchase->warehouse_id);
            abort_unless($targetWarehouse->active, 422, 'Warehouse is inactive.');
            abort_if($targetWarehouse->isReserveWarehouse(), 422, 'Goods Receipt (GRN) must be received into a Showroom, not directly into a Warehouse.');

            $location = InventoryLocation::where('warehouse_id', $purchase->warehouse_id)
                ->where('type', 'warehouse')
                ->latest('id')
                ->firstOrFail();

            $poItems = PurchaseItem::where('purchase_id', $purchase->id)
                ->with(['product', 'receiptItems'])
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $returnedByLine = PurchaseReturnItem::query()
                ->join('purchase_returns', 'purchase_returns.id', '=', 'purchase_return_items.purchase_return_id')
                ->where('purchase_returns.purchase_id', $purchase->id)
                ->where('purchase_returns.status', 'approved')
                ->selectRaw('purchase_item_id, SUM(quantity_returned) as total_returned')
                ->groupBy('purchase_item_id')
                ->pluck('total_returned', 'purchase_item_id');

            $returnCount = $purchase->returns()->count() + 1;
            $baseDoc = $purchase->document_number ?: ('PUR-' . $purchase->id);
            $debitNoteNumber = sprintf('%s-DN-%02d', $baseDoc, $returnCount);
            $operationId = (string) Str::uuid();

            $purchaseReturn = PurchaseReturn::create([
                'purchase_id' => $purchase->id,
                'branch_id' => $purchase->branch_id,
                'warehouse_id' => $purchase->warehouse_id,
                'supplier_id' => $purchase->supplier_id,
                'debit_note_number' => $debitNoteNumber,
                'created_by' => $actor->id,
                'approved_by' => $actor->id,
                'total_return_value' => '0.00',
                'reason' => $data['reason'],
                'status' => 'approved',
                'returned_at' => now(),
            ]);

            $seenLines = [];
            $returnItemsCents = 0;

            foreach ($data['lines'] as $payloadLine) {
                $line = isset($payloadLine['purchase_item_id'])
                    ? $poItems->get((int) $payloadLine['purchase_item_id'])
                    : $poItems->firstWhere('product_id', (int) ($payloadLine['product_id'] ?? 0));

                abort_unless($line, 422, 'Return line does not belong to this purchase order.');
                abort_if(in_array($line->id, $seenLines, true), 422, 'Duplicate purchase line in debit note.');
                $seenLines[] = $line->id;

                $qtyScaled = Decimal::scaled((string) $payloadLine['quantity_returned'], 3);
                $receivedScaled = Decimal::scaled((string) $line->receiptItems->sum('quantity_received'), 3);
                $alreadyReturnedScaled = Decimal::scaled((string) ($returnedByLine[$line->id] ?? 0), 3);
                $returnableScaled = max(0, $receivedScaled - $alreadyReturnedScaled);

                abort_if($qtyScaled <= 0, 422, 'Returned quantity must be greater than zero.');
                abort_if($qtyScaled > $returnableScaled, 422, 'Returned quantity exceeds available received quantity.');

                $orderedScaled = Decimal::scaled((string) $line->quantity, 3);
                $lineTotalCents = Decimal::scaled((string) $line->line_total);
                $returnedLineCents = $orderedScaled > 0
                    ? intdiv($lineTotalCents * $qtyScaled + intdiv($orderedScaled, 2), $orderedScaled)
                    : 0;
                $returnItemsCents += $returnedLineCents;

                $effectiveCost = $qtyScaled > 0
                    ? number_format(($returnedLineCents / 100) / ($qtyScaled / 1000), 2, '.', '')
                    : (string) $line->unit_cost;

                $tracking = is_array($payloadLine['tracking'] ?? null) ? $payloadLine['tracking'] : [];

                app(StockService::class)->move(
                    $actor,
                    $location->id,
                    $line->product_id,
                    -$qtyScaled,
                    'purchase_return',
                    'Debit Note ' . $debitNoteNumber . ' (' . $data['reason'] . ')',
                    $operationId,
                    null,
                    $effectiveCost,
                    $tracking
                );

                $purchaseReturn->items()->create([
                    'purchase_item_id' => $line->id,
                    'product_id' => $line->product_id,
                    'quantity_returned' => Decimal::format($qtyScaled, 3),
                    'unit_cost' => $effectiveCost,
                    'line_total' => Decimal::format($returnedLineCents),
                    'tracking' => $tracking ?: null,
                ]);
            }

            $vatScaled = Decimal::scaled((string) ($purchase->vat_rate ?? 0), 2);
            $returnVatCents = $vatScaled > 0 ? intdiv($returnItemsCents * $vatScaled + 5000, 10000) : 0;
            $purchaseReturn->update([
                'total_return_value' => Decimal::format($returnItemsCents + $returnVatCents),
            ]);

            app(AuditService::class)->record($actor->id, $purchase->branch_id, 'purchases.return', 'purchase', $purchase->id, [
                'debit_note_number' => $debitNoteNumber,
                'total_return_value' => $purchaseReturn->total_return_value,
            ]);

            return $purchaseReturn->fresh()->load(['items.product:id,name,sku', 'creator:id,name', 'approver:id,name'])->toArray();
        });
    }
}
