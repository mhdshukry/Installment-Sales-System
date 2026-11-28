<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Promotion;
use App\Services\AuditService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class PromotionController extends Controller
{
    public function index(Request $r)
    {
        $query = Promotion::with([
            'product:id,name,sku,cash_price,category_id',
            'category:id,name',
            'branch:id,name',
            'freeProduct:id,name,sku,cash_price',
            'buyProduct:id,name,sku,cash_price',
            'getProduct:id,name,sku,cash_price',
        ]);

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
            $query->where(function ($q) use ($r) {
                $q->whereNull('branch_id')->orWhere('branch_id', $r->branch_id);
            });
        }

        $perPage = min(100, max(1, (int) $r->input('per_page', 50)));

        return $query->orderByDesc('id')->paginate($perPage);
    }

    public function active(Request $r)
    {
        $today = now()->toDateString();
        $branchId = $r->filled('branch_id') ? (int) $r->branch_id : null;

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
        ->where(function ($q) use ($branchId) {
            $q->whereNull('branch_id');
            if ($branchId) {
                $q->orWhere('branch_id', $branchId);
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
        $promo = Promotion::with([
            'product:id,name,sku,cash_price,category_id',
            'category:id,name',
            'branch:id,name',
            'freeProduct:id,name,sku,cash_price',
            'buyProduct:id,name,sku,cash_price',
            'getProduct:id,name,sku,cash_price',
        ])->findOrFail($id);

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

        return DB::transaction(function () use ($r, $promo, $id) {
            app(AuditService::class)->record($r->user()->id, $promo->branch_id, 'promotion.delete', 'promotion', $id, ['code' => $promo->code, 'name' => $promo->name]);
            $promo->delete();

            return response()->json(['message' => 'Promotion deleted successfully.']);
        });
    }
}
