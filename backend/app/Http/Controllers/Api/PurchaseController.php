<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Purchase;
use App\Services\PurchaseService;
use App\Support\BranchAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class PurchaseController extends Controller
{
    public function index(Request $r)
    {
        Gate::authorize('purchases.view');

        $perPage = (int) $r->query('per_page', 50);

        $query = BranchAccess::query(Purchase::query(), $r->user())
            ->with(['supplier:id,name,code,phone', 'warehouse:id,name,code', 'creator:id,name', 'approver:id,name', 'items.product:id,name,sku,serial_tracked,batch_tracked', 'items.receiptItems'])
            ->withCount(['items', 'receipts', 'returns']);

        if ($r->filled('branch_id')) {
            $bId = (int) $r->query('branch_id');
            BranchAccess::ensure($r->user(), $bId);
            $query->where('branch_id', $bId);
        }
        if ($r->filled('supplier_id')) {
            $query->where('supplier_id', (int) $r->query('supplier_id'));
        }
        if ($r->filled('warehouse_id')) {
            $query->where('warehouse_id', (int) $r->query('warehouse_id'));
        }
        if ($r->filled('status')) {
            $query->where('status', (string) $r->query('status'));
        }

        return $query->latest('id')->paginate($perPage);
    }

    public function show(Request $r, int $id)
    {
        Gate::authorize('purchases.view');

        return BranchAccess::query(Purchase::query(), $r->user())
            ->with([
                'items.product',
                'items.receiptItems',
                'supplier',
                'warehouse',
                'creator',
                'approver',
                'receipts.receiver:id,name',
                'receipts.items.product:id,name,sku',
                'returns.creator:id,name',
                'returns.approver:id,name',
                'returns.items.product:id,name,sku',
            ])
            ->findOrFail($id);
    }

    public function store(Request $r, PurchaseService $service, ?int $id = null)
    {
        $data = $r->validate([
            'warehouse_id' => 'required|integer|exists:warehouses,id',
            'supplier_id' => 'required|integer|exists:suppliers,id',
            'supplier_invoice' => 'nullable|string|max:255',
            'is_draft' => 'sometimes|boolean',
            'submit_for_approval' => 'sometimes|boolean',
            'notes' => 'nullable|string|max:2000',
            'terms_conditions' => 'nullable|string|max:4000',
            'order_date' => 'nullable|date_format:Y-m-d',
            'expected_on' => 'nullable|date_format:Y-m-d',
            'payment_terms' => 'nullable|string|max:100',
            'shipping_method' => 'nullable|string|max:100',
            'priority' => 'nullable|in:standard,high,urgent',
            'shipping_fee' => 'sometimes|nullable|numeric|min:0|max:9999999|decimal:0,2',
            'vat_rate' => 'sometimes|nullable|numeric|min:0|max:100|decimal:0,2',
            'revision' => $id ? 'required|integer|min:1' : 'sometimes|integer|min:1',
            'items' => 'required|array|min:1|max:100',
            'items.*.product_id' => 'required|integer|distinct|exists:products,id',
            'items.*.quantity' => 'required|numeric|gt:0|max:100000|decimal:0,3',
            'items.*.unit_cost' => 'required|numeric|min:0|max:99999999|decimal:0,2',
            'items.*.discount_percent' => 'sometimes|nullable|numeric|min:0|max:100|decimal:0,2',
            'idempotency_key' => 'required|uuid',
        ] + \App\Support\TrackingRules::for('items.*.tracking'));

        return response()->json($service->create($r->user(), $data, $id), $id ? 200 : 201);
    }

    public function receive(Request $r, int $id, PurchaseService $service)
    {
        $data = $r->validate([
            'idempotency_key' => 'required|uuid',
            'supplier_invoice' => 'nullable|string|max:255',
            'notes' => 'nullable|string|max:2000',
            'auto_generate_serials' => 'sometimes|boolean',
            'lines' => 'sometimes|array|min:1|max:100',
            'lines.*.purchase_item_id' => 'sometimes|integer',
            'lines.*.product_id' => 'required_without:lines.*.purchase_item_id|integer',
            'lines.*.quantity_received' => 'required|numeric|gt:0|max:100000|decimal:0,3',
            'lines.*.auto_generate_serials' => 'sometimes|boolean',
            'lines.*.tracking.batches.*.cost_price' => 'nullable|numeric|min:0|max:99999999|decimal:0,2',
            'lines.*.tracking.batches.*.cash_price' => 'nullable|numeric|min:0|max:99999999|decimal:0,2',
            'lines.*.tracking.batches.*.wholesale_price' => 'nullable|numeric|min:0|max:99999999|decimal:0,2',
            'lines.*.tracking.batches.*.installment_price' => 'nullable|numeric|min:0|max:99999999|decimal:0,2',
        ] + \App\Support\TrackingRules::for('lines.*.tracking'));

        return $service->receive($r->user(), $id, $data['idempotency_key'], $data);
    }

    public function destroy(Request $r, int $id)
    {
        Gate::authorize('purchases.create');
        $purchase = BranchAccess::query(Purchase::query(), $r->user())->findOrFail($id);

        if (! $purchase->is_draft && $purchase->status !== 'draft') {
            return response()->json(['message' => 'Only draft purchase orders can be deleted.'], 422);
        }

        \Illuminate\Support\Facades\DB::transaction(function () use ($purchase) {
            $purchase->items()->delete();
            $purchase->delete();
        });

        return response()->json(['message' => 'Draft purchase order deleted successfully.']);
    }

    public function approve(Request $r, int $id, PurchaseService $service)
    {
        $data = $r->validate(['idempotency_key' => 'required|uuid']);

        return response()->json($service->approvePo($r->user(), $id, $data['idempotency_key']));
    }

    public function cancel(Request $r, int $id, PurchaseService $service)
    {
        $data = $r->validate(['reason' => 'nullable|string|max:1000']);

        return response()->json($service->cancel($r->user(), $id, $data['reason'] ?? null));
    }

    public function shortClose(Request $r, int $id, PurchaseService $service)
    {
        $data = $r->validate(['reason' => 'required|string|min:3|max:1000']);

        return response()->json($service->shortClose($r->user(), $id, $data['reason']));
    }

    public function returns(Request $r, int $id)
    {
        Gate::authorize('purchases.view');
        $purchase = BranchAccess::query(Purchase::query(), $r->user())->findOrFail($id);

        return $purchase->returns()->with(['items.product:id,name,sku', 'creator:id,name', 'approver:id,name'])->get();
    }

    public function storeReturn(Request $r, int $id, PurchaseService $service)
    {
        $data = $r->validate([
            'idempotency_key' => 'required|uuid',
            'reason' => 'required|string|min:3|max:2000',
            'lines' => 'required|array|min:1|max:100',
            'lines.*.purchase_item_id' => 'sometimes|integer',
            'lines.*.product_id' => 'required_without:lines.*.purchase_item_id|integer',
            'lines.*.quantity_returned' => 'required|numeric|gt:0|max:100000|decimal:0,3',
        ] + \App\Support\TrackingRules::for('lines.*.tracking'));

        return response()->json($service->createReturn($r->user(), $id, $data), 201);
    }
}
