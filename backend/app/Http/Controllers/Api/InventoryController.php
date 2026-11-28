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
        Gate::authorize('inventory.view');
        $user = $r->user();
        $canViewCost = $user && (
            $user->hasAnyRole(['Super Administrator', 'Company Administrator', 'Branch Manager', 'Warehouse Manager', 'Purchasing Manager', 'Finance Manager', 'Accountant', 'Inventory Manager'])
            || $user->hasPermissionTo('inventory.view_cost')
            || $user->hasPermissionTo('products.view_cost')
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
        if (isset($data['product_id'])) $query->where('p.id', $data['product_id']);

        return $query->orderBy('batch.id')->orderBy('l.id')->paginate($data['per_page'] ?? 50);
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
        $batch->update(array_filter($data, fn($v) => !is_null($v)));

        return response()->json([
            'message' => 'Batch prices updated successfully.',
            'batch' => $batch->fresh(),
        ]);
    }

    public function locations(Request $r)
    {
        Gate::authorize('inventory.view');
        $user = $r->user();
        $canViewCost = $user && (
            $user->hasAnyRole(['Super Administrator', 'Company Administrator', 'Branch Manager', 'Warehouse Manager', 'Purchasing Manager', 'Finance Manager', 'Accountant', 'Inventory Manager'])
            || $user->hasPermissionTo('inventory.view_cost')
            || $user->hasPermissionTo('products.view_cost')
        );

        $perPage = (int) $r->query('per_page', 50);
        $valuationExpr = $canViewCost ? 'COALESCE(SUM(quantity * average_cost), 0)' : '0';

        return BranchAccess::query(InventoryLocation::query(), $r->user())
            ->select('inventory_locations.*')
            ->selectSub(DB::table('stock_balances')->selectRaw($valuationExpr)->whereColumn('inventory_location_id', 'inventory_locations.id'), 'valuation_lkr')
            ->with(['branch:id,name,code', 'warehouse:id,name,code,address', 'vehicle:id,registration_number,make,model'])
            ->withCount('balances')
            ->withSum('balances as total_units', 'quantity')
            ->orderBy('id')
            ->paginate($perPage);
    }

    public function balances(Request $r, int $location)
    {
        Gate::authorize('inventory.view');
        $record = InventoryLocation::findOrFail($location);
        BranchAccess::ensure($r->user(), $record->branch_id);

        $user = $r->user();
        $canViewCost = $user && (
            $user->hasAnyRole(['Super Administrator', 'Company Administrator', 'Branch Manager', 'Warehouse Manager', 'Purchasing Manager', 'Finance Manager', 'Accountant', 'Inventory Manager'])
            || $user->hasPermissionTo('inventory.view_cost')
            || $user->hasPermissionTo('products.view_cost')
        );

        $perPage = (int) $r->query('per_page', 50);
        $paginated = $record->balances()->with('product')->orderBy('product_id')->paginate($perPage);

        if (!$canViewCost) {
            $paginated->getCollection()->each(function ($b) {
                $b->makeHidden(['average_cost']);
                $b->product?->makeHidden(['cost_price', 'average_cost']);
            });
        }

        return $paginated;
    }

    public function movements(Request $r, int $location)
    {
        Gate::authorize('inventory.view');
        $record = InventoryLocation::findOrFail($location);
        BranchAccess::ensure($r->user(), $record->branch_id);

        $user = $r->user();
        $canViewCost = $user && (
            $user->hasAnyRole(['Super Administrator', 'Company Administrator', 'Branch Manager', 'Warehouse Manager', 'Purchasing Manager', 'Finance Manager', 'Accountant', 'Inventory Manager'])
            || $user->hasPermissionTo('inventory.view_cost')
            || $user->hasPermissionTo('products.view_cost')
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

    public function requests(Request $r)
    {
        Gate::authorize('inventory.view');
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
        Gate::authorize('inventory.view');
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
        $record->warehouse_name = $record->location_id ? InventoryLocation::find($record->location_id)?->name : 'Warehouse';
        $record->destination_name = $record->destination_id ? InventoryLocation::find($record->destination_id)?->name : null;
        $record->product_name = $record->product_id ? \App\Models\Product::find($record->product_id)?->name : 'Product';

        return response()->json($record);
    }

    public function updateRequest(Request $r, int $id)
    {
        Gate::authorize('inventory.adjust');
        $request = DB::table('stock_adjustment_requests')->where('id', $id)->first();
        abort_unless($request, 404, 'Adjustment request not found.');
        BranchAccess::ensure($r->user(), $request->branch_id);
        abort_unless($request->status === 'pending', 409, 'Only pending requests can be modified.');

        $data = $r->validate([
            'quantity' => 'sometimes|required|numeric|gt:0|max:9999999|decimal:0,3',
            'reason' => 'sometimes|required|string|min:5|max:2000',
            'direction' => 'sometimes|required|in:in,out',
        ]);

        $payload = json_decode($request->payload, true) ?: [];
        if (isset($data['quantity'])) $payload['quantity'] = (float) $data['quantity'];
        if (isset($data['reason'])) $payload['reason'] = (string) $data['reason'];
        if (isset($data['direction'])) $payload['direction'] = (string) $data['direction'];

        DB::table('stock_adjustment_requests')->where('id', $id)->update([
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            'updated_at' => now(),
        ]);

        return response()->json(['status' => 'updated', 'id' => $id]);
    }
}
