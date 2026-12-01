<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Promotion;
use App\Services\AuditService;
use App\Support\BranchAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class PromotionController extends Controller
{
    private function authorizePromotionRead(Request $r): void
    {
        $user = $r->user();
        abort_unless(
            $user && ($user->can('pricing.view') || $user->can('pricing.configure') || $user->can('sales.view') || $user->can('sales.create')),
            403,
            'This action is unauthorized.'
        );
    }

    public function index(Request $r)
    {
        $this->authorizePromotionRead($r);
        $user = $r->user();

        $query = Promotion::with([
            'product:id,name,sku,cash_price,category_id',
            'category:id,name',
            'branch:id,name',
            'freeProduct:id,name,sku,cash_price',
            'buyProduct:id,name,sku,cash_price',
            'getProduct:id,name,sku,cash_price',
        ]);

        if (! $user->hasRole('Super Administrator')) {
            $userBranchIds = $user->branches()->pluck('branches.id');
            $query->where(function ($q) use ($userBranchIds) {
                $q->whereNull('branch_id')->orWhereIn('branch_id', $userBranchIds);
            });
        }

        if ($r->filled('type') && $r->type !== 'all') {
            $query->where('type', $r->type);
        }

        if ($r->filled('status')) {
            if ($r->status === 'active') {
                $query->where('active', true);
            } elseif ($r->status === 'paused') {
                $query->where('active', false);
            }
        }

        if ($r->filled('search')) {
            $s = trim($r->search);
            $query->where(function ($q) use ($s) {
                $q->where('name', 'like', "%{$s}%")
                  ->orWhere('code', 'like', "%{$s}%")
                  ->orWhere('description', 'like', "%{$s}%");
            });
        }

        if ($r->filled('branch_id')) {
            $bId = (int) $r->branch_id;
            BranchAccess::ensure($user, $bId);
            $query->where(function ($q) use ($bId) {
                $q->whereNull('branch_id')->orWhere('branch_id', $bId);
            });
        }

        $perPage = min(100, max(1, (int) $r->input('per_page', 50)));

        return $query->orderByDesc('id')->paginate($perPage);
    }

    public function active(Request $r)
    {
        $this->authorizePromotionRead($r);
        $user = $r->user();
        $today = now()->toDateString();
        $branchId = $r->filled('branch_id') ? (int) $r->branch_id : null;
        if ($branchId !== null) {
            BranchAccess::ensure($user, $branchId);
        }
        $allowedBranchIds = $user->hasRole('Super Administrator')
            ? null
            : $user->branches()->pluck('branches.id')->map(fn ($id) => (int) $id)->all();

        $promotions = Promotion::with([
            'product:id,name,sku,cash_price,category_id',
            'category:id,name',
            'freeProduct:id,name,sku,cash_price',
            'buyProduct:id,name,sku,cash_price',
            'getProduct:id,name,sku,cash_price',
        ])
        ->where('active', true)
        ->where('starts_on', '<=', $today)
        ->where('ends_on', '>=', $today)
        ->where(function ($q) use ($branchId, $allowedBranchIds) {
            $q->whereNull('branch_id');
            if ($branchId !== null) {
                $q->orWhere('branch_id', $branchId);
            } elseif ($allowedBranchIds !== null) {
                $q->orWhereIn('branch_id', $allowedBranchIds ?: [-1]);
            }
        })
        ->orderByDesc('id')
        ->get();

        return response()->json([
            'data' => $promotions,
            'count' => $promotions->count(),
            'server_date' => $today,
        ]);
    }

    public function show(Request $r, int $id)
    {
        $this->authorizePromotionRead($r);

        $promo = Promotion::with([
            'product:id,name,sku,cash_price,category_id',
            'category:id,name',
            'branch:id,name',
            'freeProduct:id,name,sku,cash_price',
            'buyProduct:id,name,sku,cash_price',
            'getProduct:id,name,sku,cash_price',
        ])->findOrFail($id);

        if ($promo->branch_id !== null) {
            BranchAccess::ensure($r->user(), (int) $promo->branch_id);
        }

        return response()->json([
            'data' => $promo,
        ]);
    }

    public function store(Request $r)
    {
        Gate::authorize('pricing.configure');

        $validated = $r->validate([
            'code' => ['required', 'string', 'max:50', 'unique:promotions,code'],
            'name' => ['required', 'string', 'max:255'],
            'type' => ['required', 'string', Rule::in(['product_discount', 'flat_discount', 'free_issue', 'bxgy'])],
            'description' => ['nullable', 'string', 'max:1000'],
            'product_id' => ['nullable', 'integer', 'exists:products,id'],
            'category_id' => ['nullable', 'integer', 'exists:categories,id'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'min_quantity' => ['nullable', 'numeric', 'min:0'],
            'min_order_amount' => ['nullable', 'numeric', 'min:0'],
            'discount_percent' => ['nullable', 'numeric', 'between:0,100'],
            'discount_amount' => ['nullable', 'numeric', 'min:0'],
            'free_product_id' => ['nullable', 'integer', 'exists:products,id'],
            'free_quantity' => ['nullable', 'numeric', 'min:0'],
            'buy_product_id' => ['nullable', 'integer', 'exists:products,id'],
            'buy_quantity' => ['nullable', 'numeric', 'min:0'],
            'get_product_id' => ['nullable', 'integer', 'exists:products,id'],
            'get_quantity' => ['nullable', 'numeric', 'min:0'],
            'get_discount_percent' => ['nullable', 'numeric', 'between:0,100'],
            'customer_group' => ['nullable', 'string', 'max:30'],
            'usage_limit' => ['nullable', 'integer', 'min:1'],
            'starts_on' => ['required', 'date_format:Y-m-d'],
            'ends_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
            'active' => ['nullable', 'boolean'],
        ]);

        if (! empty($validated['branch_id'])) {
            BranchAccess::ensure($r->user(), (int) $validated['branch_id']);
        } else {
            abort_unless($r->user()->hasRole('Super Administrator'), 403, 'Only Super Administrators can create company-wide promotions.');
        }

        return DB::transaction(function () use ($r, $validated) {
            $promo = Promotion::create($validated);
            app(AuditService::class)->record($r->user()->id, $promo->branch_id, 'promotion.create', 'promotion', $promo->id, $validated);

            return response()->json($promo->load(['product', 'category', 'branch', 'freeProduct', 'buyProduct', 'getProduct']), 201);
        });
    }

    public function update(Request $r, int $id)
    {
        Gate::authorize('pricing.configure');

        $promo = Promotion::findOrFail($id);
        if ($promo->branch_id !== null) {
            BranchAccess::ensure($r->user(), (int) $promo->branch_id);
        } else {
            abort_unless($r->user()->hasRole('Super Administrator'), 403, 'Only Super Administrators can modify company-wide promotions.');
        }

        $validated = $r->validate([
            'code' => ['sometimes', 'required', 'string', 'max:50', Rule::unique('promotions', 'code')->ignore($id)],
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'type' => ['sometimes', 'required', 'string', Rule::in(['product_discount', 'flat_discount', 'free_issue', 'bxgy'])],
            'description' => ['nullable', 'string', 'max:1000'],
            'product_id' => ['nullable', 'integer', 'exists:products,id'],
            'category_id' => ['nullable', 'integer', 'exists:categories,id'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'min_quantity' => ['nullable', 'numeric', 'min:0'],
            'min_order_amount' => ['nullable', 'numeric', 'min:0'],
            'discount_percent' => ['nullable', 'numeric', 'between:0,100'],
            'discount_amount' => ['nullable', 'numeric', 'min:0'],
            'free_product_id' => ['nullable', 'integer', 'exists:products,id'],
            'free_quantity' => ['nullable', 'numeric', 'min:0'],
            'buy_product_id' => ['nullable', 'integer', 'exists:products,id'],
            'buy_quantity' => ['nullable', 'numeric', 'min:0'],
            'get_product_id' => ['nullable', 'integer', 'exists:products,id'],
            'get_quantity' => ['nullable', 'numeric', 'min:0'],
            'get_discount_percent' => ['nullable', 'numeric', 'between:0,100'],
            'customer_group' => ['nullable', 'string', 'max:30'],
            'usage_limit' => ['nullable', 'integer', 'min:1'],
            'starts_on' => ['sometimes', 'required', 'date_format:Y-m-d'],
            'ends_on' => ['sometimes', 'required', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
            'active' => ['nullable', 'boolean'],
        ]);

        if (array_key_exists('branch_id', $validated)) {
            if (! empty($validated['branch_id'])) {
                BranchAccess::ensure($r->user(), (int) $validated['branch_id']);
            } else {
                abort_unless($r->user()->hasRole('Super Administrator'), 403, 'Only Super Administrators can assign company-wide scope.');
            }
        }

        return DB::transaction(function () use ($r, $promo, $validated) {
            $promo->update($validated);
            app(AuditService::class)->record($r->user()->id, $promo->branch_id, 'promotion.update', 'promotion', $promo->id, $validated);

            return response()->json($promo->load(['product', 'category', 'branch', 'freeProduct', 'buyProduct', 'getProduct']));
        });
    }

    public function destroy(Request $r, int $id)
    {
        Gate::authorize('pricing.configure');

        $promo = Promotion::findOrFail($id);
        if ($promo->branch_id !== null) {
            BranchAccess::ensure($r->user(), (int) $promo->branch_id);
        } else {
            abort_unless($r->user()->hasRole('Super Administrator'), 403, 'Only Super Administrators can delete company-wide promotions.');
        }

        return DB::transaction(function () use ($r, $promo, $id) {
            app(AuditService::class)->record($r->user()->id, $promo->branch_id, 'promotion.delete', 'promotion', $id, ['code' => $promo->code, 'name' => $promo->name]);
            $promo->delete();

            return response()->json(['message' => 'Promotion deleted successfully.']);
        });
    }
}
