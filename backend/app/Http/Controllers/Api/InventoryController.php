<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StockRequest;
use App\Models\InventoryLocation;
use App\Services\StockApprovalService;
use App\Support\BranchAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class InventoryController extends Controller
{
    public function batches(Request $r)
    {
        $user = $r->user();
        abort_unless(
            $user && (
                $user->can('inventory.view')
                || $user->can('inventory.transfer')
                || $user->can('inventory.adjust')
                || $user->can('inventory.approve')
                || $user->can('warehouses.view')
                || $user->can('sales.create')
                || $user->can('purchases.view')
                || $user->can('purchases.create')
                || $user->can('reports.view')
            ),
            403,
            'This action is unauthorized.'
        );
        $canViewCost = $user && (
            $user->hasRole('Super Administrator')
            || $user->can('inventory.view_cost')
            || $user->can('products.view_cost')
        );

        $data = $r->validate(['product_id' => 'sometimes|integer|exists:products,id', 'per_page' => 'sometimes|integer|min:1|max:100']);
        $costSelect = $canViewCost ? 'batch.cost_price' : 'NULL as cost_price';
        $defaultCostSelect = $canViewCost ? 'p.cost_price as default_cost_price' : 'NULL as default_cost_price';

        $query = DB::table('batch_balances as b')
            ->join('product_batches as batch', 'batch.id', '=', 'b.product_batch_id')
            ->join('products as p', 'p.id', '=', 'batch.product_id')
            ->join('inventory_locations as l', 'l.id', '=', 'b.inventory_location_id')
            ->select(
                'batch.id',
                'batch.number',
                'batch.expires_on',
                DB::raw($costSelect),
                'batch.cash_price',
                'batch.wholesale_price',
                'batch.installment_price',
                'batch.notes',
                'batch.created_at',
                'p.id as product_id',
                'p.name as product_name',
                'p.sku',
                'p.barcode',
                DB::raw($defaultCostSelect),
                'p.cash_price as default_cash_price',
                'l.id as location_id',
                'l.name as location_name',
                'l.branch_id',
                'b.quantity'
            );
        if (! $r->user()->hasRole('Super Administrator')) {
            $query->whereIn('l.branch_id', $r->user()->branches()->select('branches.id'));
        }
        if ($r->filled('branch_id')) {
            $bId = $r->integer('branch_id');
            BranchAccess::ensure($r->user(), $bId);
            $query->where('l.branch_id', $bId);
        }
        if (isset($data['product_id'])) $query->where('p.id', $data['product_id']);

        $paginated = $query->orderBy('batch.id')->orderBy('l.id')->paginate($data['per_page'] ?? 50);

        $batchIds = $paginated->getCollection()->pluck('id')->unique()->values()->all();
        if (! empty($batchIds)) {
            $movements = DB::table('tracking_movements as tm')
                ->join('stock_movements as sm', 'sm.id', '=', 'tm.stock_movement_id')
                ->whereIn('tm.product_batch_id', $batchIds)
                ->where('tm.quantity', '>', 0)
                ->orderBy('tm.id')
                ->get(['tm.product_batch_id', 'tm.quantity as received_qty', 'sm.type', 'sm.operation_id', 'sm.reason', 'sm.created_at as movement_at']);

            $opIds = $movements->pluck('operation_id')->filter()->unique()->values()->all();
            $purchasesByRef = ! empty($opIds)
                ? DB::table('purchases as pur')
                    ->leftJoin('suppliers as sup', 'sup.id', '=', 'pur.supplier_id')
                    ->whereIn('pur.reference', $opIds)
                    ->get([
                        'pur.id as purchase_id',
                        'pur.reference as purchase_reference',
                        'pur.document_number as po_number',
                        'pur.supplier_id',
                        'sup.name as supplier_name',
                        'pur.created_at as purchase_created_at',
                    ])
                    ->keyBy('purchase_reference')
                : collect();

            $grnNumbers = [];
            foreach ($movements as $m) {
                if (preg_match('/^GRN\s+([^\s(]+)/i', (string) $m->reason, $matches)) {
                    $grnNumbers[] = $matches[1];
                }
            }
            $receiptsByGrn = ! empty($grnNumbers)
                ? DB::table('purchase_receipts as pr')
                    ->join('purchases as pur', 'pur.id', '=', 'pr.purchase_id')
                    ->leftJoin('suppliers as sup', 'sup.id', '=', 'pur.supplier_id')
                    ->whereIn('pr.grn_number', array_unique($grnNumbers))
                    ->get([
                        'pr.grn_number',
                        'pr.received_at',
                        'pur.id as purchase_id',
                        'pur.reference as purchase_reference',
                        'pur.document_number as po_number',
                        'pur.supplier_id',
                        'sup.name as supplier_name',
                    ])
                    ->keyBy('grn_number')
                : collect();

            $metaByBatch = [];
            $initialQtyByBatch = [];
            foreach ($movements as $m) {
                $bid = (int) $m->product_batch_id;
                $initialQtyByBatch[$bid] = ($initialQtyByBatch[$bid] ?? 0.0) + (float) $m->received_qty;
                if (isset($metaByBatch[$bid])) {
                    continue;
                }
                if ($m->type === 'purchase') {
                    $grnCode = null;
                    if (preg_match('/^GRN\s+([^\s(]+)/i', (string) $m->reason, $matches)) {
                        $grnCode = $matches[1];
                    }
                    $receipt = $grnCode ? $receiptsByGrn->get($grnCode) : null;
                    $purchase = $receipt ?: $purchasesByRef->get((string) $m->operation_id);
                    $metaByBatch[$bid] = [
                        'supplier_id' => $purchase->supplier_id ?? 0,
                        'supplier_name' => $purchase->supplier_name ?? null,
                        'po_number' => $purchase->po_number ?? ($purchase->purchase_reference ?? null),
                        'grn_number' => $grnCode ?: 'GRN',
                        'purchase_date' => isset($receipt->received_at)
                            ? substr((string) $receipt->received_at, 0, 10)
                            : substr((string) ($m->movement_at ?? ''), 0, 10),
                    ];
                }
            }

            $paginated->getCollection()->transform(function ($row) use ($metaByBatch, $initialQtyByBatch) {
                $bid = (int) $row->id;
                $meta = $metaByBatch[$bid] ?? [];
                $row->supplier_id = $meta['supplier_id'] ?? 0;
                $row->supplier_name = $meta['supplier_name'] ?? 'Direct Stock / Opening';
                $row->po_number = $meta['po_number'] ?? 'Opening Stock';
                $row->grn_number = $meta['grn_number'] ?? 'ADJ';
                $row->purchase_date = $meta['purchase_date'] ?? substr((string) $row->created_at, 0, 10);
                $row->initial_quantity = $initialQtyByBatch[$bid] ?? (float) $row->quantity;
                return $row;
            });
        }

        return $paginated;
    }

    public function updateBatchPrices(Request $r, int $id)
    {
        Gate::authorize('inventory.adjust');
        $data = $r->validate([
            'cash_price' => 'nullable|numeric|min:0',
            'wholesale_price' => 'nullable|numeric|min:0',
            'installment_price' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string|max:500',
        ]);

        $batch = \App\Models\ProductBatch::findOrFail($id);
        if (! $r->user()->hasRole('Super Administrator')) {
            $userBranchIds = $r->user()->branches()->pluck('branches.id')->all();
            $hasBalanceAccess = DB::table('batch_balances as bb')
                ->join('inventory_locations as l', 'l.id', '=', 'bb.inventory_location_id')
                ->where('bb.product_batch_id', $batch->id)
                ->whereIn('l.branch_id', $userBranchIds ?: [-1])
                ->exists();
            if (! $hasBalanceAccess) {
                $hasMovementAccess = DB::table('tracking_movements as tm')
                    ->join('stock_movements as sm', 'sm.id', '=', 'tm.stock_movement_id')
                    ->join('inventory_locations as l', 'l.id', '=', 'sm.inventory_location_id')
                    ->where('tm.product_batch_id', $batch->id)
                    ->whereIn('l.branch_id', $userBranchIds ?: [-1])
                    ->exists();
                abort_unless($hasMovementAccess, 403, 'You do not have branch access to modify this batch.');
            }
        }
        $batch->update(array_filter($data, fn($v) => !is_null($v)));

        return response()->json([
            'message' => 'Batch prices updated successfully.',
            'batch' => $batch->fresh(),
        ]);
    }

    public function locations(Request $r)
    {
        $user = $r->user();
        abort_unless(
            $user && (
                $user->can('inventory.view')
                || $user->can('inventory.transfer')
                || $user->can('inventory.adjust')
                || $user->can('inventory.approve')
                || $user->can('warehouses.view')
                || $user->can('warehouses.create')
                || $user->can('warehouses.update')
                || $user->can('sales.create')
                || $user->can('sales.view')
                || $user->can('purchases.view')
                || $user->can('purchases.create')
                || $user->can('purchases.approve')
                || $user->can('installments.create')
                || $user->can('installments.view')
                || $user->can('returns.view')
                || $user->can('returns.create')
                || $user->can('service.view')
                || $user->can('service.create')
                || $user->can('trips.view')
                || $user->can('trips.manage')
                || $user->can('trips.approve')
                || $user->can('trips.operate')
                || $user->can('reports.view')
            ),
            403,
            'This action is unauthorized.'
        );
        $canViewCost = $user && (
            $user->hasRole('Super Administrator')
            || $user->can('inventory.view_cost')
            || $user->can('products.view_cost')
        );

        $perPage = (int) $r->query('per_page', 50);

        $locQuery = BranchAccess::query(InventoryLocation::query(), $r->user());
        if ($r->filled('branch_id')) {
            $bId = $r->integer('branch_id');
            BranchAccess::ensure($r->user(), $bId);
            $locQuery->where('branch_id', $bId);
        }

        $locQuery->select('inventory_locations.*');
        if ($canViewCost) {
            $locQuery->selectSub(
                DB::table('stock_balances')
                    ->selectRaw('COALESCE(SUM(quantity * average_cost), 0)')
                    ->whereColumn('inventory_location_id', 'inventory_locations.id'),
                'valuation_lkr'
            );
        } else {
            // Avoid a non-aggregated scalar subquery on stock_balances which triggers SQL error 1242 when a location holds multiple products.
            $locQuery->selectRaw('0 as valuation_lkr');
        }

        $paginated = $locQuery
            ->with(['branch:id,name,code,address,phone', 'warehouse:id,branch_id,name,code,warehouse_type,address,manager,phone,email,bin_capacity,operating_hours,security_type,active', 'vehicle:id,registration_number,make,model'])
            ->withCount('balances')
            ->withSum('balances as total_units', 'quantity')
            ->orderBy('id')
            ->paginate($perPage);

        $facilityFilter = trim((string) $r->query('facility_role', ''));
        $paginated->getCollection()->transform(function (InventoryLocation $loc) {
            $loc->setAttribute('facility_role', $loc->facilityRole());
            return $loc;
        });
        if ($facilityFilter !== '') {
            $paginated->setCollection(
                $paginated->getCollection()->filter(fn (InventoryLocation $loc) => $loc->getAttribute('facility_role') === $facilityFilter)->values()
            );
        }

        return $paginated;
    }

    public function balances(Request $r, int $location)
    {
        $user = $r->user();
        abort_unless(
            $user && (
                $user->can('inventory.view')
                || $user->can('inventory.transfer')
                || $user->can('inventory.adjust')
                || $user->can('inventory.approve')
                || $user->can('warehouses.view')
                || $user->can('sales.create')
                || $user->can('sales.view')
                || $user->can('purchases.view')
                || $user->can('purchases.create')
                || $user->can('installments.create')
                || $user->can('trips.view')
                || $user->can('trips.manage')
                || $user->can('trips.approve')
                || $user->can('trips.operate')
                || $user->can('reports.view')
            ),
            403,
            'This action is unauthorized.'
        );
        $record = InventoryLocation::findOrFail($location);
        BranchAccess::ensure($user, $record->branch_id);

        $canViewCost = $user && (
            $user->hasRole('Super Administrator')
            || $user->can('inventory.view_cost')
            || $user->can('products.view_cost')
        );

        $maxPerPage = $r->boolean('compact') ? 10000 : 250;
        $perPage = min(max(1, (int) $r->query('per_page', 50)), $maxPerPage);
        if ($r->boolean('compact')) {
            return $record->balances()
                ->select(['id', 'inventory_location_id', 'product_id', 'quantity', 'reserved', 'quarantined'])
                ->orderBy('product_id')
                ->paginate($perPage);
        }

        $paginated = $record->balances()
            ->with([
                'product' => fn ($q) => $q
                    ->with(['category', 'brand', 'variantRecord.parent.category', 'variantRecord.parent.brand'])
                    ->withCount('variants'),
            ])
            ->orderBy('product_id')
            ->paginate($perPage);

        $productModels = [];
        foreach ($paginated->getCollection() as $balance) {
            if ($balance->product) {
                $productModels[] = $balance->product;
                if ($balance->product->relationLoaded('variantRecord') && $balance->product->variantRecord?->parent) {
                    $productModels[] = $balance->product->variantRecord->parent;
                }
            }
        }

        if ($productModels !== []) {
            $productIds = array_values(array_unique(array_map(fn ($p) => (int) $p->id, $productModels)));
            $stats = DB::table('stock_balances')
                ->whereIn('product_id', $productIds)
                ->groupBy('product_id')
                ->select([
                    'product_id',
                    DB::raw('COALESCE(SUM(quantity), 0) as total_qty'),
                    DB::raw('COALESCE(SUM(CASE WHEN quantity > 0 THEN quantity ELSE 0 END), 0) as pos_qty'),
                    DB::raw('COALESCE(SUM(CASE WHEN quantity > 0 THEN quantity * average_cost ELSE 0 END), 0) as pos_val'),
                ])
                ->get()
                ->keyBy('product_id');

            foreach ($productModels as $product) {
                $row = $stats->get($product->id);
                $product->scopedStock = $row ? (float) $row->total_qty : 0.0;
                if ($row && (float) $row->pos_qty > 0) {
                    $product->scopedAverageCost = number_format((float) $row->pos_val / (float) $row->pos_qty, 2, '.', '');
                } else {
                    $product->scopedAverageCost = number_format((float) ($product->cost_price ?? 0), 2, '.', '');
                }
            }
        }

        if (!$canViewCost) {
            $paginated->getCollection()->each(function ($b) {
                $b->makeHidden(['average_cost']);
                $b->product?->makeHidden(['cost_price', 'average_cost']);
                if ($b->product?->relationLoaded('variantRecord') && $b->product->variantRecord?->parent) {
                    $b->product->variantRecord->parent->makeHidden(['cost_price', 'average_cost']);
                }
            });
        }

        return $paginated;
    }

    public function movements(Request $r, int $location)
    {
        $user = $r->user();
        abort_unless(
            $user && (
                $user->can('inventory.view')
                || $user->can('inventory.transfer')
                || $user->can('inventory.adjust')
                || $user->can('inventory.approve')
                || $user->can('warehouses.view')
                || $user->can('reports.view')
            ),
            403,
            'This action is unauthorized.'
        );
        $record = InventoryLocation::findOrFail($location);
        BranchAccess::ensure($user, $record->branch_id);

        $canViewCost = $user && (
            $user->hasRole('Super Administrator')
            || $user->can('inventory.view_cost')
            || $user->can('products.view_cost')
        );

        $perPage = (int) $r->query('per_page', 50);
        $unitCostSelect = $canViewCost ? 'stock_movements.unit_cost' : 'NULL as unit_cost';

        return DB::table('stock_movements')
            ->leftJoin('products', 'products.id', '=', 'stock_movements.product_id')
            ->leftJoin('users', 'users.id', '=', 'stock_movements.actor_id')
            ->where('stock_movements.inventory_location_id', $location)
            ->select(
                'stock_movements.id',
                'stock_movements.created_at',
                'stock_movements.reference',
                'stock_movements.operation_id',
                'stock_movements.product_id',
                'stock_movements.inventory_location_id',
                'stock_movements.sale_id',
                'stock_movements.quantity',
                'stock_movements.quantity as delta',
                DB::raw("CASE WHEN stock_movements.quantity >= 0 THEN 'in' ELSE 'out' END as direction"),
                'stock_movements.type',
                'stock_movements.reason',
                'stock_movements.actor_id',
                DB::raw($unitCostSelect),
                'products.name as product_name',
                'products.sku as product_sku',
                'users.name as actor_name'
            )
            ->orderByDesc('stock_movements.id')
            ->paginate($perPage);
    }

    public function post(StockRequest $r, StockApprovalService $service)
    {
        return response()->json($service->propose($r->user(), $r->validated()), 201);
    }

    public function postTransferBatch(Request $r, StockApprovalService $service)
    {
        $data = $r->validate([
            'location_id' => 'required|integer|exists:inventory_locations,id',
            'destination_id' => 'required|integer|different:location_id|exists:inventory_locations,id',
            'reason' => 'required|string|min:5|max:2000',
            'idempotency_key' => 'required|uuid',
            'items' => 'required|array|min:1|max:50',
            'items.*.product_id' => 'required|integer|distinct|exists:products,id',
            'items.*.quantity' => 'required|numeric|gt:0|max:9999999|decimal:0,3',
        ] + \App\Support\TrackingRules::for('items.*.tracking'));

        return response()->json($service->proposeTransferBatch($r->user(), $data), 201);
    }

    public function approve(Request $r, int $id, StockApprovalService $service)
    {
        $data = $r->validate(['idempotency_key' => 'required|uuid']);

        return response()->json($service->approve($r->user(), $id, $data['idempotency_key']));
    }

    public function reject(Request $r, int $id, StockApprovalService $service)
    {
        $data = $r->validate(['reason' => 'nullable|string|max:500']);

        return response()->json($service->reject($r->user(), $id, $data['reason'] ?? null));
    }

    public function transfers(Request $r)
    {
        $user = $r->user();
        abort_unless(
            $user && ($user->can('inventory.view') || $user->can('inventory.approve') || $user->can('inventory.transfer')),
            403,
            'This action is unauthorized.'
        );

        $query = DB::table('stock_adjustment_requests as r')
            ->leftJoin('branches as b', 'b.id', '=', 'r.branch_id')
            ->leftJoin('users as u1', 'u1.id', '=', 'r.created_by')
            ->leftJoin('users as u2', 'u2.id', '=', 'r.approved_by')
            ->whereRaw("JSON_EXTRACT(r.payload, '$.destination_id') IS NOT NULL AND JSON_UNQUOTE(JSON_EXTRACT(r.payload, '$.destination_id')) != 'null'")
            ->select('r.*', 'b.name as branch_name', 'u1.name as requester_name', 'u2.name as approver_name');

        if (! $r->user()->hasRole('Super Administrator')) {
            $query->whereIn('r.branch_id', $r->user()->branches()->select('branches.id'));
        }
        if ($r->filled('branch_id')) {
            $bId = $r->integer('branch_id');
            BranchAccess::ensure($r->user(), $bId);
            $query->where('r.branch_id', $bId);
        }
        if ($r->filled('status') && in_array($r->query('status'), ['pending', 'approved', 'rejected'], true)) {
            $query->where('r.status', (string) $r->query('status'));
        }
        if ($r->filled('date_from')) {
            $query->whereDate('r.created_at', '>=', (string) $r->query('date_from'));
        }
        if ($r->filled('date_to')) {
            $query->whereDate('r.created_at', '<=', (string) $r->query('date_to'));
        }

        $rows = $query->orderByDesc('r.id')->limit(500)->get();

        $locationIds = [];
        $productIds = [];
        foreach ($rows as $row) {
            $payload = json_decode($row->payload, true) ?: [];
            if (! empty($payload['location_id'])) $locationIds[] = (int) $payload['location_id'];
            if (! empty($payload['destination_id'])) $locationIds[] = (int) $payload['destination_id'];
            if (! empty($payload['product_id'])) $productIds[] = (int) $payload['product_id'];
        }

        $locations = InventoryLocation::with(['warehouse', 'branch:id,name'])
            ->whereIn('id', array_unique($locationIds))
            ->get()
            ->keyBy('id');
        $products = \App\Models\Product::whereIn('id', array_unique($productIds))->get()->keyBy('id');

        $enriched = $rows->map(function ($row) use ($locations, $products) {
            $payload = json_decode($row->payload, true) ?: [];
            $srcId = (int) ($payload['location_id'] ?? 0);
            $dstId = (int) ($payload['destination_id'] ?? 0);
            $prodId = (int) ($payload['product_id'] ?? 0);

            $srcLoc = $locations->get($srcId);
            $dstLoc = $locations->get($dstId);
            $prod = $products->get($prodId);
            $qty = (float) ($payload['quantity'] ?? 0);
            $unitCost = (float) ($prod?->cost_price ?? 0);

            $row->location_id = $srcId ?: null;
            $row->destination_id = $dstId ?: null;
            $row->product_id = $prodId ?: null;
            $row->quantity = $qty;
            $row->reason = $payload['reason'] ?? '';
            $row->rejection_reason = $payload['rejection_reason'] ?? null;
            $row->tracking = $payload['tracking'] ?? null;
            $row->transfer_batch_key = $payload['transfer_batch_key'] ?? $row->reference;
            $row->warehouse_name = $srcLoc?->name ?? 'Showroom';
            $row->destination_name = $dstLoc?->name ?? 'Warehouse';
            $row->source_branch_name = $srcLoc?->branch?->name ?? $row->branch_name;
            $row->destination_branch_name = $dstLoc?->branch?->name ?? $row->branch_name;
            $row->source_role = $payload['source_role'] ?? ($srcLoc?->facilityRole() ?? 'showroom');
            $row->destination_role = $payload['destination_role'] ?? ($dstLoc?->facilityRole() ?? 'warehouse');
            $row->product_name = $prod?->name ?? 'Product';
            $row->product_sku = $prod?->sku ?? '';
            $row->unit_cost = $unitCost;
            $row->line_value = round($qty * $unitCost, 2);

            return $row;
        });

        if ($r->filled('source_role')) {
            $sr = (string) $r->query('source_role');
            $enriched = $enriched->filter(fn ($item) => $item->source_role === $sr);
        }
        if ($r->filled('destination_role')) {
            $dr = (string) $r->query('destination_role');
            $enriched = $enriched->filter(fn ($item) => $item->destination_role === $dr);
        }

        $enriched = $enriched->values();

        return response()->json([
            'data' => $enriched,
            'summary' => [
                'total_count' => $enriched->count(),
                'pending_count' => $enriched->where('status', 'pending')->count(),
                'approved_count' => $enriched->where('status', 'approved')->count(),
                'rejected_count' => $enriched->where('status', 'rejected')->count(),
                'pending_units' => round((float) $enriched->where('status', 'pending')->sum('quantity'), 3),
                'pending_value' => round((float) $enriched->where('status', 'pending')->sum('line_value'), 2),
            ],
        ]);
    }

    public function approveTransferBatch(Request $r, StockApprovalService $service)
    {
        $data = $r->validate([
            'ids' => 'required|array|min:1|max:50',
            'ids.*' => 'integer|exists:stock_adjustment_requests,id',
            'idempotency_key' => 'required|uuid',
        ]);

        return response()->json($service->approveBatch($r->user(), $data['ids'], $data['idempotency_key']));
    }

    public function rejectTransferBatch(Request $r, StockApprovalService $service)
    {
        $data = $r->validate([
            'ids' => 'required|array|min:1|max:50',
            'ids.*' => 'integer|exists:stock_adjustment_requests,id',
            'reason' => 'nullable|string|max:500',
        ]);

        return response()->json($service->rejectBatch($r->user(), $data['ids'], $data['reason'] ?? null));
    }

    public function requests(Request $r)
    {
        $user = $r->user();
        abort_unless(
            $user && ($user->can('inventory.view') || $user->can('inventory.transfer') || $user->can('inventory.approve') || $user->can('inventory.adjust')),
            403,
            'This action is unauthorized.'
        );
        $query = DB::table('stock_adjustment_requests as r')
            ->leftJoin('branches as b', 'b.id', '=', 'r.branch_id')
            ->leftJoin('users as u1', 'u1.id', '=', 'r.created_by')
            ->leftJoin('users as u2', 'u2.id', '=', 'r.approved_by')
            ->select(
                'r.*',
                'b.name as branch_name',
                'u1.name as requester_name',
                'u2.name as approver_name'
            );

        if (! $r->user()->hasRole('Super Administrator')) {
            $query->whereIn('r.branch_id', $r->user()->branches()->select('branches.id'));
        }
        if ($r->filled('branch_id')) {
            $bId = $r->integer('branch_id');
            BranchAccess::ensure($r->user(), $bId);
            $query->where('r.branch_id', $bId);
        }

        $perPage = (int) $r->query('per_page', 50);
        $paginated = $query->orderByDesc('r.id')->paginate($perPage);

        // Preload locations and products referenced in payloads
        $locationIds = [];
        $productIds = [];
        foreach ($paginated->items() as $item) {
            $payload = json_decode($item->payload, true) ?: [];
            if (! empty($payload['location_id'])) $locationIds[] = $payload['location_id'];
            if (! empty($payload['destination_id'])) $locationIds[] = $payload['destination_id'];
            if (! empty($payload['product_id'])) $productIds[] = $payload['product_id'];
        }

        $locations = InventoryLocation::whereIn('id', array_unique($locationIds))->pluck('name', 'id');
        $products = \App\Models\Product::whereIn('id', array_unique($productIds))->pluck('name', 'id');

        $transformed = $paginated->getCollection()->transform(function ($item) use ($locations, $products) {
            $payload = json_decode($item->payload, true) ?: [];
            $item->location_id = $payload['location_id'] ?? null;
            $item->destination_id = $payload['destination_id'] ?? null;
            $item->product_id = $payload['product_id'] ?? null;
            $item->quantity = $payload['quantity'] ?? 0;
            $item->direction = $payload['direction'] ?? 'out';
            $item->reason = $payload['reason'] ?? '';
            $item->warehouse_name = $locations[$payload['location_id'] ?? 0] ?? 'Warehouse';
            $item->destination_name = $locations[$payload['destination_id'] ?? 0] ?? null;
            $item->product_name = $products[$payload['product_id'] ?? 0] ?? 'Product';
            return $item;
        });

        $paginated->setCollection($transformed);

        return $paginated;
    }

    public function request(Request $r, int $id)
    {
        $user = $r->user();
        abort_unless(
            $user && ($user->can('inventory.view') || $user->can('inventory.approve') || $user->can('inventory.transfer') || $user->can('inventory.adjust')),
            403,
            'This action is unauthorized.'
        );
        $record = DB::table('stock_adjustment_requests as r')
            ->leftJoin('branches as b', 'b.id', '=', 'r.branch_id')
            ->leftJoin('users as u1', 'u1.id', '=', 'r.created_by')
            ->leftJoin('users as u2', 'u2.id', '=', 'r.approved_by')
            ->where('r.id', $id)
            ->select('r.*', 'b.name as branch_name', 'u1.name as requester_name', 'u2.name as approver_name')
            ->first();
        abort_unless($record, 404, 'Adjustment request not found.');
        BranchAccess::ensure($r->user(), $record->branch_id);

        $payload = json_decode($record->payload, true) ?: [];
        $record->location_id = $payload['location_id'] ?? null;
        $record->destination_id = $payload['destination_id'] ?? null;
        $record->product_id = $payload['product_id'] ?? null;
        $record->quantity = $payload['quantity'] ?? 0;
        $record->direction = $payload['direction'] ?? 'out';
        $record->reason = $payload['reason'] ?? '';
        $record->tracking = $payload['tracking'] ?? null;
        $record->warehouse_name = $record->location_id ? InventoryLocation::find($record->location_id)?->name : 'Warehouse';
        $record->destination_name = $record->destination_id ? InventoryLocation::find($record->destination_id)?->name : null;
        $product = $record->product_id ? \App\Models\Product::find($record->product_id) : null;
        $record->product_name = $product?->name ?? 'Product';
        $record->product_sku = $product?->sku;

        return response()->json($record);
    }

    public function updateRequest(Request $r, int $id)
    {
        Gate::authorize('inventory.adjust');

        $data = $r->validate([
            'location_id' => 'sometimes|required|integer|exists:inventory_locations,id',
            'product_id' => 'sometimes|required|integer|exists:products,id',
            'quantity' => 'sometimes|required|numeric|gt:0|max:9999999|decimal:0,3',
            'reason' => 'sometimes|required|string|min:5|max:2000',
            'direction' => 'sometimes|required|in:in,out',
        ] + \App\Support\TrackingRules::for('tracking'));

        DB::transaction(function () use ($r, $id, $data) {
            $request = DB::table('stock_adjustment_requests')->where('id', $id)->lockForUpdate()->first();
            abort_unless($request, 404, 'Adjustment request not found.');
            BranchAccess::ensure($r->user(), $request->branch_id);
            abort_unless($request->status === 'pending', 409, 'Only pending requests can be modified.');

            $oldPayload = json_decode($request->payload, true) ?: [];
            $payload = $oldPayload;
            $branchId = $request->branch_id;

            if (isset($data['location_id'])) {
                $location = InventoryLocation::findOrFail((int) $data['location_id']);
                BranchAccess::ensure($r->user(), $location->branch_id);
                abort_unless($location->type === 'warehouse', 422, 'Adjustments require a warehouse.');
                $payload['location_id'] = $location->id;
                $branchId = $location->branch_id;
            }
            if (isset($data['product_id'])) {
                $payload['product_id'] = (int) $data['product_id'];
            }
            if (isset($data['quantity'])) {
                $payload['quantity'] = (float) $data['quantity'];
            }
            if (isset($data['reason'])) {
                $payload['reason'] = (string) $data['reason'];
            }
            if (isset($data['direction'])) {
                $payload['direction'] = (string) $data['direction'];
            }
            if (array_key_exists('tracking', $data)) {
                if (! empty($data['tracking']['serials']) || ! empty($data['tracking']['batches'])) {
                    $payload['tracking'] = $data['tracking'];
                } else {
                    unset($payload['tracking']);
                }
            }

            app(StockApprovalService::class)->reReserveForUpdate($oldPayload, $payload);

            DB::table('stock_adjustment_requests')->where('id', $id)->update([
                'branch_id' => $branchId,
                'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
                'updated_at' => now(),
            ]);
        });

        return response()->json(['status' => 'updated', 'id' => $id]);
    }
}
