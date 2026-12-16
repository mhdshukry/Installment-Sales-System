<?php
namespace App\Http\Controllers\Api;
use App\Http\Controllers\Controller;
use App\Models\{Product,ProductVariant,TaxRate};
use App\Services\AuditService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB,Gate};
class PricingController extends Controller
{
    public function taxes(Request $r){abort_unless($r->user()?->can('pricing.view') || $r->user()?->can('pricing.configure') || $r->user()?->can('products.view') || $r->user()?->can('products.create') || $r->user()?->can('products.update') || $r->user()?->can('sales.create'), 403, 'This action is unauthorized.');return TaxRate::orderBy('code')->orderByDesc('effective_from')->paginate(50);}
    public function tax(Request $r){abort_unless($r->user()?->can('pricing.configure') || $r->user()?->can('pricing.create'), 403, 'This action is unauthorized.');$data=$r->validate(['code'=>'required|string|max:30','rate'=>'required|numeric|between:0,100|decimal:0,4','inclusive'=>'required|boolean','effective_from'=>'required|date_format:Y-m-d','effective_until'=>'nullable|date_format:Y-m-d|after_or_equal:effective_from','description'=>'nullable|string|max:500']);return DB::transaction(function()use($r,$data){abort_if(TaxRate::where('code',$data['code'])->where('effective_from',$data['effective_from'])->exists(),409,'Tax version already exists.');$tax=TaxRate::create($data);app(AuditService::class)->record($r->user()->id,null,'pricing.tax.create','tax_rate',$tax->id,$data);return response()->json($tax,201);});}
    public function updateTax(Request $r, int $id){abort_unless($r->user()?->can('pricing.configure') || $r->user()?->can('pricing.update'), 403, 'This action is unauthorized.');$tax=TaxRate::findOrFail($id);$data=$r->validate(['rate'=>'sometimes|numeric|between:0,100|decimal:0,4','inclusive'=>'sometimes|boolean','effective_from'=>'sometimes|date_format:Y-m-d','effective_until'=>'nullable|date_format:Y-m-d|after_or_equal:effective_from','description'=>'nullable|string|max:500']);$tax->update($data);app(AuditService::class)->record($r->user()->id,null,'pricing.tax.update','tax_rate',$tax->id,$data);return response()->json($tax);}
    public function destroyTax(Request $r, int $id){abort_unless($r->user()?->can('pricing.configure') || $r->user()?->can('pricing.update'), 403, 'This action is unauthorized.');$tax=TaxRate::findOrFail($id);abort_if(Product::where('tax_rate_id',$id)->exists(),422,'Cannot delete a tax rate assigned to catalog products.');$tax->delete();app(AuditService::class)->record($r->user()->id,null,'pricing.tax.delete','tax_rate',$id);return response()->json(['message'=>'Tax rate deleted successfully.']);}
    public function variants(Request $r,int $product){Gate::authorize('products.view');return ProductVariant::where('parent_product_id',$product)->with('product')->paginate(50);}
    public function variant(Request $r,int $product){Gate::authorize('products.create');$data=$r->validate(['product_id'=>'required|integer|exists:products,id|unique:product_variants,product_id','attributes'=>'required|array|min:1|max:20','attributes.*'=>'required|string|max:100']);return DB::transaction(function()use($r,$data,$product){Product::whereKey($product)->lockForUpdate()->firstOrFail();abort_if((int)$data['product_id']===$product || ProductVariant::where('product_id',$product)->exists() || ProductVariant::where('parent_product_id',$data['product_id'])->exists(),422,'Variant hierarchy must contain a parent and distinct leaf SKU.');$variant=ProductVariant::create(['parent_product_id'=>$product]+$data);app(AuditService::class)->record($r->user()->id,null,'products.variant','product_variant',$variant->id,$data);return response()->json($variant->load('product'),201);});}
    public function destroyVariant(Request $r, int $product, int $variant)
    {
        Gate::authorize('products.update');
        $record = ProductVariant::where('parent_product_id', $product)->whereKey($variant)->firstOrFail();
        $record->delete();
        app(AuditService::class)->record($r->user()->id, null, 'products.variant.delete', 'product_variant', $variant, ['parent_product_id' => $product]);
        return response()->json(['message' => 'Variant link removed successfully.']);
    }
    public function tracking(Request $r, int $location, int $product)
    {
        $user = $r->user();
        abort_unless(
            $user && (
                $user->can('inventory.view')
                || $user->can('inventory.transfer')
                || $user->can('inventory.adjust')
                || $user->can('inventory.approve')
                || $user->can('sales.create')
                || $user->can('sales.view')
                || $user->can('trips.operate')
                || $user->can('trips.manage')
                || $user->can('service.create')
            ),
            403,
            'This action is unauthorized.'
        );
        $record = \App\Models\InventoryLocation::findOrFail($location);
        \App\Support\BranchAccess::ensure($user, $record->branch_id);
        return app(\App\Services\TrackingService::class)->at($location, $product);
    }

