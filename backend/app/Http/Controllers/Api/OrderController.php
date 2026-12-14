<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\OrderService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class OrderController extends Controller
{
    public function index(Request $r, string $type)
    {
        Gate::authorize($type.'.view');
        $query = DB::table($type);
        if (! $r->user()->hasRole('Super Administrator')) {
            $query->whereIn('branch_id', $r->user()->branches()->select('branches.id'));
        }
        if ($r->filled('branch_id')) {
            $bId = $r->integer('branch_id');
            \App\Support\BranchAccess::ensure($r->user(), $bId);
            $query->where('branch_id', $bId);
        }

        $perPage = max(1, min(100, (int) $r->query('per_page', 25)));
        $orders = $query->latest('id')->paginate($perPage);
        $ids = $orders->getCollection()->pluck('id');
        $customers = DB::table('customers')->whereIn('id', $orders->getCollection()->pluck('customer_id'))->select('id', 'name', 'phone', 'identity_number')->get()->keyBy('id');

        if ($type === 'pre_orders') {
            $items = DB::table('pre_order_items as i')->join('products as p', 'p.id', '=', 'i.product_id')->whereIn('i.pre_order_id', $ids)->select('i.pre_order_id', 'i.quantity', 'p.name')->get()->groupBy('pre_order_id');
            $deposits = DB::table('pre_order_deposits')->whereIn('pre_order_id', $ids)->get()->keyBy('pre_order_id');
            $orders->setCollection($orders->getCollection()->map(function ($order) use ($customers, $items, $deposits) {
                $lines = $items->get($order->id, collect());
                $order->customer_name = $customers->get($order->customer_id)?->name;
                $order->customer_phone = $customers->get($order->customer_id)?->phone;
                $order->product_name = $lines->pluck('name')->unique()->implode(', ');
                $order->quantity = $lines->reduce(fn ($sum, $line) => bcadd($sum, (string) $line->quantity, 3), '0.000');
                $order->deposit_amount = bcadd((string) ($deposits->get($order->id)?->amount ?? '0'), '0', 2);

                return $order;
            }));
        } else {
            $items = DB::table('quotation_items as i')->join('products as p', 'p.id', '=', 'i.product_id')->whereIn('i.quotation_id', $ids)->select('i.quotation_id', 'i.quantity', 'i.unit_price', 'i.line_total', 'p.name')->get()->groupBy('quotation_id');
            $orders->setCollection($orders->getCollection()->map(function ($order) use ($customers, $items) {
                $lines = $items->get($order->id, collect());
                $order->customer_name = $customers->get($order->customer_id)?->name;
                $order->customer_phone = $customers->get($order->customer_id)?->phone;
                $order->customer_nic = $customers->get($order->customer_id)?->identity_number;
                $order->items_summary = $lines->pluck('name')->unique()->implode(', ');
                $order->items = $lines;

                return $order;
            }));
        }

        return $orders;
    }

    public function show(Request $r, string $type, int $id)
    {
        Gate::authorize($type.'.view');
        $query = DB::table($type);
        if (! $r->user()->hasRole('Super Administrator')) {
            $query->whereIn('branch_id', $r->user()->branches()->select('branches.id'));
        }
        if ($r->filled('branch_id')) {
            $bId = $r->integer('branch_id');
            \App\Support\BranchAccess::ensure($r->user(), $bId);
            $query->where('branch_id', $bId);
        }
        $order = $query->where('id', $id)->first();
        abort_unless($order, 404);
        $table = $type === 'quotations' ? 'quotation_items' : 'pre_order_items';
        $foreign = $type === 'quotations' ? 'quotation_id' : 'pre_order_id';

        $items = DB::table($table . ' as i')
            ->join('products as p', 'p.id', '=', 'i.product_id')
            ->where('i.' . $foreign, $id)
            ->select('i.*', 'p.name as product_name', 'p.name as name', 'p.sku', 'i.unit_price as price', 'i.line_total as total')
            ->get();
        $customer = DB::table('customers')->where('id', $order->customer_id)->first();
        $branch = DB::table('branches')->where('id', $order->branch_id)->first(['id', 'name', 'address', 'phone']);
        $location = ! empty($order->inventory_location_id)
            ? DB::table('inventory_locations')->where('id', $order->inventory_location_id)->first(['id', 'name', 'type'])
            : null;

        $extra = [
            'items' => $items,
            'customer' => $customer,
            'branch' => $branch,
            'location' => $location,
            'customer_name' => $customer?->name,
            'customer_phone' => $customer?->phone,
            'customer_nic' => $customer?->identity_number,
        ];
        if ($type === 'quotations') {
            $itemsSubtotal = $items->reduce(fn ($sum, $line) => bcadd($sum, (string) ($line->line_total ?? 0), 2), '0.00');
            $computedDiscount = max(0, (float) bcsub($itemsSubtotal, (string) ($order->total ?? 0), 2));
            $extra['subtotal'] = (float) $itemsSubtotal;
            $extra['discount'] = $computedDiscount;
        }
        if ($type === 'pre_orders') {
            $depositRow = DB::table('pre_order_deposits')->where('pre_order_id', $id)->first();
            $extra['deposit'] = $depositRow;
            $extra['deposit_amount'] = bcadd((string) ($depositRow?->amount ?? '0'), '0', 2);
            $extra['product_name'] = $items->pluck('product_name')->unique()->implode(', ');
            $extra['quantity'] = $items->reduce(fn ($sum, $line) => bcadd($sum, (string) $line->quantity, 3), '0.000');
        }
        return (array) $order + $extra;
    }

    public function arrival(Request $r, int $id)
    {
        Gate::authorize('pre_orders.create');
        return DB::transaction(function () use ($r, $id) {
            $order = DB::table('pre_orders')->where('id', $id)->lockForUpdate()->first();
            abort_unless($order, 404);
            \App\Support\BranchAccess::ensure($r->user(), $order->branch_id);
            abort_unless($order->status === 'pending', 409, 'Only pending reservations can record arrival.');
            if (!$order->stock_arrived_at) {
                DB::table('pre_orders')->where('id', $id)->update(['stock_arrived_at' => now(), 'updated_at' => now()]);
                app(\App\Services\AuditService::class)->record($r->user()->id, $order->branch_id, 'pre_orders.arrival', 'pre_orders', $id);
            }
            return response()->json(DB::table('pre_orders')->find($id));
        });
    }

    public function store(Request $r, string $type, OrderService $service)
    {
        $rules = ['customer_id' => 'required|integer|exists:customers,id', 'inventory_location_id' => 'required|integer|exists:inventory_locations,id', 'terms' => 'required|string|max:4000',
            'items' => 'required|array|min:1|max:100', 'items.*.product_id' => 'required|integer|distinct|exists:products,id', 'items.*.quantity' => 'required|numeric|gt:0|max:100000|decimal:0,3',
            'items.*.unit_price' => 'sometimes|nullable|numeric|min:0|max:99999999|decimal:0,2',
            'items.*.discount' => 'sometimes|nullable|numeric|min:0|max:99999999|decimal:0,2',
            'order_discount' => 'sometimes|nullable|numeric|min:0|max:99999999|decimal:0,2',
            'apply_vat' => 'sometimes|boolean',
            'internal_remarks' => 'sometimes|nullable|string|max:2000',
            'idempotency_key' => 'required|uuid'];
        $rules[$type === 'quotations' ? 'valid_until' : 'expected_on'] = 'required|date_format:Y-m-d|after_or_equal:today';
        if ($type === 'pre_orders') {
            $rules += ['deposit' => 'sometimes|array', 'deposit.amount' => 'required_with:deposit|numeric|gt:0|max:99999999|decimal:0,2', 'deposit.method' => 'required_with:deposit|in:cash,card,bank_transfer', 'deposit.external_reference' => ['nullable', Rule::requiredIf(fn () => $r->has('deposit') && $r->input('deposit.method') !== 'cash'), 'string', 'max:255']];
        }

        return response()->json($service->create($r->user(), $type, $r->validate($rules)), 201);
    }

    public function convert(Request $r, string $type, int $id, OrderService $service)
    {
        $data = $r->validate(['idempotency_key' => 'required|uuid',
            'inventory_location_id' => 'sometimes|nullable|integer|exists:inventory_locations,id',
            'customer_id' => 'sometimes|nullable|integer|exists:customers,id',
            'sale_type' => 'sometimes|nullable|string|in:cash,wholesale,installment',
            'order_discount' => 'sometimes|nullable|numeric|min:0|max:99999999|decimal:0,2',
            'tax_rate' => 'sometimes|nullable|numeric|min:0|max:1|decimal:0,4',
            'items' => 'sometimes|array|max:100',
            'items.*.product_id' => 'required_with:items|integer|exists:products,id',
            'items.*.quantity' => 'sometimes|numeric|gt:0|max:100000|decimal:0,3',
            'items.*.discount_percent' => 'sometimes|numeric|between:0,100|decimal:0,4',
            'items.*.is_free_gift' => 'sometimes|boolean',
            'items.*.promotion_id' => 'sometimes|nullable|integer',
            'items.*.promotion_code' => 'sometimes|nullable|string|max:60',
            'items.*.batch_id' => 'sometimes|nullable|integer|exists:product_batches,id',
            'items.*.batch_number' => 'sometimes|nullable|string|max:255',
            'items.*.tracking' => 'sometimes|array',
            'items.*.tracking.serials' => 'sometimes|array|max:100',
            'items.*.tracking.serials.*' => 'string|distinct|max:255',
            'items.*.tracking.batches' => 'sometimes|array|max:100',
            'items.*.tracking.batches.*.number' => 'required|string|max:255',
            'items.*.tracking.batches.*.quantity' => 'required|numeric|gt:0|decimal:0,3',
            'guarantor_ids' => 'sometimes|array|max:10',
            'guarantor_ids.*' => 'integer|distinct|exists:guarantors,id',
            'payments' => 'present|array|max:10', 'payments.*.amount' => 'required|numeric|gt:0|max:99999999|decimal:0,2',
            'payments.*.method' => 'required|in:cash,card,bank_transfer', 'payments.*.external_reference' => 'nullable|string|max:255',
            'installment_scheme_version_id' => 'nullable|integer|exists:installment_scheme_versions,id', 'first_due_date' => 'required_with:installment_scheme_version_id|date_format:Y-m-d|after_or_equal:today']);

        return response()->json($service->convert($r->user(), $type, $id, $data), 201);
    }

    public function cancel(Request $r, string $type, int $id, OrderService $service)
    {
        return $service->cancel($r->user(), $type, $id, $r->validate(['reason' => 'required|string|min:5|max:2000', 'idempotency_key' => 'required|uuid']));
    }

    public function update(Request $r, string $type, int $id, OrderService $service)
    {
        $rules = [
            'terms' => 'sometimes|nullable|string|max:4000',
            'items' => 'sometimes|array|min:1|max:100',
            'items.*.product_id' => 'required_with:items|integer|distinct|exists:products,id',
            'items.*.quantity' => 'required_with:items|numeric|gt:0|max:100000|decimal:0,3',
            'items.*.unit_price' => 'sometimes|nullable|numeric|min:0|max:99999999|decimal:0,2',
            'discount' => 'sometimes|nullable|numeric|min:0|max:99999999|decimal:0,2',
            'order_discount' => 'sometimes|nullable|numeric|min:0|max:99999999|decimal:0,2',
            'apply_vat' => 'sometimes|boolean',
        ];
        $rules[$type === 'quotations' ? 'valid_until' : 'expected_on'] = 'sometimes|nullable|date_format:Y-m-d|after_or_equal:today';

        return response()->json($service->update($r->user(), $type, $id, $r->validate($rules)));
    }
}
