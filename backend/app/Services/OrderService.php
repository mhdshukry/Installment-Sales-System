<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\InventoryLocation;
use App\Models\Product;
use App\Models\User;
use App\Support\BranchAccess;
use App\Support\Decimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

class OrderService
{
    public function create(User $actor, string $type, array $data): array
    {
        Gate::forUser($actor)->authorize($type.'.create');

        return app(IdempotencyService::class)->run($actor, $type.'.create', $data['idempotency_key'], $data, function () use ($actor, $type, $data) {
            $location = InventoryLocation::findOrFail($data['inventory_location_id']);
            BranchAccess::ensure($actor, $location->branch_id);
            $customer = Customer::findOrFail($data['customer_id']);
            abort_unless($location->type === 'warehouse' && $customer->branch_id === $location->branch_id && $customer->active && ! $customer->blocked, 422, 'An eligible customer and warehouse in the same branch are required.');
            $total = 0;
            $lines = [];
            foreach ($data['items'] as $item) {
                $product = Product::findOrFail($item['product_id']);
                abort_unless($product->active, 422, 'Product is inactive.');
                $qty = Decimal::scaled((string) $item['quantity'], 3);
                $rawPrice = ($type === 'quotations' && isset($item['unit_price']))
                    ? (string) $item['unit_price']
                    : (string) $product->cash_price;
                $unitDiscountScaled = ($type === 'quotations' && isset($item['discount']))
                    ? Decimal::scaled((string) $item['discount'])
                    : 0;
                $effectiveUnitPrice = max(0, Decimal::scaled($rawPrice) - $unitDiscountScaled);
                $amount = intdiv($qty * $effectiveUnitPrice + 500, 1000);
                $total += $amount;
                abort_if($total > 9999999999, 422, 'Order total exceeds the supported transaction limit.');
                $lines[] = [
                    'product_id' => $product->id,
                    'quantity' => Decimal::format($qty, 3),
                    'unit_price' => Decimal::format($effectiveUnitPrice),
                    'line_total' => Decimal::format($amount),
                ];
            }
            if ($type === 'quotations') {
                $orderDiscount = Decimal::scaled((string) ($data['order_discount'] ?? '0'));
                $total = max(0, $total - $orderDiscount);
                if (! empty($data['apply_vat'])) {
                    $total += (int) round($total * 0.18);
                }
            }
            $foreign = $type === 'quotations' ? 'quotation_id' : 'pre_order_id';
            $itemsTable = $type === 'quotations' ? 'quotation_items' : 'pre_order_items';
            $termsText = $data['terms'] ?? 'Standard Payment & Delivery Terms';
            if ($type === 'quotations' && ! empty($data['internal_remarks'])) {
                $termsText .= "\n[Internal Remarks]: " . trim((string) $data['internal_remarks']);
            }
            $row = ['reference' => (string) Str::uuid(), 'document_number' => app(DocumentNumberService::class)->next($location->branch_id, $type === 'quotations' ? 'QTN' : 'POR'), 'branch_id' => $location->branch_id, 'inventory_location_id' => $location->id, 'customer_id' => $customer->id, 'created_by' => $actor->id,
                'total' => Decimal::format($total), 'terms' => $termsText, 'created_at' => now(), 'updated_at' => now()];
            $row[$type === 'quotations' ? 'valid_until' : 'expected_on'] = $data[$type === 'quotations' ? 'valid_until' : 'expected_on'] ?? null;
            $id = DB::table($type)->insertGetId($row);
            foreach ($lines as $line) {
                DB::table($itemsTable)->insert($line + [$foreign => $id]);
            }
            if ($type === 'pre_orders' && ! empty($data['deposit'])) {
                $deposit = $data['deposit'];
                abort_if(Decimal::scaled((string) $deposit['amount']) > $total, 422, 'Deposit exceeds the order total.');
                DB::table('pre_order_deposits')->insert(['receipt' => (string) Str::uuid(), 'pre_order_id' => $id, 'amount' => $deposit['amount'], 'method' => $deposit['method'], 'external_reference' => $deposit['external_reference'] ?? null, 'created_at' => now()]);
            }
            app(AuditService::class)->record($actor->id, $location->branch_id, $type.'.create', $type, $id);

            return ['id' => $id] + (array) DB::table($type)->find($id);
        });
    }