    /**
     * Universal POS scanner resolver: supports product barcodes, SKUs,
     * arbitrary `{code}-{batch}` lot-encoded labels, and serial/IMEI stickers.
     */
    public function posLookup(Request $r)
    {
        $user = $r->user();
        abort_unless(
            $user && ($user->can('sales.create') || $user->can('sales.view') || $user->can('trips.operate') || $user->can('products.view')),
            403,
            'This action is unauthorized.'
        );
        $data = $r->validate([
            'code' => 'required|string|max:150',
            'location_id' => 'nullable|integer|exists:inventory_locations,id',
        ]);

        $code = trim($data['code']);
        $location = ! empty($data['location_id'])
            ? \App\Models\InventoryLocation::findOrFail((int) $data['location_id'])
            : null;
        if ($location) {
            \App\Support\BranchAccess::ensure($r->user(), $location->branch_id);
        }

        // 1. Exact product barcode or SKU match
        $product = Product::with(['category', 'brand', 'variants.product'])
            ->where(function ($q) use ($code) {
                $q->where('barcode', $code)->orWhereRaw('LOWER(sku) = ?', [strtolower($code)]);
            })
            ->first();

        if ($product) {
            return response()->json([
                'match_type' => 'product',
                'product' => $product,
                'batch' => null,
                'serial_number' => null,
            ]);
        }

        // 2. Serial / IMEI sticker match (scoped to active location or user's allocated branches)
        $serialQuery = DB::table('product_serials as ps')
            ->leftJoin('inventory_locations as loc', 'loc.id', '=', 'ps.inventory_location_id')
            ->where('ps.number', $code)
            ->select('ps.*', 'loc.branch_id as location_branch_id');
        $serial = $serialQuery->first();
        if ($serial) {
            if ($serial->status !== 'available') {
                return response()->json([
                    'message' => "Serial/IMEI {$code} is not available (status: {$serial->status}).",
                ], 422);
            }
            if ($location && (int) $serial->inventory_location_id !== (int) $location->id) {
                return response()->json([
                    'message' => "Serial/IMEI {$code} belongs to a different inventory location.",
                ], 422);
            }
            if (! $location && $r->user() && ! $r->user()->hasRole('Super Administrator')) {
                $allowedBranchIds = $r->user()->branches()->pluck('branches.id')->map(fn ($id) => (int) $id)->all();
                if (! $serial->location_branch_id || ! in_array((int) $serial->location_branch_id, $allowedBranchIds, true)) {
                    return response()->json([
                        'message' => "Serial/IMEI {$code} belongs to another branch.",
                    ], 422);
                }
            }
            $serialProduct = Product::with(['category', 'brand', 'variants.product'])->find($serial->product_id);
            if ($serialProduct) {
                return response()->json([
                    'match_type' => 'serial',
                    'product' => $serialProduct,
                    'batch' => null,
                    'serial_number' => $serial->number,
                ]);
            }
        }

        // 3. Batch-encoded barcode match (`{barcode|sku}-{batch.number}`) for ANY batch number format
        $batchesQuery = DB::table('product_batches as pb')
            ->join('products as p', 'p.id', '=', 'pb.product_id');

        if ($location) {
            $batchesQuery->leftJoin('batch_balances as bb', function ($join) use ($location) {
                $join->on('bb.product_batch_id', '=', 'pb.id')
                    ->where('bb.inventory_location_id', '=', $location->id);
            });
            $batchesQuery->select('pb.*', 'bb.quantity as location_quantity', 'p.id as matched_product_id', 'p.barcode as matched_barcode', 'p.sku as matched_sku');
        } else {
            $batchesQuery->select('pb.*', DB::raw('0 as location_quantity'), 'p.id as matched_product_id', 'p.barcode as matched_barcode', 'p.sku as matched_sku');
        }

        $lowerCode = strtolower($code);
        $possibleNumbers = [$lowerCode];
        $offset = 0;
        while (($dashPos = strpos($lowerCode, '-', $offset)) !== false) {
            $suffix = substr($lowerCode, $dashPos + 1);
            if ($suffix !== '') {
                $possibleNumbers[] = $suffix;
            }
            $offset = $dashPos + 1;
        }
        $possibleNumbers = array_values(array_unique($possibleNumbers));

        $candidates = $batchesQuery
            ->whereIn(DB::raw('LOWER(pb.number)'), $possibleNumbers)
            ->get();

        foreach ($candidates as $cand) {
            $batchSuffix = '-' . strtolower((string) $cand->number);
            $matchesExtended = (
                (! empty($cand->matched_barcode) && strtolower($cand->matched_barcode . $batchSuffix) === $lowerCode)
                || (! empty($cand->matched_sku) && strtolower($cand->matched_sku . $batchSuffix) === $lowerCode)
                || strtolower((string) $cand->number) === $lowerCode
            );

            if ($matchesExtended) {
                $matchedProduct = Product::with(['category', 'brand', 'variants.product'])->find($cand->matched_product_id);
                if ($matchedProduct) {
                    if ($location) {
                        $qtyAtLocation = (float) ($cand->location_quantity ?? 0);
                    } elseif ($r->user() && ! $r->user()->hasRole('Super Administrator')) {
                        $allowedBranchIds = $r->user()->branches()->pluck('branches.id')->map(fn ($id) => (int) $id)->all();
                        $qtyAtLocation = (float) DB::table('batch_balances as bb')
                            ->join('inventory_locations as loc', 'loc.id', '=', 'bb.inventory_location_id')
                            ->where('bb.product_batch_id', $cand->id)
                            ->whereIn('loc.branch_id', $allowedBranchIds ?: [-1])
                            ->sum('bb.quantity');
                    } else {
                        $qtyAtLocation = (float) DB::table('batch_balances')->where('product_batch_id', $cand->id)->sum('quantity');
                    }

                    return response()->json([
                        'match_type' => 'batch',
                        'product' => $matchedProduct,
                        'batch' => [
                            'id' => (int) $cand->id,
                            'number' => $cand->number,
                            'expires_on' => $cand->expires_on,
                            'cash_price' => (float) ($cand->cash_price ?? $matchedProduct->cash_price),
                            'wholesale_price' => (float) ($cand->wholesale_price ?? $matchedProduct->wholesale_price ?? $matchedProduct->cash_price),
                            'installment_price' => (float) ($cand->installment_price ?? $matchedProduct->installment_price ?? $matchedProduct->cash_price),
                            'quantity' => $qtyAtLocation,
                        ],
                        'serial_number' => null,
                    ]);
                }
            }
        }

        return response()->json(['message' => "No product, variant, batch, or serial found for code \"{$code}\"."], 404);
    }
}
