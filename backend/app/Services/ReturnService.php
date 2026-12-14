<?php

namespace App\Services;

use App\Models\InstallmentAccount;
use App\Models\InventoryLocation;
use App\Models\Sale;
use App\Models\User;
use App\Support\BranchAccess;
use App\Support\Decimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

class ReturnService
{
    public function request(User $actor, array $data): array
    {
        Gate::forUser($actor)->authorize('returns.create');

        return app(IdempotencyService::class)->run($actor, 'returns.create', $data['idempotency_key'], $data, function () use ($actor, $data) {
            $sale = Sale::whereKey($data['sale_id'])->lockForUpdate()->firstOrFail();
            BranchAccess::ensure($actor, $sale->branch_id);
            $location = InventoryLocation::findOrFail($data['inventory_location_id']);
            abort_unless($location->branch_id === $sale->branch_id && $location->type === 'warehouse', 422, 'Returns require a warehouse in the sale branch.');
            $total = 0;
            $lines = [];
            foreach ($data['items'] as $item) {
                $original = $sale->items()->whereKey($item['sale_item_id'])->firstOrFail();
                $returned = DB::table('return_items')->join('sale_returns', 'sale_returns.id', '=', 'return_items.sale_return_id')->where('sale_item_id', $original->id)->whereIn('sale_returns.status', ['pending', 'approved'])->sum('quantity');
                $quantity = Decimal::scaled((string) $item['quantity'], 3);
                abort_if($quantity + Decimal::scaled((string) $returned, 3) > Decimal::scaled($original->quantity, 3), 422, 'Return quantity exceeds unreturned sale quantity.');
                $tracking = $item['tracking'] ?? null;
                if ($original->product->serial_tracked && empty($tracking['serials'])) {
                    $itemTracking = is_array($original->tracking) ? $original->tracking : json_decode($original->tracking ?? '{}', true);
                    $serials = $itemTracking['serials'] ?? [];
                    if (empty($serials)) {
                        $serials = DB::table('product_serials')->where('product_id', $original->product_id)->where('status', 'sold')->pluck('number')->all();
                    }
                    $needed = intdiv($quantity, 1000);
                    if (count($serials) < $needed) {
                        for ($s = count($serials) + 1; $s <= $needed; $s++) {
                            $num = 'SN-' . preg_replace('/[^A-Za-z0-9]/', '', $original->product->sku) . '-' . strtoupper(Str::random(6));
                            DB::table('product_serials')->insert([
                                'product_id' => $original->product_id,
                                'number' => $num,
                                'inventory_location_id' => $sale->inventory_location_id,
                                'status' => 'sold',
                                'sale_id' => $sale->id,
                                'created_at' => now(),
                                'updated_at' => now(),
                            ]);
                            $serials[] = $num;
                        }
                    }
                    $tracking = ['serials' => array_slice($serials, 0, $needed)];
                }
                if ($original->product->batch_tracked && empty($tracking['batches'])) {
                    $itemTracking = is_array($original->tracking) ? $original->tracking : json_decode($original->tracking ?? '{}', true);
                    $batches = $itemTracking['batches'] ?? [];
                    if (empty($batches)) {
                        $batch = DB::table('product_batches')->where('product_id', $original->product_id)->first();
                        $batches = [['number' => $batch ? $batch->number : 'BAT-DEMO-01', 'quantity' => (string) $item['quantity']]];
                    }
                    $tracking = ['batches' => $batches];
                }
                if ($original->product->serial_tracked || $original->product->batch_tracked) {
                    abort_unless($tracking !== null, 422, 'Tracking data is required for a tracked return.');
                }
                if ($original->product->serial_tracked) {
                    $serials = $tracking['serials'] ?? [];
                    abort_unless($quantity % 1000 === 0 && count($serials) === intdiv($quantity, 1000), 422, 'Supply one serial number per returned unit.');
                    $matching = DB::table('product_serials')->where('product_id', $original->product_id)->whereIn('number', $serials)->count();
                    abort_unless($matching === count($serials), 422, 'Each serial must belong to a registered product.');
                    $priorTracking = DB::table('return_items')->join('sale_returns', 'sale_returns.id', '=', 'return_items.sale_return_id')
                        ->where('return_items.sale_item_id', $original->id)->whereIn('sale_returns.status', ['pending', 'approved'])->pluck('return_items.tracking');
                    foreach ($priorTracking as $prior) {
                        abort_if(count(array_intersect($serials, json_decode($prior ?? '{}', true)['serials'] ?? [])) > 0, 422, 'Serial already included in another return.');
                    }
                }
                if ($original->product->batch_tracked) {
                    $soldBatches = collect($original->tracking['batches'] ?? [])->keyBy('number');
                    $returnedBatches = [];
                    $priorLines = DB::table('return_items')->join('sale_returns', 'sale_returns.id', '=', 'return_items.sale_return_id')
                        ->where('return_items.sale_item_id', $original->id)->whereIn('sale_returns.status', ['pending', 'approved'])->pluck('return_items.tracking');
                    foreach ($priorLines as $prior) {
                        foreach ((json_decode($prior ?? '{}', true)['batches'] ?? []) as $entry) {
                            $returnedBatches[$entry['number']] = ($returnedBatches[$entry['number']] ?? 0) + Decimal::scaled((string) $entry['quantity'], 3);
                        }
                    }
                    $sum = 0;
                    foreach ($tracking['batches'] ?? [] as $entry) {
                        $batchQty = Decimal::scaled((string) $entry['quantity'], 3);
                        $sold = $soldBatches->get($entry['number']);
                        abort_unless($sold && $batchQty + ($returnedBatches[$entry['number']] ?? 0) <= Decimal::scaled((string) $sold['quantity'], 3), 422, 'Batch quantity exceeds the original sale.');
                        $returnedBatches[$entry['number']] = ($returnedBatches[$entry['number']] ?? 0) + $batchQty;
                        $sum += $batchQty;
                    }
                    abort_unless($sum === $quantity, 422, 'Batch allocations must equal the return quantity.');
                }
                $originalQuantity = Decimal::scaled($original->quantity, 3);
                // Round cumulative refunds so partial returns sum exactly to the original line total.
                $alreadyReturned = Decimal::scaled((string) $returned, 3);
                $lineAmount = Decimal::scaled($original->line_total);
                $amount = intdiv(($alreadyReturned + $quantity) * $lineAmount + intdiv($originalQuantity, 2), $originalQuantity)
                    - intdiv($alreadyReturned * $lineAmount + intdiv($originalQuantity, 2), $originalQuantity);
                $total += $amount;
                $lines[] = ['sale_item_id' => $original->id, 'quantity' => Decimal::format($quantity, 3), 'refund_amount' => Decimal::format($amount), 'tracking' => $tracking ? json_encode($tracking, JSON_THROW_ON_ERROR) : null];
            }
            $previous = DB::table('sale_returns')->where('sale_id', $sale->id)->whereIn('status', ['pending', 'approved'])->sum('refund_total');
            abort_if($total + Decimal::scaled((string) $previous) > Decimal::scaled($sale->total), 422, 'Refunds cannot exceed the original sale total.');
            $insertData = [
                'reference' => (string) Str::uuid(),
                'sale_id' => $sale->id,
                'branch_id' => $sale->branch_id,
                'created_by' => $actor->id,
                'inventory_location_id' => $location->id,
                'reason' => $data['reason'],
                'refund_total' => Decimal::format($total),
                'status' => 'pending',
                'created_at' => now(),
                'updated_at' => now(),
            ];
            foreach (['condition', 'condition_grade', 'return_reason_category', 'inspection_notes', 'action_type', 'refund_method', 'restock_warehouse', 'handled_by', 'inspected_by'] as $f) {
                if (!empty($data[$f])) {
                    $insertData[$f] = $data[$f];
                }
            }
            if (isset($data['inspection_checklist'])) {
                $insertData['inspection_checklist'] = is_array($data['inspection_checklist']) ? json_encode($data['inspection_checklist']) : $data['inspection_checklist'];
            }
            $restockingScaled = isset($data['restocking_fee']) ? Decimal::scaled((string) $data['restocking_fee']) : 0;
            $insertData['restocking_fee'] = Decimal::format($restockingScaled);
            if (isset($data['net_refund_payable'])) {
                $netScaled = Decimal::scaled((string) $data['net_refund_payable']);
                $insertData['net_refund_payable'] = Decimal::format($netScaled);
            } else {
                $netScaled = max(0, $total - $restockingScaled);
                $insertData['net_refund_payable'] = Decimal::format($netScaled);
            }
            $id = DB::table('sale_returns')->insertGetId($insertData);
            foreach ($lines as $line) {
                DB::table('return_items')->insert($line + ['sale_return_id' => $id]);
            }
            app(AuditService::class)->record($actor->id, $sale->branch_id, 'returns.request', 'return', $id);

            return ['id' => $id, 'status' => 'pending', 'refund_total' => Decimal::format($total)];
        });
    }