    public function convert(User $actor, string $type, int $id, array $data): array
    {
        Gate::forUser($actor)->authorize($type.'.convert');

        return app(IdempotencyService::class)->run($actor, $type.'.convert', $data['idempotency_key'], ['order_id' => $id] + $data, function () use ($actor, $type, $id, $data) {
            $order = DB::table($type)->where('id', $id)->lockForUpdate()->first();
            abort_unless($order, 404);
            BranchAccess::ensure($actor, $order->branch_id);
            abort_unless(in_array($order->status, $type === 'quotations' ? ['issued', 'draft'] : ['pending', 'draft']), 409, 'Order is no longer convertible.');
            if ($type === 'quotations' && ! empty($order->valid_until)) {
                abort_if($order->valid_until < now()->toDateString(), 422, 'Quotation has expired on ' . $order->valid_until . '. Please issue a revised quotation.');
            }
            $table = $type === 'quotations' ? 'quotation_items' : 'pre_order_items';
            $foreign = $type === 'quotations' ? 'quotation_id' : 'pre_order_id';
            $items = DB::table($table)->where($foreign, $id)->get();
            foreach ($items as $item) {
                Product::whereKey($item->product_id)->lockForUpdate()->firstOrFail();
            }
            $payments = $data['payments'];
            if ($type === 'pre_orders') {
                $deposit = DB::table('pre_order_deposits')->where('pre_order_id', $id)->first();
                if ($deposit) {
                    $payments[] = ['amount' => $deposit->amount, 'method' => $deposit->method, 'external_reference' => $deposit->external_reference ?? $deposit->receipt];
                }
            }
            $trackingMap = collect($data['items'] ?? [])->keyBy('product_id');
            $saleItems = $items->map(function ($i) use ($trackingMap, $order) {
                $prod = Product::find($i->product_id);
                $discountPercent = 0;
                if ($prod && (float) $prod->cash_price > 0 && (float) $i->unit_price < (float) $prod->cash_price) {
                    $discountPercent = round((((float) $prod->cash_price - (float) $i->unit_price) / (float) $prod->cash_price) * 100, 4);
                }
                $line = [
                    'product_id' => $i->product_id,
                    'quantity' => $i->quantity,
                    'discount_percent' => $discountPercent,
                ];
                $tracking = $trackingMap->get($i->product_id)['tracking'] ?? null;
                if ($tracking) {
                    $line['tracking'] = $tracking;
                } else {
                    if ($prod && $prod->serial_tracked) {
                        $available = DB::table('product_serials')
                            ->where(['inventory_location_id' => $order->inventory_location_id, 'product_id' => $prod->id, 'status' => 'available'])
                            ->limit((int)$i->quantity)
                            ->pluck('number')
                            ->all();
                        if (count($available) === (int)$i->quantity) {
                            $line['tracking'] = ['serials' => $available];
                        }
                    }
                }
                return $line;
            })->all();
            $targetLocationId = $data['inventory_location_id'] ?? $order->inventory_location_id;
            $targetCustomerId = $data['customer_id'] ?? $order->customer_id;
            $saleData = ['inventory_location_id' => $targetLocationId, 'customer_id' => $targetCustomerId, 'items' => $saleItems, 'payments' => $payments, 'idempotency_key' => $data['idempotency_key']];
            if (! empty($data['installment_scheme_version_id'])) {
                $saleData += ['installment_scheme_version_id' => $data['installment_scheme_version_id'], 'first_due_date' => $data['first_due_date']];
                $saleData['guarantor_ids'] = $data['guarantor_ids'] ?? [];
            }
            $sale = app(SaleService::class)->post($actor, $saleData);
            DB::table($type)->where('id', $id)->update(['sale_id' => $sale['id'], 'status' => $type === 'quotations' ? 'converted' : 'fulfilled', 'updated_at' => now()]);
            app(AuditService::class)->record($actor->id, $order->branch_id, $type.'.convert', $type, $id, ['sale_id' => $sale['id']]);

            return $sale;
        });
    }

