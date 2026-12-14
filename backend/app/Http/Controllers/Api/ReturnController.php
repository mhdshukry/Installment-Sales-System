<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\ReturnService;
use App\Services\AuditService;
use App\Support\BranchAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class ReturnController extends Controller
{
    public function index(Request $r)
    {
        Gate::authorize('returns.view');
        $q = DB::table('sale_returns as sr')
            ->join('sales as s', 's.id', '=', 'sr.sale_id')
            ->leftJoin('customers as c', 'c.id', '=', 's.customer_id')
            ->leftJoin('branches as b', 'b.id', '=', 'sr.branch_id')
            ->leftJoin('inventory_locations as il', 'il.id', '=', 'sr.inventory_location_id')
            ->leftJoin('users as u_creator', 'u_creator.id', '=', 'sr.created_by')
            ->leftJoin('users as u_approver', 'u_approver.id', '=', 'sr.approved_by');

        if (! $r->user()->hasRole('Super Administrator')) {
            $q->whereIn('sr.branch_id', $r->user()->branches()->select('branches.id'));
        }
        if ($r->filled('branch_id')) {
            $bId = $r->integer('branch_id');
            BranchAccess::ensure($r->user(), $bId);
            $q->where('sr.branch_id', $bId);
        }

        $records = $q->leftJoin('installment_accounts as ia', 'ia.sale_id', '=', 's.id')
            ->select(
                'sr.*',
                's.document_number as invoice_number',
                'ia.id as installment_account_id',
                DB::raw('COALESCE(ia.document_number, ia.reference) as installment_account_no'),
                'c.id as customer_id',
                'c.name as customer_name',
                'c.phone as customer_phone',
                'c.identity_number as customer_nic',
                'c.address as customer_address',
                'b.name as branch_name',
                'il.name as location_name',
                'u_creator.name as created_by_name',
                'u_approver.name as approved_by_name'
            )->latest('sr.id')->paginate(50);

        // Fetch return items for each record
        $returnIds = collect($records->items())->pluck('id')->all();
        $itemsByReturn = DB::table('return_items as ri')
            ->join('sale_items as si', 'si.id', '=', 'ri.sale_item_id')
            ->join('products as p', 'p.id', '=', 'si.product_id')
            ->whereIn('ri.sale_return_id', $returnIds)
            ->select('ri.*', 'p.name as product_name', 'p.sku', 'si.unit_price')
            ->get()
            ->groupBy('sale_return_id');

        $records->getCollection()->transform(function ($item) use ($itemsByReturn) {
            $itemItems = $itemsByReturn->get($item->id, collect());
            $firstItem = $itemItems->first();
            $qty = $firstItem ? (float) $firstItem->quantity : 1.0;
            $refundTotal = (float) $item->refund_total;
            $unitPrice = $firstItem && isset($firstItem->unit_price)
                ? (float) $firstItem->unit_price
                : ($qty > 0 ? round($refundTotal / $qty, 2) : $refundTotal);
            $item->return_number = 'RET-' . date('Y', strtotime($item->created_at)) . '-' . str_pad($item->id, 4, '0', STR_PAD_LEFT);
            $item->product_name = $firstItem ? $firstItem->product_name : 'Returned Goods';
            $item->sku = $firstItem ? $firstItem->sku : '—';
            $item->quantity = $qty;
            $item->original_price = $unitPrice;
            $item->refund_amount = $refundTotal;
            $item->net_refund_payable = (float) ($item->net_refund_payable ?? $item->refund_total);
            $item->restocking_fee = (float) ($item->restocking_fee ?? 0);
            $item->sale_type = $item->installment_account_id ? 'installment' : 'cash';
            $item->condition = $item->condition ?? 'resellable';
            $item->condition_grade = $item->condition_grade ?? ($item->condition === 'damaged' ? 'B_Grade_Minor_Damage' : ($item->condition === 'defective' ? 'C_Grade_Defective_RMA' : 'A_Grade_Resellable'));
            $item->return_reason_category = $item->return_reason_category ?? 'customer_remorse';
            $item->action_type = $item->action_type ?? ($item->installment_account_id ? 'installment_credit_reversal' : 'full_refund');
            $item->handled_by = $item->handled_by ?? ($item->created_by_name ?? 'Staff');
            $item->date = substr($item->created_at, 0, 10);
            if (isset($item->inspection_checklist) && is_string($item->inspection_checklist)) {
                $item->inspection_checklist = json_decode($item->inspection_checklist, true);
            }
            $item->items = $itemItems;
            return $item;
        });

        return response()->json($records);
    }

    public function show(Request $r, int $id)
    {
        Gate::authorize('returns.view');
        $item = DB::table('sale_returns as sr')
            ->join('sales as s', 's.id', '=', 'sr.sale_id')
            ->leftJoin('installment_accounts as ia', 'ia.sale_id', '=', 's.id')
            ->leftJoin('customers as c', 'c.id', '=', 's.customer_id')
            ->leftJoin('branches as b', 'b.id', '=', 'sr.branch_id')
            ->leftJoin('inventory_locations as il', 'il.id', '=', 'sr.inventory_location_id')
            ->leftJoin('users as u_creator', 'u_creator.id', '=', 'sr.created_by')
            ->leftJoin('users as u_approver', 'u_approver.id', '=', 'sr.approved_by')
            ->where('sr.id', $id)
            ->select(
                'sr.*',
                's.document_number as invoice_number',
                'ia.id as installment_account_id',
                DB::raw('COALESCE(ia.document_number, ia.reference) as installment_account_no'),
                'c.id as customer_id',
                'c.name as customer_name',
                'c.phone as customer_phone',
                'c.identity_number as customer_nic',
                'c.address as customer_address',
                'b.name as branch_name',
                'il.name as location_name',
                'u_creator.name as created_by_name',
                'u_approver.name as approved_by_name'
            )->first();

        abort_unless($item, 404, 'Return record not found');
        if (! $r->user()->hasRole('Super Administrator')) {
            abort_unless($r->user()->branches()->where('branches.id', $item->branch_id)->exists(), 403);
        }

        $items = DB::table('return_items as ri')
            ->join('sale_items as si', 'si.id', '=', 'ri.sale_item_id')
            ->join('products as p', 'p.id', '=', 'si.product_id')
            ->where('ri.sale_return_id', $id)
            ->select('ri.*', 'p.name as product_name', 'p.sku', 'si.unit_price')
            ->get();

        $firstItem = $items->first();
        $qty = $firstItem ? (float) $firstItem->quantity : 1.0;
        $refundTotal = (float) $item->refund_total;
        $unitPrice = $firstItem && isset($firstItem->unit_price)
            ? (float) $firstItem->unit_price
            : ($qty > 0 ? round($refundTotal / $qty, 2) : $refundTotal);
        $item->return_number = 'RET-' . date('Y', strtotime($item->created_at)) . '-' . str_pad($item->id, 4, '0', STR_PAD_LEFT);
        $item->product_name = $firstItem ? $firstItem->product_name : 'Returned Goods';
        $item->sku = $firstItem ? $firstItem->sku : '—';
        $item->quantity = $qty;
        $item->original_price = $unitPrice;
        $item->refund_amount = $refundTotal;
        $item->net_refund_payable = (float) ($item->net_refund_payable ?? $item->refund_total);
        $item->restocking_fee = (float) ($item->restocking_fee ?? 0);
        $item->sale_type = $item->installment_account_id ? 'installment' : 'cash';
        $item->condition = $item->condition ?? 'resellable';
        $item->condition_grade = $item->condition_grade ?? ($item->condition === 'damaged' ? 'B_Grade_Minor_Damage' : ($item->condition === 'defective' ? 'C_Grade_Defective_RMA' : 'A_Grade_Resellable'));
        $item->return_reason_category = $item->return_reason_category ?? 'customer_remorse';
        $item->action_type = $item->action_type ?? ($item->installment_account_id ? 'installment_credit_reversal' : 'full_refund');
        $item->handled_by = $item->handled_by ?? ($item->created_by_name ?? 'Staff');
        if (isset($item->inspection_checklist) && is_string($item->inspection_checklist)) $item->inspection_checklist = json_decode($item->inspection_checklist, true);
        $item->date = substr($item->created_at, 0, 10);
        $item->items = $items;
        $item->payment_methods = DB::table('sale_payments')->where('sale_id', $item->sale_id)->distinct()->pluck('method')->all();

        return response()->json($item);
    }

    public function store(Request $r, ReturnService $service)
    {
        if (!$r->has('idempotency_key')) {
            $r->merge(['idempotency_key' => (string) \Illuminate\Support\Str::uuid()]);
        }

        /*
        // Legacy fallback selection is intentionally disabled: a return must name its original sale and items.
        if (!$r->has('sale_id') || !DB::table('sales')->where('id', $r->input('sale_id'))->exists()) {
            $sale = null;
            if ($r->filled('invoice_number')) {
                $sale = DB::table('sales')->where('document_number', $r->input('invoice_number'))->first();
            }
            if (!$sale && $r->filled('customer_id')) {
                $sale = DB::table('sales')->where('customer_id', $r->input('customer_id'))->latest('id')->first();
            }
            if (!$sale) {
                // Find latest cash sale
                $sale = DB::table('sales')->latest('id')->first();
            }
            if ($sale) {
                $r->merge(['sale_id' => $sale->id]);
            }
        }

        $saleId = $r->input('sale_id');
        $sale = $saleId ? DB::table('sales')->where('id', $saleId)->first() : null;

        // If inventory_location_id is missing, pick the warehouse in the branch
        if (!$r->has('inventory_location_id') || !DB::table('inventory_locations')->where('id', $r->input('inventory_location_id'))->exists()) {
            $loc = DB::table('inventory_locations')
                ->where('type', 'warehouse')
                ->when($sale, fn($q) => $q->where('branch_id', $sale->branch_id))
                ->first();
            if ($loc) {
                $r->merge(['inventory_location_id' => $loc->id]);
            }
        }

        // If items are missing or sale_item_id is not set, resolve from sale items
        $items = $r->input('items', []);
        if (empty($items) && $saleId) {
            $saleItem = DB::table('sale_items')->where('sale_id', $saleId)->first();
            if ($saleItem) {
                $items = [[
                    'sale_item_id' => $saleItem->id,
                    'quantity' => (float) ($r->input('quantity', 1)),
                ]];
                $r->merge(['items' => $items]);
            }
        } else {
            $adjustedItems = [];
            foreach ($items as $item) {
                if (empty($item['sale_item_id']) && $saleId) {
                    $si = DB::table('sale_items')->where('sale_id', $saleId)->first();
                    if ($si) {
                        $item['sale_item_id'] = $si->id;
                    }
                }
                $adjustedItems[] = $item;
            }
            $r->merge(['items' => $adjustedItems]);
        }

        if (!$r->has('reason')) {
            $r->merge(['reason' => $r->input('return_reason', 'Customer return requested')]);
        }

        */
        $data = $r->validate([
            'sale_id' => 'required|integer|exists:sales,id',
            'inventory_location_id' => 'required|integer|exists:inventory_locations,id',
            'reason' => 'required|string|min:5|max:2000',
            'items' => 'required|array|min:1|max:100',
            'items.*.sale_item_id' => 'required|integer|distinct|exists:sale_items,id',
            'items.*.quantity' => 'required|numeric|gt:0|max:100000|decimal:0,3',
            'condition' => 'nullable|string|max:50',
            'condition_grade' => 'nullable|string|max:50',
            'return_reason_category' => 'nullable|string|max:50',
            'inspection_notes' => 'nullable|string|max:2000',
            'inspection_checklist' => 'nullable|array',
            'action_type' => 'nullable|string|max:50',
            'restocking_fee' => 'nullable|numeric|min:0',
            'net_refund_payable' => 'nullable|numeric|min:0',
            'refund_method' => 'nullable|string|max:50',
            'restock_warehouse' => 'nullable|string|max:255',
            'handled_by' => 'nullable|string|max:255',
            'inspected_by' => 'nullable|string|max:255',
            'idempotency_key' => 'required|uuid',
        ] + \App\Support\TrackingRules::for('items.*.tracking'));

        $result = $service->request($r->user(), $data);

        /* Approval is a separate maker-checker operation.
        if ($r->boolean('immediate_approval') || $r->input('status') === 'approved') {
            try {
                $service->approve($r->user(), $result['id'], [
                    'condition' => 'resellable',
                    'method' => 'cash',
                    'idempotency_key' => (string) \Illuminate\Support\Str::uuid(),
                ]);
                $result['status'] = 'approved';
            } catch (\Throwable $e) {
                // Return created as pending if approve rule prevented immediate auto-approval
            }
        }

        */
        return response()->json($result, 201);
    }

    public function approve(Request $r, int $id, ReturnService $service)
    {
        if (!$r->has('idempotency_key')) {
            $r->merge(['idempotency_key' => (string) \Illuminate\Support\Str::uuid()]);
        }
        $data = $r->validate([
            'condition' => 'required|in:resellable,damaged,defective',
            'method' => 'required|in:cash,card,bank_transfer',
            'external_reference' => 'nullable|required_unless:method,cash|string|max:255',
            'idempotency_key' => 'required|uuid',
        ]);

        return response()->json($service->approve($r->user(), $id, $data));
    }

    public function reject(Request $r, int $id, ReturnService $service)
    {
        $data = $r->validate(['reason' => 'nullable|string|max:1000']);

        return response()->json($service->reject($r->user(), $id, $data));
    }

    public function update(Request $r, int $id)
    {
        Gate::authorize('returns.create');
        $data = $r->validate([
            'refund_amount' => 'prohibited',
            'refund_total' => 'prohibited',
            'restocking_fee' => 'prohibited',
            'net_refund_payable' => 'prohibited',
            'refund_method' => 'prohibited',
            'status' => 'prohibited',
            'reason' => 'sometimes|required|string|min:5|max:2000',
            'return_reason' => 'sometimes|required|string|min:5|max:2000',
            'condition' => 'sometimes|in:resellable,damaged,defective',
            'condition_grade' => 'sometimes|nullable|string|max:100',
            'return_reason_category' => 'sometimes|nullable|string|max:100',
            'inspection_notes' => 'sometimes|nullable|string|max:2000',
            'inspection_checklist' => 'sometimes|nullable|array',
            'inspection_checklist.*' => 'boolean',
            'action_type' => 'sometimes|nullable|string|max:100',
            'restock_warehouse' => 'sometimes|nullable|string|max:255',
            'handled_by' => 'sometimes|nullable|string|max:255',
            'inspected_by' => 'sometimes|nullable|string|max:255',
        ]);
        return DB::transaction(function () use ($r, $id, $data) {
        $ret = DB::table('sale_returns')->where('id', $id)->lockForUpdate()->first();
        abort_unless($ret, 404, 'Return record not found');
        BranchAccess::ensure($r->user(), $ret->branch_id);
        abort_unless($ret->status === 'pending', 409, 'Only pending returns can be edited.');
        $updateData = [];
        /* Legacy unvalidated financial and inspection updates are disabled.
        if ($r->has('return_reason') || $r->has('reason')) {
            $updateData['reason'] = $r->input('return_reason', $r->input('reason'));
        }
        if ($r->has('condition')) $updateData['condition'] = $r->input('condition');
        if ($r->has('condition_grade')) $updateData['condition_grade'] = $r->input('condition_grade');
        if ($r->has('return_reason_category')) $updateData['return_reason_category'] = $r->input('return_reason_category');
        if ($r->has('inspection_notes')) $updateData['inspection_notes'] = $r->input('inspection_notes');
        if ($r->has('inspection_checklist')) {
            $updateData['inspection_checklist'] = is_array($r->input('inspection_checklist'))
                ? json_encode($r->input('inspection_checklist'))
                : $r->input('inspection_checklist');
        }
        if ($r->has('action_type')) $updateData['action_type'] = $r->input('action_type');
        if ($r->has('restocking_fee')) $updateData['restocking_fee'] = $r->input('restocking_fee');
        if ($r->has('net_refund_payable')) $updateData['net_refund_payable'] = $r->input('net_refund_payable');
        if ($r->has('refund_method')) $updateData['refund_method'] = $r->input('refund_method');
        if ($r->has('restock_warehouse')) $updateData['restock_warehouse'] = $r->input('restock_warehouse');
        if ($r->has('handled_by')) $updateData['handled_by'] = $r->input('handled_by');
        if ($r->has('inspected_by')) $updateData['inspected_by'] = $r->input('inspected_by');
        if ($r->has('refund_amount') || $r->has('refund_total')) {
            $updateData['refund_total'] = $r->input('refund_amount', $r->input('refund_total'));
        }

        */
        $updateData = collect($data)->except(['return_reason', 'inspection_checklist'])->all();
        if (isset($data['return_reason'])) $updateData['reason'] = $data['return_reason'];
        if (array_key_exists('inspection_checklist', $data)) $updateData['inspection_checklist'] = json_encode($data['inspection_checklist']);
        $updateData['updated_at'] = now();
        DB::table('sale_returns')->where('id', $id)->update($updateData);
        app(AuditService::class)->record($r->user()->id, $ret->branch_id, 'returns.update', 'return', $id);
        return response()->json(['message' => 'Return record updated successfully']);
        });
    }

    public function destroy(Request $r, int $id)
    {
        Gate::authorize('returns.create');
        return DB::transaction(function () use ($r, $id) {
        $ret = DB::table('sale_returns')->where('id', $id)->lockForUpdate()->first();
        abort_unless($ret, 404, 'Return record not found');
        BranchAccess::ensure($r->user(), $ret->branch_id);
        abort_unless($ret->status === 'pending', 422, 'Only pending returns can be deleted.');

        DB::table('return_items')->where('sale_return_id', $id)->delete();
        DB::table('sale_returns')->where('id', $id)->delete();
        app(AuditService::class)->record($r->user()->id, $ret->branch_id, 'returns.delete', 'return', $id);

        return response()->json(['message' => 'Pending return deleted successfully.']);
        });
    }
}
