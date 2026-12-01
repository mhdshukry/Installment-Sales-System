<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\PurchaseReceipt;
use App\Models\Supplier;
use App\Support\BranchAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class SupplierProcurementController extends Controller
{
    public function overview(Request $r, int $supplierId)
    {
        Gate::authorize('suppliers.view');
        Gate::authorize('purchases.view');

        $supplier = Supplier::with('branch:id,name,code')->findOrFail($supplierId);
        BranchAccess::ensure($r->user(), $supplier->branch_id);

        $purchases = Purchase::query()
            ->where('supplier_id', $supplier->id)
            ->with([
                'warehouse:id,name,code',
                'items.product:id,name,sku,unit,batch_tracked,serial_tracked,cost_price,cash_price,wholesale_price,installment_price',
                'items.receiptItems',
                'receipts.receiver:id,name',
            ])
            ->withCount(['items', 'receipts'])
            ->latest('id')
            ->get();

        $payments = DB::table('supplier_payments as sp')
            ->join('purchases as p', 'p.id', '=', 'sp.purchase_id')
            ->leftJoin('users as creator', 'creator.id', '=', 'sp.created_by')
            ->leftJoin('users as approver', 'approver.id', '=', 'sp.approved_by')
            ->where('p.supplier_id', $supplier->id)
            ->select(
                'sp.id',
                'sp.receipt',
                'sp.purchase_id',
                'p.document_number as purchase_ref',
                'p.reference as purchase_uuid',
                'sp.amount',
                'sp.method',
                'sp.external_reference',
                'sp.status',
                'sp.created_at',
                'sp.created_by',
                'sp.approved_by',
                'creator.name as creator_name',
                'approver.name as approver_name'
            )
            ->orderByDesc('sp.id')
            ->get();

        $receipts = PurchaseReceipt::query()
            ->whereIn('purchase_id', $purchases->pluck('id'))
            ->with([
                'purchase:id,document_number,reference',
                'warehouse:id,name,code',
                'receiver:id,name',
                'items.product:id,name,sku,unit',
            ])
            ->orderByDesc('id')
            ->get();

        // Build unified supplied items + vendor catalog matrix
        $catalogRows = DB::table('product_supplier as ps')
            ->join('products as prod', 'prod.id', '=', 'ps.product_id')
            ->where('ps.supplier_id', $supplier->id)
            ->select(
                'prod.id as product_id',
                'prod.sku',
                'prod.name',
                'prod.unit',
                'prod.batch_tracked',
                'prod.serial_tracked',
                'prod.cost_price as default_cost_price',
                'prod.cash_price',
                'ps.supplier_sku',
                'ps.agreed_unit_cost',
                'ps.last_unit_cost',
                'ps.lead_time_days',
                'ps.is_preferred'
            )
            ->get()
            ->keyBy('product_id');

        $receivedByProduct = DB::table('purchase_receipt_items as pri')
            ->join('purchase_receipts as pr', 'pr.id', '=', 'pri.purchase_receipt_id')
            ->join('purchases as p', 'p.id', '=', 'pr.purchase_id')
            ->where('p.supplier_id', $supplier->id)
            ->groupBy('pri.product_id')
            ->pluck(DB::raw('SUM(pri.quantity_received) as qty'), 'pri.product_id');

        $historyRows = DB::table('purchase_items as pi')
            ->join('purchases as p', 'p.id', '=', 'pi.purchase_id')
            ->join('products as prod', 'prod.id', '=', 'pi.product_id')
            ->where('p.supplier_id', $supplier->id)
            ->where('p.is_draft', false)
            ->groupBy('pi.product_id', 'prod.sku', 'prod.name', 'prod.unit', 'prod.batch_tracked', 'prod.serial_tracked', 'prod.cost_price', 'prod.cash_price')
            ->select(
                'pi.product_id',
                'prod.sku',
                'prod.name',
                'prod.unit',
                'prod.batch_tracked',
                'prod.serial_tracked',
                'prod.cost_price as default_cost_price',
                'prod.cash_price',
                DB::raw('SUM(pi.quantity) as total_qty_ordered'),
                DB::raw("SUM(CASE WHEN p.status = 'received' AND NOT EXISTS (SELECT 1 FROM purchase_receipt_items pri WHERE pri.purchase_item_id = pi.id) THEN pi.quantity ELSE 0 END) as legacy_received_qty"),
                DB::raw('COUNT(DISTINCT p.id) as orders_count'),
                DB::raw('MAX(pi.unit_cost) as latest_unit_cost'),
                DB::raw('MAX(p.created_at) as last_ordered_at')
            )
            ->get()
            ->keyBy('product_id');

        $allProductIds = $catalogRows->keys()->merge($historyRows->keys())->unique()->values();
        $suppliedItems = $allProductIds->map(function ($pid) use ($catalogRows, $historyRows, $receivedByProduct) {
            $cat = $catalogRows->get($pid);
            $hist = $historyRows->get($pid);
            $base = $cat ?: $hist;
            $qtyReceived = (float) ($receivedByProduct->get($pid) ?? 0) + (float) ($hist->legacy_received_qty ?? 0);

            return [
                'product_id' => (int) $pid,
                'sku' => $base->sku,
                'name' => $base->name,
                'unit' => $base->unit ?? 'pcs',
                'batch_tracked' => (bool) $base->batch_tracked,
                'serial_tracked' => (bool) $base->serial_tracked,
                'default_cost_price' => (float) ($base->default_cost_price ?? 0),
                'cash_price' => (float) ($base->cash_price ?? 0),
                'in_catalog' => (bool) $cat,
                'supplier_sku' => $cat?->supplier_sku,
                'agreed_unit_cost' => $cat?->agreed_unit_cost !== null ? (float) $cat->agreed_unit_cost : null,
                'last_unit_cost' => $cat?->last_unit_cost !== null
                    ? (float) $cat->last_unit_cost
                    : ($hist?->latest_unit_cost !== null ? (float) $hist->latest_unit_cost : null),
                'lead_time_days' => $cat?->lead_time_days !== null ? (int) $cat->lead_time_days : null,
                'is_preferred' => (bool) ($cat?->is_preferred ?? false),
                'total_qty_ordered' => (float) ($hist->total_qty_ordered ?? 0),
                'total_qty_received' => $qtyReceived,
                'orders_count' => (int) ($hist->orders_count ?? 0),
                'last_ordered_at' => $hist->last_ordered_at ?? null,
            ];
        })->values();

        $totalPurchased = $supplier->total_purchased;
        $totalPaid = $supplier->total_paid;

        return response()->json([
            'supplier' => $supplier,
            'summary' => [
                'total_purchased' => $totalPurchased,
                'total_paid' => $totalPaid,
                'outstanding_balance' => round($totalPurchased - $totalPaid, 2),
                'total_orders' => $purchases->count(),
                'received_orders' => $purchases->where('status', 'received')->count(),
                'partial_orders' => $purchases->where('status', 'partial')->count(),
                'pending_orders' => $purchases->where('status', 'pending')->count(),
                'total_receipts' => $receipts->count(),
                'supplied_items_count' => $suppliedItems->count(),
            ],
            'purchases' => $purchases,
            'payments' => $payments,
            'receipts' => $receipts,
            'supplied_items' => $suppliedItems,
        ]);
    }

    public function assignProduct(Request $r, int $supplierId)
    {
        Gate::authorize('suppliers.update');

        $supplier = Supplier::findOrFail($supplierId);
        BranchAccess::ensure($r->user(), $supplier->branch_id);

        $data = $r->validate([
            'product_id' => 'required|integer|exists:products,id',
            'supplier_sku' => 'nullable|string|max:100',
            'agreed_unit_cost' => 'nullable|numeric|min:0|max:99999999|decimal:0,2',
            'lead_time_days' => 'nullable|integer|min:0|max:365',
            'is_preferred' => 'sometimes|boolean',
        ]);

        Product::findOrFail($data['product_id']);

        DB::table('product_supplier')->updateOrInsert(
            ['supplier_id' => $supplier->id, 'product_id' => (int) $data['product_id']],
            [
                'supplier_sku' => $data['supplier_sku'] ?? null,
                'agreed_unit_cost' => $data['agreed_unit_cost'] ?? null,
                'lead_time_days' => $data['lead_time_days'] ?? null,
                'is_preferred' => (bool) ($data['is_preferred'] ?? false),
                'updated_at' => now(),
                'created_at' => now(),
            ]
        );

        return response()->json(['message' => 'Product assigned to supplier catalog.'], 201);
    }

    public function removeProduct(Request $r, int $supplierId, int $productId)
    {
        Gate::authorize('suppliers.update');

        $supplier = Supplier::findOrFail($supplierId);
        BranchAccess::ensure($r->user(), $supplier->branch_id);

        DB::table('product_supplier')
            ->where('supplier_id', $supplier->id)
            ->where('product_id', $productId)
            ->delete();

        return response()->json(['message' => 'Product removed from supplier catalog.']);
    }
}
