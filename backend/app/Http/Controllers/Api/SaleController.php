<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\SaleRequest;
use App\Models\Branch;
use App\Models\Sale;
use App\Services\SaleService;
use App\Support\BranchAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class SaleController extends Controller
{
    public function index(Request $r)
    {
        $user = $r->user();
        abort_unless(
            $user && (
                $user->can('sales.view')
                || $user->can('returns.view')
                || $user->can('returns.create')
                || $user->can('warranties.view')
                || $user->can('warranties.create')
                || $user->can('finance.view')
            ),
            403,
            'This action is unauthorized.'
        );

        $r->validate([
            'date_from' => 'nullable|date_format:Y-m-d',
            'date_to' => 'nullable|date_format:Y-m-d',
            'from' => 'nullable|date_format:Y-m-d',
            'to' => 'nullable|date_format:Y-m-d',
        ]);

        $perPage = max(1, min(100, (int) $r->query('per_page', 25)));

        $query = BranchAccess::query(Sale::query(), $r->user())
            ->with([
                'customer',
                'branch',
                'items.product',
                'payments',
                'installmentAccount.schemeVersion.scheme',
                'installmentAccount.schedules',
                'installmentAccount.guarantors',
                'user',
                'trip.vehicle',
                'trip.route',
                'inventoryLocation',
            ]);

        if ($r->filled('branch_id')) {
            $bId = $r->integer('branch_id');
            BranchAccess::ensure($r->user(), $bId);
            $query->where('sales.branch_id', $bId);
        }
        if ($r->filled('trip_id')) {
            $query->where('trip_id', $r->integer('trip_id'));
        }
        if ($r->query('channel') === 'fleet') {
            $query->where(function ($sub) {
                $sub->whereNotNull('trip_id')
                    ->orWhereHas('inventoryLocation', fn ($lq) => $lq->where('type', 'vehicle'));
            });
        } elseif ($r->query('channel') === 'showroom') {
            $query->whereNull('trip_id')
                ->where(function ($sub) {
                    $sub->whereNull('inventory_location_id')
                        ->orWhereHas('inventoryLocation', fn ($lq) => $lq->where('type', '!=', 'vehicle'));
                });
        }
        if ($r->filled('search')) {
            $term = '%'.trim((string) $r->query('search')).'%';
            $query->where(function ($sub) use ($term) {
                $sub->where('document_number', 'like', $term)
                    ->orWhere('reference', 'like', $term)
                    ->orWhereHas('customer', fn ($cq) => $cq->where('name', 'like', $term)->orWhere('phone', 'like', $term));
            });
        }
        $dateFrom = $r->query('date_from') ?: $r->query('from');
        $dateTo = $r->query('date_to') ?: $r->query('to');
        if (is_string($dateFrom) && trim($dateFrom) !== '') {
            $query->where('sales.created_at', '>=', Carbon::parse(trim($dateFrom))->startOfDay());
        }
        if (is_string($dateTo) && trim($dateTo) !== '') {
            $query->where('sales.created_at', '<=', Carbon::parse(trim($dateTo))->endOfDay());
        }

        $summaryBase = clone $query;
        $summaryRow = (clone $summaryBase)
            ->leftJoin('installment_accounts as ia', 'ia.sale_id', '=', 'sales.id')
            ->selectRaw("
                COUNT(sales.id) as total_count,
                COALESCE(SUM(sales.total), 0) as total_revenue,
                SUM(CASE WHEN ia.id IS NULL AND sales.status != 'refunded' THEN 1 ELSE 0 END) as cash_count,
                COALESCE(SUM(CASE WHEN ia.id IS NULL AND sales.status != 'refunded' THEN sales.total ELSE 0 END), 0) as cash_total,
                SUM(CASE WHEN ia.id IS NOT NULL THEN 1 ELSE 0 END) as installment_count,
                COALESCE(SUM(CASE WHEN ia.id IS NOT NULL THEN sales.total ELSE 0 END), 0) as installment_total,
                SUM(CASE WHEN sales.status = 'refunded' THEN 1 ELSE 0 END) as refunded_count
            ")
            ->first();

        $paginated = $query->latest('id')->paginate($perPage)->toArray();
        $paginated['summary'] = [
            'total_count' => (int) ($summaryRow->total_count ?? 0),
            'total_revenue' => (float) ($summaryRow->total_revenue ?? 0),
            'cash_count' => (int) ($summaryRow->cash_count ?? 0),
            'cash_total' => (float) ($summaryRow->cash_total ?? 0),
            'installment_count' => (int) ($summaryRow->installment_count ?? 0),
            'installment_total' => (float) ($summaryRow->installment_total ?? 0),
            'refunded_count' => (int) ($summaryRow->refunded_count ?? 0),
        ];

        return $paginated;
    }

    public function show(Request $r, int $id)
    {
        $user = $r->user();
        abort_unless(
            $user && (
                $user->can('sales.view')
                || $user->can('returns.view')
                || $user->can('returns.create')
                || $user->can('warranties.view')
                || $user->can('warranties.create')
                || $user->can('finance.view')
            ),
            403,
            'This action is unauthorized.'
        );

        $r->validate([
            'date_from' => 'nullable|date_format:Y-m-d',
            'date_to' => 'nullable|date_format:Y-m-d',
            'from' => 'nullable|date_format:Y-m-d',
            'to' => 'nullable|date_format:Y-m-d',
        ]);

        return BranchAccess::query(Sale::query(), $r->user())
            ->with(['customer', 'branch', 'items.product', 'payments', 'installmentAccount.schemeVersion.scheme', 'installmentAccount.schedules', 'installmentAccount.guarantors', 'user', 'trip.vehicle', 'trip.route', 'inventoryLocation'])
            ->findOrFail($id);
    }

    public function store(SaleRequest $r, SaleService $service)
    {
        return response()->json($service->post($r->user(), $r->validated()), 201);
    }

    public function heldCarts(Request $r)
    {
        $user = $r->user();
        abort_unless(
            $user && ($user->can('sales.create') || $user->can('sales.view')),
            403,
            'This action is unauthorized.'
        );

        $r->validate([
            'date_from' => 'nullable|date_format:Y-m-d',
            'date_to' => 'nullable|date_format:Y-m-d',
            'from' => 'nullable|date_format:Y-m-d',
            'to' => 'nullable|date_format:Y-m-d',
        ]);
        $branchId = $this->resolveHeldCartBranchId($r);
        if (! $branchId) {
            return response()->json(['data' => []]);
        }

        $raw = DB::table('system_settings')->where('key', $this->heldCartKey($branchId))->value('value');
        $carts = $raw ? json_decode($raw, true) : [];

        return response()->json(['data' => is_array($carts) ? $carts : []]);
    }

    public function storeHeldCart(Request $r)
    {
        Gate::authorize('sales.create');
        $data = $r->validate([
            'id' => 'required|string|max:64',
            'note' => 'nullable|string|max:255',
            'customer' => 'nullable|array',
            'saleType' => 'required|in:cash,installment',
            'cart' => 'required|array|min:1',
            'subtotal' => 'required|numeric|min:0',
            'orderDiscount' => 'required|numeric|min:0',
            'tax' => 'required|numeric|min:0',
            'total' => 'required|numeric|min:0',
            'parkedAt' => 'required|string|max:64',
            'branch_id' => 'nullable|integer|exists:branches,id',
        ]);

        $branchId = $this->resolveHeldCartBranchId($r, $data['branch_id'] ?? null);
        abort_unless($branchId > 0, 422, 'Branch context is required to hold a POS sale.');

        $entry = [
            'id' => $data['id'],
            'note' => $data['note'] ?? '',
            'customer' => $data['customer'] ?? null,
            'saleType' => $data['saleType'],
            'cart' => $data['cart'],
            'subtotal' => $data['subtotal'],
            'orderDiscount' => $data['orderDiscount'],
            'tax' => $data['tax'],
            'total' => $data['total'],
            'parkedAt' => $data['parkedAt'],
            'held_by_user_id' => $r->user()->id,
        ];

        $key = $this->heldCartKey($branchId);
        DB::transaction(function () use ($key, $entry) {
            $row = DB::table('system_settings')->where('key', $key)->lockForUpdate()->first();
            $existing = $row && $row->value ? json_decode($row->value, true) : [];
            if (! is_array($existing)) {
                $existing = [];
            }
            $filtered = array_values(array_filter($existing, fn ($item) => ($item['id'] ?? null) !== $entry['id']));
            array_unshift($filtered, $entry);
            $filtered = array_slice($filtered, 0, 50);

            DB::table('system_settings')->updateOrInsert(
                ['key' => $key],
                [
                    'value' => json_encode($filtered, JSON_THROW_ON_ERROR),
                    'updated_at' => now(),
                    'created_at' => $row?->created_at ?? now(),
                ]
            );
        });

        return response()->json(['data' => $entry], 201);
    }

    public function destroyHeldCart(Request $r, string $cartId)
    {
        Gate::authorize('sales.create');
        $branchId = $this->resolveHeldCartBranchId($r);
        if (! $branchId) {
            return response()->json(['deleted' => false]);
        }

        $key = $this->heldCartKey($branchId);
        DB::transaction(function () use ($key, $cartId) {
            $row = DB::table('system_settings')->where('key', $key)->lockForUpdate()->first();
            if (! $row || ! $row->value) {
                return;
            }
            $existing = json_decode($row->value, true);
            if (! is_array($existing)) {
                return;
            }
            $filtered = array_values(array_filter($existing, fn ($item) => ($item['id'] ?? null) !== $cartId));
            DB::table('system_settings')->where('key', $key)->update([
                'value' => json_encode($filtered, JSON_THROW_ON_ERROR),
                'updated_at' => now(),
            ]);
        });

        return response()->json(['deleted' => true]);
    }

    private function heldCartKey(int $branchId): string
    {
        return "pos_held_carts_branch_{$branchId}";
    }

    private function resolveHeldCartBranchId(Request $r, ?int $explicitBranchId = null): int
    {
        $requested = $explicitBranchId ?: $r->integer('branch_id');
        if ($requested > 0) {
            BranchAccess::ensure($r->user(), $requested);

            return $requested;
        }

        $userBranch = (int) ($r->user()->branches()->value('branches.id') ?? 0);
        if ($userBranch > 0) {
            BranchAccess::ensure($r->user(), $userBranch);

            return $userBranch;
        }

        if ($r->user()->hasRole('Super Administrator')) {
            return (int) (Branch::query()->value('id') ?? 0);
        }

        abort(403, 'Branch access denied.');
    }
}