    public function cancel(User $actor, string $type, int $id, array $data): array
    {
        Gate::forUser($actor)->authorize($type.'.cancel');

        return app(IdempotencyService::class)->run($actor, $type.'.cancel', $data['idempotency_key'], ['order_id' => $id] + $data, function () use ($actor, $type, $id, $data) {
            $order = DB::table($type)->where('id', $id)->lockForUpdate()->first();
            abort_unless($order, 404);
            BranchAccess::ensure($actor, $order->branch_id);
            abort_unless($order->status === ($type === 'quotations' ? 'issued' : 'pending'), 409, 'Order is not cancellable.');
            if ($type === 'pre_orders') {
                $deposit = DB::table('pre_order_deposits')->where('pre_order_id', $id)->first();
                if ($deposit) {
                    abort_if($order->created_by === $actor->id, 403, 'A different supervisor must authorize a deposit refund.');
                    DB::table('pre_order_refunds')->insert(['receipt' => (string) Str::uuid(), 'pre_order_id' => $id, 'actor_id' => $actor->id, 'amount' => $deposit->amount, 'method' => $deposit->method, 'reason' => $data['reason'], 'created_at' => now()]);
                }
            }
            DB::table($type)->where('id', $id)->update(['status' => 'cancelled', 'updated_at' => now()]);
            app(AuditService::class)->record($actor->id, $order->branch_id, $type.'.cancel', $type, $id, ['reason' => $data['reason']]);

            return ['id' => $id, 'status' => 'cancelled'];
        });
    }

    public function update(User $actor, string $type, int $id, array $data): array
    {
        Gate::forUser($actor)->authorize($type.'.create');

        return DB::transaction(function () use ($actor, $type, $id, $data) {
            $order = DB::table($type)->where('id', $id)->lockForUpdate()->first();
            abort_unless($order, 404, 'Order not found.');
            BranchAccess::ensure($actor, $order->branch_id);
            abort_unless($order->status === ($type === 'quotations' ? 'issued' : 'pending'), 409, 'Only open draft or pending orders can be updated.');

            $updates = ['updated_at' => now()];
            if (isset($data['terms'])) {
                $updates['terms'] = $data['terms'];
            }
            $dateField = $type === 'quotations' ? 'valid_until' : 'expected_on';
            if (isset($data[$dateField])) {
                $updates[$dateField] = $data[$dateField];
            }

            if (! empty($data['items'])) {
                $total = 0;
                $lines = [];
                foreach ($data['items'] as $item) {
                    $product = Product::findOrFail($item['product_id']);
                    abort_unless($product->active, 422, 'Product is inactive.');
                    $qty = Decimal::scaled((string) $item['quantity'], 3);
                    $unitPriceStr = isset($item['unit_price']) ? (string) $item['unit_price'] : (string) $product->cash_price;
                    $unitScaled = Decimal::scaled($unitPriceStr);
                    $amount = intdiv($qty * $unitScaled + 500, 1000);
                    $total += $amount;
                    abort_if($total > 9999999999, 422, 'Order total exceeds the supported transaction limit.');
                    $lines[] = ['product_id' => $product->id, 'quantity' => Decimal::format($qty, 3), 'unit_price' => Decimal::format($unitScaled), 'line_total' => Decimal::format($amount)];
                }
                if (! empty($data['discount'])) {
                    $total = max(0, $total - Decimal::scaled((string) $data['discount']));
                }
                $updates['total'] = Decimal::format($total);
                $foreign = $type === 'quotations' ? 'quotation_id' : 'pre_order_id';
                $itemsTable = $type === 'quotations' ? 'quotation_items' : 'pre_order_items';
                DB::table($itemsTable)->where($foreign, $id)->delete();
                foreach ($lines as $line) {
                    DB::table($itemsTable)->insert($line + [$foreign => $id]);
                }
            }

            DB::table($type)->where('id', $id)->update($updates);
            app(AuditService::class)->record($actor->id, $order->branch_id, $type.'.update', $type, $id, $updates);

            return ['id' => $id] + (array) DB::table($type)->find($id);
        });
    }
}
