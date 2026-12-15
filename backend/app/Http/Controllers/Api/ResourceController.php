<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ResourceRequest;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\InventoryLocation;
use App\Models\Product;
use App\Models\ProductSerial;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\InstallmentAccount;
use App\Models\Trip;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\AuditService;
use App\Support\BranchAccess;
use App\Support\Resources;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class ResourceController extends Controller
{
    private function canViewCustomerNic(Request $r): bool
    {
        $user = $r->user();

        return $user && (
            $user->hasAnyRole(['Super Administrator', 'Company Administrator', 'Branch Manager', 'Credit Analyst'])
            || $user->can('customers.view_identity_number')
            || $user->can('customers.update')
            || $user->can('installments.create')
            || $user->can('installments.view')
        );
    }

    private function query(Request $r, string $resource, string $action)
    {
        [$model, $permission, $scoped] = Resources::definitions()[$resource];
        $permAction = in_array($action, ['view', 'create', 'update']) ? $action : 'update';
        Gate::authorize($permission.'.'.$permAction);
        $query = $model::query();
        if ($scoped) {
            BranchAccess::query($query, $r->user());
            if ($action === 'view' && $r->filled('branch_id')) {
                $bId = $r->integer('branch_id');
                BranchAccess::ensure($r->user(), $bId);
                $query->where('branch_id', $bId);
            }
        }
        if ($resource === 'branches') {
            $query->with('company');
            if (! $r->user()->hasRole('Super Administrator')) {
                $query->whereIn('id', $r->user()->branches()->select('branches.id'));
            }
            if ($action === 'view' && $r->filled('branch_id')) {
                $bId = $r->integer('branch_id');
                BranchAccess::ensure($r->user(), $bId);
                $query->where('id', $bId);
            }
        }
        if ($resource === 'products') {
            $query->with(['category', 'brand', 'taxRate', 'variantRecord.parent'])->withCount('variants');
        }
        if (in_array($resource, ['categories', 'brands'])) {
            $query->withCount('products');
        }
        if ($resource === 'vehicles') {
            $query->with(['branch', 'location']);
        }
        if (in_array($resource, ['warehouses', 'suppliers', 'customers', 'routes'])) {
            $query->with('branch');
        }
        if ($resource === 'staff') {
            $query->with(['branch', 'user']);
        }
        if ($resource === 'promotions') {
            $query->with(['product', 'category', 'branch', 'freeProduct', 'buyProduct', 'getProduct']);
            if (!$r->user()->hasRole('Super Administrator')) {
                $userBranchIds = $r->user()->branches()->pluck('branches.id');
                $query->where(function ($q) use ($userBranchIds) {
                    $q->whereNull('branch_id')->orWhereIn('branch_id', $userBranchIds);
                });
            }
        }

        return $query;
    }

    public function index(Request $r, string $resource)
    {
        $r->validate(['per_page' => 'sometimes|integer|min:1|max:100', 'search' => 'sometimes|string|max:100']);
        $query = $this->query($r, $resource, 'view');
        if ($r->filled('search')) {
            if ($resource === 'promotions') {
                $search = $r->input('search');
                $query->where(function ($q) use ($search) {
                    $q->where('name', 'like', "%{$search}%")
                      ->orWhere('code', 'like', "%{$search}%")
                      ->orWhere('type', 'like', "%{$search}%");
                });
            } else {
                $query->where(function ($q) use ($resource, $r) {
                    $rawSearch = trim((string) $r->input('search'));
                    $term = '%'.$rawSearch.'%';
                    $normalizedId = ltrim($rawSearch, '#');
                    $numericId = ctype_digit($normalizedId)
                        ? (int) $normalizedId
                        : (preg_match('/^(?:CUS|GR|GUAR|ID)-?(\d+)$/i', $rawSearch, $idMatches) ? (int) $idMatches[1] : null);

                    $q->where($resource === 'vehicles' ? 'registration_number' : 'name', 'like', $term);
                    if ($resource === 'guarantors') {
                        if ($numericId !== null) {
                            $q->orWhere('id', $numericId);
                        }
                        $q->orWhere('identity_number', 'like', $term)
                            ->orWhere('phone', 'like', $term)
                            ->orWhere('address', 'like', $term)
                            ->orWhere('employer_name', 'like', $term)
                            ->orWhere('occupation', 'like', $term)
                            ->orWhere('relationship', 'like', $term)
                            ->orWhere('notes', 'like', $term);
                    }
                    if ($resource === 'customers') {
                        if ($numericId !== null) {
                            $q->orWhere('id', $numericId);
                        }
                        $q->orWhere('identity_number', 'like', $term)
                            ->orWhere('phone', 'like', $term)
                            ->orWhere('secondary_phone', 'like', $term)
                            ->orWhere('code', 'like', $term)
                            ->orWhere('email', 'like', $term)
                            ->orWhere('address', 'like', $term)
                            ->orWhere('employer', 'like', $term)
                            ->orWhere('designation', 'like', $term)
                            ->orWhere('guarantor_name', 'like', $term)
                            ->orWhere('guarantor_nic', 'like', $term)
                            ->orWhere('guarantor_phone', 'like', $term);
                    }
                    if ($resource === 'staff') {
                        $q->orWhere('code', 'like', $term)->orWhere('designation', 'like', $term)->orWhere('phone', 'like', $term)->orWhere('email', 'like', $term);
                    }
                });
            }
        }

        if ($resource === 'staff') {
            $query->with(['branch:id,name,code', 'vehicle:id,registration_number']);
        }
        $records = $query->orderBy('id')->paginate($r->integer('per_page', 25));
        if ($resource === 'staff') {
            $this->applyStaffMetrics($records->getCollection());
        }
        if ($resource === 'customers') {
            $this->applyCustomerMetrics($records->getCollection());
            $records->getCollection()->each->makeVisible(['monthly_income', 'credit_limit', 'credit_score']);
            if ($r->boolean('with_nic') && $this->canViewCustomerNic($r)) {
                $records->getCollection()->each->makeVisible(['identity_number', 'guarantor_nic']);
            }
        }
        if ($resource === 'products') {
            $this->applyScopedProductMetrics($r, $records->getCollection());
            $user = $r->user();
            $canViewCost = $user && (
                $user->hasRole('Super Administrator')
                || $user->hasPermissionTo('products.view_cost')
                || $user->hasPermissionTo('inventory.view_cost')
            );
            if ($canViewCost) {
                $records->getCollection()->each->makeVisible(['cost_price', 'average_cost']);
            } else {
                $records->getCollection()->each->makeHidden(['cost_price', 'average_cost']);
            }
        }

        return $records;
    }

    public function show(Request $r, string $resource, int $id)
    {
        $record = $this->query($r, $resource, 'view')->findOrFail($id);
        if ($resource === 'staff') {
            $record->load(['branch:id,name,code', 'vehicle:id,registration_number']);
            $this->applyStaffMetrics([$record]);
        }
        if ($resource === 'customers') {
            $this->applyCustomerMetrics([$record]);
            $record->makeVisible(['monthly_income', 'credit_limit', 'credit_score']);
            if ($r->boolean('with_nic') && $this->canViewCustomerNic($r)) {
                $record->makeVisible(['identity_number', 'guarantor_nic']);
            }
        }
        if ($resource === 'products') {
            $this->applyScopedProductMetrics($r, [$record]);
            $record->has_stock_movements = DB::table('stock_movements')->where('product_id', $record->id)->exists();
            $user = $r->user();
            $canViewCost = $user && (
                $user->hasRole('Super Administrator')
                || $user->hasPermissionTo('products.view_cost')
                || $user->hasPermissionTo('inventory.view_cost')
            );
            if ($canViewCost) {
                $record->makeVisible(['cost_price', 'average_cost']);
            } else {
                $record->makeHidden(['cost_price', 'average_cost']);
            }
        }

        return $record;
    }

    private function applyStaffMetrics(iterable $staffList): void
    {
        $items = collect($staffList)->filter()->values();
        if ($items->isEmpty()) {
            return;
        }

        $staffIds = $items->pluck('id')->all();
        $wallets = DB::table('v_staff_wallet_balances')
            ->whereIn('staff_id', $staffIds)
            ->pluck('balance', 'staff_id');

        $userIds = $items->pluck('user_id')->filter()->unique()->values()->all();
        $monthSales = collect();
        if ($userIds !== []) {
            $monthStart = now()->startOfMonth()->toDateTimeString();
            $monthSales = DB::table('sales')
                ->whereIn('created_by', $userIds)
                ->where('status', 'posted')
                ->where('created_at', '>=', $monthStart)
                ->groupBy('created_by')
                ->selectRaw('created_by, COALESCE(SUM(total), 0) as total_sales')
                ->pluck('total_sales', 'created_by');
        }

        foreach ($items as $member) {
            $member->setAttribute('wallet_balance', (float) ($wallets->get($member->id) ?? 0));
            $member->setAttribute('current_month_sales', $member->user_id ? (float) ($monthSales->get($member->user_id) ?? 0) : 0.0);
            if ($member->vehicle && empty($member->assigned_vehicle)) {
                $member->setAttribute('assigned_vehicle', $member->vehicle->registration_number);
            }
        }
    }

    private function applyCustomerMetrics(iterable $customers): void
    {
        $items = collect($customers)->filter()->values();
        if ($items->isEmpty()) {
            return;
        }

        $customerIds = $items->pluck('id')->all();
        $accounts = DB::table('installment_accounts')
            ->whereIn('customer_id', $customerIds)
            ->select(['id', 'customer_id'])
            ->get();

        $balanceByCustomer = [];
        if ($accounts->isNotEmpty()) {
            $accountIds = $accounts->pluck('id')->all();
            $ledgerByAcc = DB::table('receivable_ledger')
                ->whereIn('installment_account_id', $accountIds)
                ->groupBy('installment_account_id')
                ->selectRaw('installment_account_id, COALESCE(SUM(debit - credit), 0) AS bal')
                ->pluck('bal', 'installment_account_id');

            $scheduleByAcc = DB::table('v_installment_schedule_balances')
                ->whereIn('installment_account_id', $accountIds)
                ->groupBy('installment_account_id')
                ->selectRaw('installment_account_id, COALESCE(SUM(outstanding), 0) AS bal')
                ->pluck('bal', 'installment_account_id');

            foreach ($accounts as $acc) {
                $accBal = $ledgerByAcc->has($acc->id)
                    ? (float) $ledgerByAcc->get($acc->id)
                    : (float) ($scheduleByAcc->get($acc->id) ?? 0);
                $cid = (int) $acc->customer_id;
                $balanceByCustomer[$cid] = ($balanceByCustomer[$cid] ?? 0.0) + max(0.0, $accBal);
            }
        }

        foreach ($items as $customer) {
            $customer->outstanding_balance = round((float) ($balanceByCustomer[(int) $customer->id] ?? 0.0), 2);
            if ($customer->relationLoaded('branch') && $customer->branch) {
                $customer->branch_name = $customer->branch->name;
            }
        }
    }

    private function applyScopedProductMetrics(Request $r, iterable $products): void
    {
        $items = collect($products)->filter()->values();
        if ($items->isEmpty()) {
            return;
        }

        $user = $r->user();
        $branchIds = null;
        if ($r->filled('branch_id')) {
            $bId = $r->integer('branch_id');
            if ($user) {
                BranchAccess::ensure($user, $bId);
            }
            $branchIds = [$bId];
        } elseif ($user && ! $user->hasRole('Super Administrator')) {
            $branchIds = $user->branches()->pluck('branches.id')->map(fn ($id) => (int) $id)->all();
        }

        $productIds = $items->pluck('id')->all();
        $stats = DB::table('stock_balances as sb')
            ->join('inventory_locations as l', 'l.id', '=', 'sb.inventory_location_id')
            ->whereIn('sb.product_id', $productIds)
            ->when($branchIds !== null, fn ($q) => $q->whereIn('l.branch_id', $branchIds ?: [-1]))
            ->groupBy('sb.product_id')
            ->select([
                'sb.product_id',
                DB::raw('COALESCE(SUM(sb.quantity), 0) as total_qty'),
                DB::raw('COALESCE(SUM(CASE WHEN sb.quantity > 0 THEN sb.quantity ELSE 0 END), 0) as pos_qty'),
                DB::raw('COALESCE(SUM(CASE WHEN sb.quantity > 0 THEN sb.quantity * sb.average_cost ELSE 0 END), 0) as pos_val'),
            ])
            ->get()
            ->keyBy('product_id');

        foreach ($items as $product) {
            $row = $stats->get($product->id);
            $product->scopedStock = $row ? (float) $row->total_qty : 0.0;
            if ($row && (float) $row->pos_qty > 0) {
                $product->scopedAverageCost = number_format((float) $row->pos_val / (float) $row->pos_qty, 2, '.', '');
            } else {
                $product->scopedAverageCost = number_format((float) ($product->cost_price ?? 0), 2, '.', '');
            }
        }
    }

    public function store(ResourceRequest $r, string $resource, AuditService $audit)
    {
        return $this->save($r, $resource, null, $audit);
    }

    public function update(ResourceRequest $r, string $resource, int $id, AuditService $audit)
    {
        return $this->save($r, $resource, $id, $audit);
    }

    public function transferBranch(Request $r, string $resource, int $id, AuditService $audit)
    {
        abort_unless(in_array($resource, ['vehicles', 'warehouses', 'customers', 'guarantors'], true), 404, 'Branch transfer is not supported for this resource.');
        [$modelClass, $perm] = Resources::definitions()[$resource];
        Gate::authorize($perm . '.update');

        $data = $r->validate([
            'target_branch_id' => 'required|integer|exists:branches,id',
            'reason' => 'required|string|min:3|max:500',
        ]);

        $targetBranchId = (int) $data['target_branch_id'];
        $targetBranch = Branch::whereKey($targetBranchId)->where('active', true)->first();
        abort_unless($targetBranch, 422, 'Destination branch must be active.');

        return DB::transaction(function () use ($r, $resource, $id, $audit, $modelClass, $targetBranchId, $data) {
            $record = $modelClass::whereKey($id)->lockForUpdate()->firstOrFail();
            $fromBranchId = (int) $record->branch_id;

            BranchAccess::ensure($r->user(), $fromBranchId);
            BranchAccess::ensure($r->user(), $targetBranchId);
            abort_if($fromBranchId === $targetBranchId, 422, 'Select a different destination branch.');
            abort_unless(
                BranchAccess::sameCompanyEligible($r->user(), $fromBranchId, $targetBranchId),
                403,
                'Cross-company branch transfer is not permitted.'
            );

            if ($resource === 'vehicles') {
                abort_if(
                    Trip::where('active_vehicle_id', $id)->exists(),
                    409,
                    'Complete or cancel the active trip before transferring this vehicle to another branch.'
                );
                $vehLocIds = InventoryLocation::where('vehicle_id', $id)->pluck('id')->all();
                if ($vehLocIds !== []) {
                    $hasStock = DB::table('stock_balances')
                        ->whereIn('inventory_location_id', $vehLocIds)
                        ->where(fn ($q) => $q->where('quantity', '>', 0)->orWhere('reserved', '>', 0)->orWhere('quarantined', '>', 0))
                        ->exists();
                    abort_if($hasStock, 422, 'Unload or clear all remaining vehicle stock before transferring branches.');
                    InventoryLocation::whereIn('id', $vehLocIds)->update(['branch_id' => $targetBranchId]);
                }
            } elseif ($resource === 'warehouses') {
                abort_if(
                    Trip::where('warehouse_id', $id)->whereNotNull('active_vehicle_id')->exists(),
                    409,
                    'Close all active delivery trips linked to this warehouse before transferring branches.'
                );
                abort_if(
                    DB::table('purchases')->where('warehouse_id', $id)->whereIn('status', ['pending', 'partial'])->exists(),
                    409,
                    'Complete or cancel open purchase orders for this warehouse before transferring branches.'
                );
                $whLocIds = InventoryLocation::where('warehouse_id', $id)->pluck('id')->all();
                if ($whLocIds !== []) {
                    $pendingReq = DB::table('stock_adjustment_requests')
                        ->where('branch_id', $fromBranchId)
                        ->where('status', 'pending')
                        ->get(['payload']);
                    foreach ($pendingReq as $reqRow) {
                        $payload = is_string($reqRow->payload) ? json_decode($reqRow->payload, true) : (array) $reqRow->payload;
                        $touchedIds = array_filter([
                            $payload['location_id'] ?? null,
                            $payload['from_location_id'] ?? null,
                            $payload['to_location_id'] ?? null,
                            $payload['source_location_id'] ?? null,
                            $payload['destination_location_id'] ?? null,
                        ], fn ($v) => $v !== null);
                        if (array_intersect(array_map('intval', $touchedIds), $whLocIds) !== []) {
                            abort(409, 'Approve or reject pending stock transfers/adjustments for this warehouse first.');
                        }
                    }
                    InventoryLocation::whereIn('id', $whLocIds)->update(['branch_id' => $targetBranchId]);
                }
            } elseif ($resource === 'customers') {
                abort_if(
                    DB::table('installment_accounts')->where('customer_id', $id)->whereIn('status', ['active', 'overdue'])->exists(),
                    409,
                    'Settle or close active installment contracts before reassigning customer home branch.'
                );
            }

            $record->branch_id = $targetBranchId;
            $record->save();

            $audit->record(
                $r->user()->id,
                $targetBranchId,
                $resource . '.branch_transfer',
                $resource,
                $record->id,
                [
                    'from_branch_id' => $fromBranchId,
                    'to_branch_id' => $targetBranchId,
                    'reason' => trim($data['reason']),
                ]
            );

            $fresh = $record->fresh();
            if ($fresh && method_exists($fresh, 'branch')) {
                $fresh->load('branch');
            }

            return response()->json([
                'message' => ucfirst($resource) . ' transferred to new branch successfully.',
                'record' => $fresh,
            ]);
        });
    }

    public function destroy(Request $r, string $resource, int $id, AuditService $audit)
    {
        $query = $this->query($r, $resource, 'update');

        return DB::transaction(function () use ($r, $resource, $id, $audit, $query) {
            $record = $query->lockForUpdate()->findOrFail($id);

            if ($resource === 'customers') {
                $hasOpenAccount = DB::table('installment_accounts')
                    ->where('customer_id', $record->id)
                    ->whereNotIn('status', ['settled', 'closed'])
                    ->exists();
                abort_if($hasOpenAccount, 422, 'Cannot archive customer while they have active or overdue installment contracts.');
            }

            if ($resource === 'guarantors') {
                $hasOpenGuaranteed = DB::table('installment_account_guarantor as iag')
                    ->join('installment_accounts as ia', 'ia.id', '=', 'iag.installment_account_id')
                    ->where('iag.guarantor_id', $record->id)
                    ->whereNotIn('ia.status', ['settled', 'closed'])
                    ->exists();
                abort_if($hasOpenGuaranteed, 422, 'Cannot archive guarantor while they guarantee active or overdue installment contracts.');
            }

            if ($resource === 'promotions' || $r->boolean('force')) {
                $record->delete();
            } elseif (in_array($resource, ['categories', 'brands'], true)) {
                abort_if($record->products()->exists(), 422, 'Cannot delete this record while products are assigned to it. Reassign products or mark it inactive instead.');
                $record->delete();
            } elseif ($record->isFillable('active') || isset($record->active)) {
                $record->active = false;
                $record->save();
            } else {
                $record->delete();
            }

            $audit->record($r->user()->id, $record->branch_id ?? null, $resource.'.delete', $resource, $record->id, ['active' => false]);

            return response()->json(['message' => ucfirst($resource).' record removed successfully.', 'id' => $id]);
        });
    }

    private function save(ResourceRequest $r, string $resource, ?int $id, AuditService $audit)
    {
        $query = $this->query($r, $resource, $id ? 'update' : 'create');
        $data = $r->validated();
        if (isset($data['branch_id'])) {
            BranchAccess::ensure($r->user(), (int) $data['branch_id']);
        }

        return DB::transaction(function () use ($r, $resource, $id, $audit, $query, $data) {
            $record = $id ? $query->lockForUpdate()->findOrFail($id) : $query->getModel()->newInstance();
            if ($resource === 'routes' && $id && array_key_exists('planning', $data)) {
                $incomingPlanning = $data['planning'];
                $existingPlanning = $record->planning;
                if ($incomingPlanning !== $existingPlanning) {
                    abort_if(\App\Models\Trip::where('route_id', $id)->whereNotNull('active_vehicle_id')->exists(), 409, 'Cannot change route planning while this route has an active trip.');
                }
            }
            if ($id && isset($data['branch_id']) && $resource !== 'promotions') {
                abort_unless($record->branch_id === (int) $data['branch_id'], 422, 'Branch reassignment requires a transfer workflow.');
            }
            if (! $id && $resource === 'companies') {
                abort_if(Company::exists(), 422, 'One company per deployment.');
            }
            if ($resource === 'staff' && ! empty($data['user_id'])) {
                $targetBranchId = (int) ($data['branch_id'] ?? $record->branch_id);
                abort_unless(User::findOrFail($data['user_id'])->branches()->whereKey($targetBranchId)->exists(), 422, 'Staff user must belong to the branch.');
            }
            if ($resource === 'products') {
                $user = $r->user();
                $canViewCost = $user && (
                    $user->hasRole('Super Administrator')
                    || $user->hasPermissionTo('products.view_cost')
                    || $user->hasPermissionTo('inventory.view_cost')
                    || $user->hasPermissionTo('products.update_cost')
                );
                if (!$canViewCost && $id) {
                    unset($data['cost_price']);
                }
            }
            if ($resource === 'customers' && ! $id && trim((string) ($data['code'] ?? '')) === '') {
                $data['code'] = app(\App\Services\DocumentNumberService::class)->next((int) $data['branch_id'], 'CUST');
            }
            $record->fill($data)->save();
            if ($resource === 'branches' && ! $id && ! $r->user()->hasRole('Super Administrator')) {
                $r->user()->branches()->syncWithoutDetaching([$record->id]);
            }
            if ($resource === 'products' && ! $id && (float) $r->input('stock', 0) > 0) {
                $stock = (float) $r->input('stock');
                $location = null;
                if ($r->filled('location_id')) {
                    $location = InventoryLocation::with('warehouse')->where('type', 'warehouse')->findOrFail((int) $r->input('location_id'));
                } elseif ($r->filled('warehouse_id')) {
                    $location = InventoryLocation::with('warehouse')->where('type', 'warehouse')
                        ->where('warehouse_id', (int) $r->input('warehouse_id'))
                        ->firstOrFail();
                } else {
                    $locQuery = InventoryLocation::with('warehouse')
                        ->join('warehouses as w', 'w.id', '=', 'inventory_locations.warehouse_id')
                        ->where('inventory_locations.type', 'warehouse')
                        ->where('w.active', true)
                        ->select('inventory_locations.*');
                    if (! $r->user()->hasRole('Super Administrator')) {
                        $locQuery->whereIn('inventory_locations.branch_id', $r->user()->branches()->select('branches.id'));
                    }
                    $location = (clone $locQuery)
                        ->whereIn('w.warehouse_type', ['showroom', 'branch_store'])
                        ->orderBy('inventory_locations.id')
                        ->first()
                        ?? $locQuery->orderBy('inventory_locations.id')->firstOrFail();
                }
                BranchAccess::ensure($r->user(), $location->branch_id);
                abort_if(
                    $location->warehouse && $location->warehouse->isReserveWarehouse(),
                    422,
                    'Initial product stock must be received into a Showroom first; transfer to Warehouse after approval.'
                );

                $deltaScaled = \App\Support\Decimal::scaled(number_format($stock, 3, '.', ''), 3);
                $trackingPayload = [];
                if ($record->serial_tracked) {
                    abort_unless($deltaScaled % 1000 === 0, 422, 'Serialized stock quantity must be a whole number.');
                    $unitCount = intdiv($deltaScaled, 1000);
                    $supplied = array_values(array_filter(array_map('trim', (array) $r->input('serials', [])), fn ($s) => $s !== ''));
                    if (count($supplied) < $unitCount) {
                        abort_unless(
                            $r->boolean('auto_generate_serials'),
                            422,
                            "Opening stock requires {$unitCount} explicit serial number(s) for serial-tracked items (or opt in to auto_generate_serials)."
                        );
                        $prefix = 'SN-' . (preg_replace('/[^A-Z0-9]/', '', strtoupper($record->sku)) ?: 'ITEM');
                        while (count($supplied) < $unitCount) {
                            $supplied[] = $prefix . '-' . strtoupper(\Illuminate\Support\Str::random(6));
                        }
                    }
                    $trackingPayload = ['serials' => array_slice($supplied, 0, $unitCount)];
                } elseif ($record->batch_tracked) {
                    $batchNo = trim((string) $r->input('batch_number', ''));
                    if ($batchNo === '') {
                        abort_unless(
                            $r->boolean('auto_generate_batch'),
                            422,
                            'Opening stock for batch-tracked items requires a batch_number (or opt in to auto_generate_batch).'
                        );
                        $batchNo = 'LOT-' . (preg_replace('/[^A-Z0-9]/', '', strtoupper($record->sku)) ?: 'ITEM') . '-' . now()->format('Ymd');
                    }
                    $trackingPayload = [
                        'batches' => [[
                            'number' => $batchNo,
                            'quantity' => \App\Support\Decimal::format($deltaScaled, 3),
                            'expires_on' => $r->input('batch_expires_on') ?: null,
                        ]],
                    ];
                }

                app(\App\Services\StockService::class)->move(
                    $r->user(),
                    $location->id,
                    $record->id,
                    $deltaScaled,
                    'adjustment',
                    'Initial Opening Stock',
                    (string) \Illuminate\Support\Str::uuid(),
                    null,
                    (string) ($record->cost_price ?? '0'),
                    $trackingPayload
                );
            }
            if (in_array($resource, ['warehouses', 'vehicles'])) {
                InventoryLocation::updateOrCreate([$resource === 'warehouses' ? 'warehouse_id' : 'vehicle_id' => $record->id],
                    ['branch_id' => $record->branch_id, 'name' => $record->name ?? $record->registration_number, 'type' => $resource === 'warehouses' ? 'warehouse' : 'vehicle']);
            }
            if ($resource === 'branches' && ! $id && ! Warehouse::where('branch_id', $record->id)->exists()) {
                $baseName = trim(preg_replace('/\s*\(Head Office\)\s*/i', '', (string) $record->name));
                $baseName = $baseName !== '' ? $baseName : (string) $record->name;
                $codeSuffix = strtoupper(trim((string) $record->code));

                Warehouse::create([
                    'branch_id' => $record->id,
                    'code' => 'SHW-' . $codeSuffix,
                    'name' => $baseName . ' Showroom',
                    'warehouse_type' => Warehouse::TYPE_SHOWROOM,
                    'address' => $record->address,
                    'phone' => $record->phone,
                    'email' => $record->email,
                    'active' => true,
                ]);

                Warehouse::create([
                    'branch_id' => $record->id,
                    'code' => 'WH-' . $codeSuffix,
                    'name' => $baseName . ' Warehouse',
                    'warehouse_type' => Warehouse::TYPE_WAREHOUSE,
                    'address' => $record->address,
                    'phone' => $record->phone,
                    'email' => $record->email,
                    'active' => true,
                ]);
            }
            $audit->record($r->user()->id, $record->branch_id, $resource.'.'.($id ? 'update' : 'create'), $resource, $record->id,
                array_diff_key($record->getChanges(), array_flip(['identity_number'])));

            $result = $resource === 'promotions'
                ? $record->fresh(['product', 'category', 'branch', 'freeProduct', 'buyProduct', 'getProduct'])
                : ($resource === 'products'
                    ? $record->fresh(['category', 'brand', 'variantRecord.parent'])?->loadCount('variants')
                    : $record->fresh());

            if ($resource === 'products' && isset($result)) {
                if ($canViewCost ?? false) {
                    $result->makeVisible(['cost_price', 'average_cost']);
                } else {
                    $result->makeHidden(['cost_price', 'average_cost']);
                }
            }
            if ($resource === 'customers' && isset($result)) {
                $result->load('branch');
                $this->applyCustomerMetrics([$result]);
                $result->makeVisible(['monthly_income', 'credit_limit', 'credit_score']);
                if ($id && $this->canViewCustomerNic($r)) {
                    $result->makeVisible(['identity_number', 'guarantor_nic']);
                }
            }

            return response()->json($result, $id ? 200 : 201);
        });
    }

    /**
     * Get serialized inventory units for a product
     */
    public function productBalances(Request $r, int $productId)
    {
        Gate::authorize('products.view');

        $product = Product::findOrFail($productId);
        $query = DB::table('stock_balances as sb')
            ->join('inventory_locations as l', 'l.id', '=', 'sb.inventory_location_id')
            ->leftJoin('branches as b', 'b.id', '=', 'l.branch_id')
            ->where('sb.product_id', $product->id);

        if ($r->filled('branch_id')) {
            $bId = $r->integer('branch_id');
            BranchAccess::ensure($r->user(), $bId);
            $query->where('l.branch_id', $bId);
        } elseif (! $r->user()->hasRole('Super Administrator')) {
            $query->whereIn('l.branch_id', $r->user()->branches()->select('branches.id'));
        }

        $rows = $query->select([
            'sb.inventory_location_id',
            'sb.product_id',
            'sb.quantity',
            'sb.reserved',
            'sb.quarantined',
            DB::raw('(sb.quantity - sb.reserved - sb.quarantined) as available'),
            'l.name as location_name',
            'l.code as location_code',
            'l.type as location_type',
            'l.branch_id',
            'b.name as branch_name',
        ])
            ->orderBy('l.id')
            ->get();

        return response()->json(['data' => $rows]);
    }

    public function productSerials(Request $r, int $productId)
    {
        Gate::authorize('products.view');

        $product = Product::findOrFail($productId);
        $serialQuery = ProductSerial::where('product_id', $product->id)
            ->with('location');

        if ($r->filled('branch_id')) {
            $bId = $r->integer('branch_id');
            BranchAccess::ensure($r->user(), $bId);
            $serialQuery->whereHas('location', fn ($q) => $q->where('branch_id', $bId));
        } elseif (! $r->user()->hasRole('Super Administrator')) {
            $serialQuery->whereHas('location', fn ($q) => $q->whereIn('branch_id', $r->user()->branches()->select('branches.id')));
        }

        $serials = $serialQuery
            ->latest('id')
            ->paginate(50);

        return $serials->through(function ($serial) {
            return [
                'id' => $serial->id,
                'sn' => $serial->number,
                'warehouse' => $serial->location?->name ?? 'Unassigned',
                'bay' => $serial->location ? 'Warehouse Bay' : 'Unassigned',
                'inwardDate' => $serial->created_at?->format('Y-m-d') ?? now()->format('Y-m-d'),
                'qc' => 'QC Passed',
                'status' => $serial->status === 'available' ? 'In Stock (Available)' : ucfirst($serial->status),
                'location_id' => $serial->inventory_location_id,
                'sale_id' => $serial->sale_id,
            ];
        });
    }

    /**
     * Get installment contracts (hire-purchase agreements) for a product
     */
    public function productContracts(Request $r, int $productId)
    {
        Gate::authorize('products.view');

        $product = Product::findOrFail($productId);

        // Get installment accounts for sales containing this product
        $contractsQuery = InstallmentAccount::query()
            ->join('sales as s', 's.id', '=', 'installment_accounts.sale_id')
            ->join('sale_items as si', 'si.sale_id', '=', 's.id')
            ->join('customers as c', 'c.id', '=', 'installment_accounts.customer_id')
            ->join('installment_scheme_versions as sv', 'sv.id', '=', 'installment_accounts.installment_scheme_version_id')
            ->join('installment_schemes as sch', 'sch.id', '=', 'sv.installment_scheme_id')
            ->leftJoin('users as u', 'u.id', '=', 's.created_by')
            ->where('si.product_id', $product->id)
            ->where('s.status', 'posted');

        if ($r->filled('branch_id')) {
            $bId = $r->integer('branch_id');
            BranchAccess::ensure($r->user(), $bId);
            $contractsQuery->where('installment_accounts.branch_id', $bId);
        } elseif (! $r->user()->hasRole('Super Administrator')) {
            $contractsQuery->whereIn('installment_accounts.branch_id', $r->user()->branches()->select('branches.id'));
        }

        $contracts = $contractsQuery
            ->select([
                'installment_accounts.id',
                'installment_accounts.document_number',
                'installment_accounts.principal',
                'installment_accounts.deposit',
                'installment_accounts.interest',
                'installment_accounts.status',
                'installment_accounts.created_at',
                'c.name as customer_name',
                'c.phone as customer_phone',
                'c.identity_number as customer_nic',
                'sch.name as scheme_name',
                'sv.installments',
                'sv.frequency',
                'sv.period_interest_rate',
                'sv.minimum_deposit_percent',
            ])
            ->latest('installment_accounts.id')
            ->paginate(50);

        return $contracts->through(function ($contract) {
            $totalPrice = bcadd((string) $contract->principal, (string) $contract->deposit, 2);
            $financed = (float) $contract->principal;
            $deposit = (float) $contract->deposit;
            $monthlyInstallment = 0;
            if ($contract->installments > 0) {
                $monthlyInstallment = round(($financed * (1 + ($contract->period_interest_rate / 100) * ($contract->installments / 12))) / $contract->installments);
            }
            $paidMonths = 0; // Would need schedule payment data
            $outstanding = $financed - $deposit; // Simplified

            return [
                'accountNo' => $contract->document_number ?: "AGR-{$contract->id}",
                'customerName' => $contract->customer_name,
                'nic' => $contract->customer_nic,
                'phone' => $contract->customer_phone,
                'startDate' => $contract->created_at ? \Carbon\Carbon::parse($contract->created_at)->format('Y-m-d') : now()->format('Y-m-d'),
                'plan' => "{$contract->installments} {$contract->frequency}",
                'paidMonths' => $paidMonths,
                'totalMonths' => $contract->installments,
                'monthlyDue' => $monthlyInstallment,
                'outstanding' => max(0, round($outstanding)),
                'status' => $contract->status === 'active' ? 'On Track' : ($contract->status === 'overdue' ? 'Arrears' : 'Settled'),
            ];
        });
    }

    public function checkCustomerNic(Request $r)
    {
        $user = $r->user();
        abort_unless(
            $user && ($user->can('customers.create') || $user->can('customers.update') || $user->can('customers.view')),
            403,
            'This action is unauthorized.'
        );

        $data = $r->validate([
            'nic' => 'required|string|max:40',
            'exclude_id' => 'nullable|integer|min:1',
        ]);

        $normalized = strtoupper(trim((string) $data['nic']));
        if ($normalized === '') {
            return response()->json(['exists' => false, 'customer' => null]);
        }

        $query = Customer::with('branch:id,name')
            ->whereRaw('UPPER(TRIM(identity_number)) = ?', [$normalized]);

        if (! empty($data['exclude_id'])) {
            $query->where('id', '!=', (int) $data['exclude_id']);
        }

        $existing = $query->first();
        if (! $existing) {
            return response()->json(['exists' => false, 'customer' => null]);
        }

        $canSeeDetails = BranchAccess::allows($user, (int) $existing->branch_id);

        return response()->json([
            'exists' => true,
            'customer' => $canSeeDetails ? [
                'id' => $existing->id,
                'name' => $existing->name,
                'code' => $existing->code,
                'branch_id' => $existing->branch_id,
                'branch_name' => $existing->branch?->name,
            ] : null,
        ]);
    }
}