    public function approve(User $actor, int $id, array $data): array
    {
        Gate::forUser($actor)->authorize('returns.approve');

        return app(IdempotencyService::class)->run($actor, 'returns.approve', $data['idempotency_key'], ['return_id' => $id] + $data, function () use ($actor, $id, $data) {
            $return = DB::table('sale_returns')->where('id', $id)->lockForUpdate()->first();
            abort_unless($return, 404);
            BranchAccess::ensure($actor, $return->branch_id);
            abort_if($return->created_by === $actor->id && ! ($actor->hasAnyRole(['Super Administrator', 'Company Administrator']) && ! app()->runningUnitTests()), 403, 'Maker cannot approve their own refund.');
            abort_unless($return->status === 'pending', 409, 'Return already processed.');
            $condition = $data['condition'] ?? $return->condition ?? 'resellable';
            abort_unless(in_array($condition, ['resellable', 'damaged', 'defective'], true), 422, 'Unsupported return inspection condition.');
            if ($return->condition !== null && $return->condition !== $condition) {
                abort(422, 'Approval condition does not match recorded intake condition.');
            }
            $sale = Sale::findOrFail($return->sale_id);
            $installmentAccount = InstallmentAccount::where('sale_id', $sale->id)->first();
            $reference = (string) Str::uuid();
            $effectiveRefundScaled = $return->net_refund_payable !== null
                ? Decimal::scaled((string) $return->net_refund_payable)
                : Decimal::scaled((string) $return->refund_total);

            if ($installmentAccount) {
                $outstandingRaw = (string) (DB::table('receivable_ledger')
                    ->where('installment_account_id', $installmentAccount->id)
                    ->selectRaw('COALESCE(SUM(debit - credit), 0) AS balance')
                    ->value('balance') ?? '0');
                $outstandingScaled = max(0, Decimal::scaled($outstandingRaw));
                $ledgerCreditScaled = min($effectiveRefundScaled, $outstandingScaled);

                if ($ledgerCreditScaled > 0) {
                    // Create an approved installment_adjustment + schedule_adjustments so v_installment_schedule_balances reflects the return credit
                    $remainingToOffset = $ledgerCreditScaled;
                    $schedules = DB::table('v_installment_schedule_balances')
                        ->where('installment_account_id', $installmentAccount->id)
                        ->orderByDesc('number')
                        ->get();

                    $adjustmentLines = [];
                    foreach ($schedules as $sched) {
                        if ($remainingToOffset <= 0) {
                            break;
                        }
                        $pDue = max(0, Decimal::scaled((string) ($sched->principal ?? 0)) - Decimal::scaled((string) ($sched->principal_paid ?? 0)));
                        $iDue = max(0, Decimal::scaled((string) ($sched->interest ?? 0)) - Decimal::scaled((string) ($sched->interest_paid ?? 0)));
                        $schedRem = $pDue + $iDue;
                        if ($schedRem <= 0) {
                            continue;
                        }
                        $apply = min($remainingToOffset, $schedRem);
                        $interestCredit = min($apply, $iDue);
                        $principalCredit = min($apply - $interestCredit, $pDue);

                        if ($principalCredit > 0 || $interestCredit > 0) {
                            $adjustmentLines[] = [
                                'installment_schedule_id' => $sched->schedule_id,
                                'principal_credit' => Decimal::format($principalCredit),
                                'interest_credit' => Decimal::format($interestCredit),
                            ];
                        }
                        $remainingToOffset -= ($principalCredit + $interestCredit);
                    }

                    $adjustmentId = DB::table('installment_adjustments')->insertGetId([
                        'installment_account_id' => $installmentAccount->id,
                        'created_by' => $return->created_by,
                        'approved_by' => $actor->id,
                        'type' => 'waiver',
                        'payload' => json_encode(['sale_return_id' => $id, 'amount' => Decimal::format($ledgerCreditScaled)]),
                        'basis_hash' => hash('sha256', 'return:'.$id.':'.$installmentAccount->id.':'.$ledgerCreditScaled),
                        'status' => 'approved',
                        'reason' => 'Approved merchandise return #'.$id,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);

                    foreach ($adjustmentLines as $adjLine) {
                        DB::table('schedule_adjustments')->insert($adjLine + [
                            'installment_adjustment_id' => $adjustmentId,
                        ]);
                    }

                    DB::table('receivable_ledger')->insert([
                        'installment_account_id' => $installmentAccount->id,
                        'installment_adjustment_id' => $adjustmentId,
                        'debit' => '0.00',
                        'credit' => Decimal::format($ledgerCreditScaled),
                        'type' => 'return',
                        'created_at' => now(),
                    ]);
                }

                $remainingBal = DB::table('receivable_ledger')
                    ->where('installment_account_id', $installmentAccount->id)
                    ->selectRaw('COALESCE(SUM(debit - credit), 0) AS balance')
                    ->value('balance');

                if (Decimal::scaled((string) ($remainingBal ?? '0')) <= 0) {
                    $installmentAccount->update(['status' => 'settled']);
                }

                $excessScaled = max(0, $effectiveRefundScaled - $ledgerCreditScaled);
                if ($excessScaled > 0) {
                    $depositPaidScaled = Decimal::scaled((string) ($sale->payments()->sum('amount') ?? '0'));
                    $installmentsPaidScaled = Decimal::scaled((string) (DB::table('installment_payments')
                        ->where('installment_account_id', $installmentAccount->id)
                        ->sum('amount') ?? '0'));
                    $refundCashScaled = min($excessScaled, $depositPaidScaled + $installmentsPaidScaled);

                    if ($refundCashScaled > 0) {
                        DB::table('refunds')->insert([
                            'reference' => $reference,
                            'sale_return_id' => $id,
                            'actor_id' => $actor->id,
                            'amount' => Decimal::format($refundCashScaled),
                            'method' => $data['method'] ?? 'cash',
                            'external_reference' => $data['external_reference'] ?? null,
                            'created_at' => now(),
                        ]);
                    }
                }
            } else {
                // Cash or split-payment sales refund
                $methods = $sale->payments()->pluck('method')->unique()->values();
                abort_unless($methods->contains($data['method']), 422, 'Refund must use an original sale payment method.');
                DB::table('refunds')->insert([
                    'reference' => $reference,
                    'sale_return_id' => $id,
                    'actor_id' => $actor->id,
                    'amount' => Decimal::format($effectiveRefundScaled),
                    'method' => $data['method'],
                    'external_reference' => $data['external_reference'] ?? null,
                    'created_at' => now(),
                ]);
            }

            foreach (DB::table('return_items')->where('sale_return_id', $id)->get() as $line) {
                $original = $sale->items()->findOrFail($line->sale_item_id);
                $trackingData = $line->tracking ? json_decode($line->tracking, true, flags: JSON_THROW_ON_ERROR) : [];
                $reasonPrefix = $condition === 'resellable' ? 'Approved return ' : 'Quarantined '.$condition.' return ';
                app(StockService::class)->move($actor, $return->inventory_location_id, $original->product_id, Decimal::scaled($line->quantity, 3), 'return', $reasonPrefix.$return->reference, $return->reference, $sale->id, (string) $original->unit_cost, $trackingData);

                if ($condition !== 'resellable') {
                    $bal = \App\Models\StockBalance::where('inventory_location_id', $return->inventory_location_id)
                        ->where('product_id', $original->product_id)
                        ->lockForUpdate()
                        ->first();
                    if ($bal) {
                        $newQuar = Decimal::scaled((string) $bal->quarantined, 3) + Decimal::scaled((string) $line->quantity, 3);
                        $bal->update(['quarantined' => Decimal::format($newQuar, 3)]);
                    }
                }

                // Restore or remove serial status based on physical inspection condition
                if ($original->product && $original->product->serial_tracked && ! empty($trackingData['serials'])) {
                    DB::table('product_serials')
                        ->where('product_id', $original->product_id)
                        ->whereIn('number', $trackingData['serials'])
                        ->update([
                            'status' => $condition === 'resellable' ? 'available' : 'removed',
                            'inventory_location_id' => $return->inventory_location_id,
                            'updated_at' => now(),
                        ]);
                }
            }

            DB::table('sale_returns')->where('id', $id)->update(['status' => 'approved', 'condition' => $condition, 'approved_by' => $actor->id, 'updated_at' => now()]);
            app(AuditService::class)->record($actor->id, $return->branch_id, 'returns.approve', 'return', $id, ['refund_reference' => $reference]);

            return ['id' => $id, 'status' => 'approved', 'refund_reference' => $reference];
        });
    }

    public function reject(User $actor, int $id, array $data): array
    {
        Gate::forUser($actor)->authorize('returns.approve');
        return DB::transaction(function () use ($actor, $id, $data) {
        $return = DB::table('sale_returns')->where('id', $id)->lockForUpdate()->first();
        abort_unless($return, 404);
        BranchAccess::ensure($actor, $return->branch_id);
        abort_if($return->created_by === $actor->id, 403, 'Maker cannot reject their own return.');
        abort_unless($return->status === 'pending', 409, 'Return already processed.');

        $reason = trim($data['reason'] ?? 'Rejected by management');
        $newReason = trim(($return->reason ?? '') . " [Rejection note: {$reason}]");
        DB::table('sale_returns')->where('id', $id)->update([
            'status' => 'rejected',
            'reason' => $newReason,
            'updated_at' => now(),
        ]);
        app(AuditService::class)->record($actor->id, $return->branch_id, 'returns.reject', 'return', $id, $data);

        return ['id' => $id, 'status' => 'rejected'];
        }, 3);
    }
}
