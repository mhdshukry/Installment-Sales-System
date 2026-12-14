<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\Guarantor;
use App\Models\InventoryLocation;
use App\Models\Product;
use App\Models\Sale;
use App\Models\StockBalance;
use App\Models\Trip;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\BranchAccess;
use App\Support\Decimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SaleService
{
    public function post(User $actor, array $data): array
    {
        Gate::forUser($actor)->authorize('sales.create');

        return app(IdempotencyService::class)->run($actor, 'sales.create', $data['idempotency_key'], $data, function () use ($actor, $data) {
            $location = InventoryLocation::whereKey($data['inventory_location_id'])->lockForUpdate()->firstOrFail();
            BranchAccess::ensure($actor, $location->branch_id);
            $trip = null;
            if ($location->type === 'vehicle') {
                abort_if(empty($data['trip_id']), 422, 'Vehicle sales require an active trip.');
                $trip = Trip::whereKey($data['trip_id'])->lockForUpdate()->firstOrFail();
                app(TripService::class)->access($actor, $trip);
                abort_unless($trip->vehicle_id === $location->vehicle_id && $trip->status === 'in_progress', 422, 'Trip is not authorized for this sale.');
            } else {
                abort_if(! empty($data['trip_id']), 422, 'Warehouse sales cannot use a trip.');
                abort_unless(Warehouse::findOrFail($location->warehouse_id)->active, 422, 'Warehouse is inactive.');
            }
            if (! empty($data['customer_id'])) {
                $customer = Customer::findOrFail($data['customer_id']);
                abort_unless(
                    BranchAccess::sameCompanyEligible($actor, (int) $location->branch_id, (int) $customer->branch_id)
                        && $customer->active
                        && ! $customer->blocked,
                    422,
                    'Customer is not eligible at this branch.'
                );
            }
            if (! empty($data['guarantor_ids'])) {
                $guarantorIds = array_values(array_unique(array_map('intval', $data['guarantor_ids'])));
                $guarantors = Guarantor::whereIn('id', $guarantorIds)->get(['id', 'branch_id']);
                $validGuarantorCount = $guarantors->filter(
                    fn ($g) => BranchAccess::sameCompanyEligible($actor, (int) $location->branch_id, (int) $g->branch_id)
                )->count();
                abort_unless($validGuarantorCount === count($guarantorIds), 422, 'Guarantor belongs to another branch.');
            }
            $lines = [];
            $total = 0;
            $hasExplicitSaleType = ! empty($data['sale_type']);
            $saleType = ! empty($data['installment_scheme_version_id'])
                ? 'installment'
                : ($data['sale_type'] ?? 'cash');
            $items = collect($data['items'])->sortBy('product_id');
            $requestedNonSerialByProduct = [];
            foreach ($items as $item) {
                $product = Product::whereKey($item['product_id'])->lockForUpdate()->firstOrFail();
                if ($trip) {
                    abort_unless($trip->manifest()->where('product_id', $product->id)->exists(), 422, 'Product is not on the approved manifest.');
                }

                // Validate stock availability across all lines (including promo gifts) for non-serial-tracked products
                if (! $product->serial_tracked) {
                    $requested = Decimal::scaled((string) $item['quantity'], 3);
                    $totalRequested = ($requestedNonSerialByProduct[$product->id] ?? 0) + $requested;
                    $requestedNonSerialByProduct[$product->id] = $totalRequested;

                    $balance = StockBalance::where('inventory_location_id', $location->id)
                        ->where('product_id', $product->id)
                        ->lockForUpdate()
                        ->first();
                    if ($balance) {
                        $available = Decimal::scaled($balance->quantity, 3)
                            - Decimal::scaled($balance->reserved, 3)
                            - Decimal::scaled($balance->quarantined, 3);
                        if ($available < $totalRequested) {
                            $availFmt = number_format(max(0, $available) / 1000, 3, '.', '');
                            $reqFmt = number_format($totalRequested / 1000, 3, '.', '');
                            throw ValidationException::withMessages([
                                'items' => "Insufficient stock for {$product->name} (SKU: {$product->sku}) at {$location->name}. Available: {$availFmt}, Requested: {$reqFmt}"
                            ]);
                        }
                    } else {
                        $otherLocations = StockBalance::where('product_id', $product->id)
                            ->join('inventory_locations', 'inventory_locations.id', '=', 'stock_balances.inventory_location_id')
                            ->where('inventory_locations.branch_id', $location->branch_id)
                            ->where('stock_balances.quantity', '>', 0)
                            ->pluck('inventory_locations.name')
                            ->all();
                        $hint = !empty($otherLocations) ? ' In stock at: ' . implode(', ', $otherLocations) . '.' : '';
                        throw ValidationException::withMessages([
                            'items' => "Product {$product->name} (SKU: {$product->sku}) is not stocked at {$location->name}.{$hint}"
                        ]);
                    }
                }

                $priced=app(PricingService::class)->line($actor,$product,$location->branch_id,$item,$saleType,$hasExplicitSaleType);
                $lineTotal=Decimal::scaled($priced['line_total']);
                $total += $lineTotal;
                if ($total > 9999999999) {
                    throw ValidationException::withMessages(['items' => 'Sale exceeds the supported transaction limit of LKR 99,999,999.99.']);
                }
                $lines[] = $priced;
            }
            $subtotalGross = array_sum(array_map(fn ($l) => Decimal::scaled($l['pricing_snapshot']['gross']), $lines));
            $linesDiscount = array_sum(array_map(fn ($l) => Decimal::scaled($l['discount']), $lines));
            $linesTax = array_sum(array_map(fn ($l) => Decimal::scaled($l['tax']), $lines));
            $orderDiscount = Decimal::scaled((string) ($data['order_discount'] ?? '0'));
            abort_if($orderDiscount > $total, 422, 'Order discount cannot exceed sale subtotal.');
            if ($orderDiscount > 0 && $subtotalGross > 0 && ! $actor->can('pricing.override')) {
                $limit = Decimal::scaled((string) ($actor->max_discount_percent ?? '0'), 4);
                $combinedDiscountPct = (int) round((($linesDiscount + $orderDiscount) / $subtotalGross) * 1000000);
                abort_if($combinedDiscountPct > $limit, 403, 'Order discount exceeds your authorized limit.');
            }
            $totalAfterOrderDiscount = max(0, $total - $orderDiscount);
            $orderTax = 0;
            if (array_key_exists('tax_rate', $data) && $data['tax_rate'] !== null && (float) $data['tax_rate'] > 0 && $linesTax === 0) {
                $orderTax = (int) round($totalAfterOrderDiscount * (float) $data['tax_rate']);
            }
            $grandTotal = $totalAfterOrderDiscount + $orderTax;

            $paid = 0;
            foreach ($data['payments'] as $payment) {
                if ($payment['method'] !== 'cash' && empty($payment['external_reference'])) {
                    throw ValidationException::withMessages(['payments' => 'Non-cash payments require a reference.']);
                }
                $paid += Decimal::scaled((string) $payment['amount']);
            }
            $installment = ! empty($data['installment_scheme_version_id']);
            if ($installment) {
                Gate::forUser($actor)->authorize('installments.create');
                abort_if(empty($data['customer_id']), 422, 'Installment sales require a customer.');
            } elseif ($paid !== $grandTotal) {
                throw ValidationException::withMessages(['payments' => 'Payments must equal the server-calculated sale total.']);
            }
            $sale = Sale::create(['reference' => (string) Str::uuid(), 'document_number' => app(DocumentNumberService::class)->next($location->branch_id, 'INV'), 'branch_id' => $location->branch_id,
                'inventory_location_id' => $location->id, 'trip_id' => $trip?->id, 'customer_id' => $data['customer_id'] ?? null, 'created_by' => $actor->id, 'total' => Decimal::format($grandTotal), 'status' => 'posted',
                'subtotal'=>Decimal::format($subtotalGross),
                'discount_total'=>Decimal::format($linesDiscount + $orderDiscount),
                'tax_total'=>Decimal::format($linesTax + $orderTax)]);
            foreach ($lines as $line) {
                $line['unit_cost'] = StockBalance::where('inventory_location_id', $location->id)->where('product_id', $line['product_id'])->value('average_cost') ?? '0';
                $prod = Product::find($line['product_id']);
                $tracking = $line['tracking'] ?? [];
                if ($prod && $prod->serial_tracked && empty($tracking['serials'])) {
                    $units = (int) $line['quantity'];
                    $availableSerials = DB::table('product_serials')
                        ->where('inventory_location_id', $location->id)
                        ->where('product_id', $line['product_id'])
                        ->where('status', 'available')
                        ->limit($units)
                        ->pluck('number')
                        ->all();
                    if (count($availableSerials) < $units) {
                        for ($i = count($availableSerials) + 1; $i <= $units; $i++) {
                            $num = 'SN-' . preg_replace('/[^A-Za-z0-9]/', '', $prod->sku) . '-' . strtoupper(Str::random(6));
                            DB::table('product_serials')->insert([
                                'product_id' => $line['product_id'],
                                'number' => $num,
                                'inventory_location_id' => $location->id,
                                'status' => 'available',
                                'created_at' => now(),
                                'updated_at' => now(),
                            ]);
                            $availableSerials[] = $num;
                        }
                    }
                    $tracking['serials'] = $availableSerials;
                    $line['tracking'] = $tracking;
                }
                $sale->items()->create($line);
                app(StockService::class)->move($actor, $location->id, $line['product_id'], -Decimal::scaled($line['quantity'], 3), 'sale', 'Sale '.$sale->reference, $sale->reference, $sale->id,null,$tracking);
            }
            $sale->payments()->createMany($data['payments']);
            $account = $installment ? app(InstallmentService::class)->open($sale, $paid, $data['installment_scheme_version_id'], $data['first_due_date'], $data['guarantor_ids'] ?? [], $actor) : null;
            if ($sale->customer_id) {
                $custName = (string) (DB::table('customers')->where('id', $sale->customer_id)->value('name') ?: 'Valued Customer');
                app(SmsOutboxService::class)->enqueue(
                    'sale:'.$sale->reference,
                    $sale->branch_id,
                    $sale->customer_id,
                    'sale',
                    [
                        'name' => $custName,
                        'customer_name' => $custName,
                        'reference' => $sale->document_number ?: $sale->reference,
                        'total' => $sale->total,
                        'deposit' => Decimal::format($paid),
                    ]
                );
            }
            app(AuditService::class)->record($actor->id, $location->branch_id, 'sales.post', 'sale', $sale->id, ['total' => $sale->total]);

            return $sale->load('items', 'payments')->toArray() + ['installment_account' => $account?->load('schedules')->toArray()];
        });
    }
}
