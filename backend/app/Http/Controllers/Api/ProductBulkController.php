<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Brand;
use App\Models\Category;
use App\Models\InventoryLocation;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Warehouse;
use App\Services\AuditService;
use App\Services\IdempotencyService;
use App\Services\StockService;
use App\Support\BranchAccess;
use App\Support\Decimal;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ProductBulkController extends Controller
{
    private const CSV_HEADERS = [
        'product_mode',
        'parent_sku',
        'parent_name',
        'variant_attributes',
        'name',
        'sku',
        'barcode',
        'model_number',
        'description',
        'warranty_period',
        'category',
        'brand',
        'unit',
        'cost_price',
        'wholesale_price',
        'installment_price',
        'cash_price',
        'reorder_level',
        'tracking_mode',
        'warehouse_code',
        'opening_stock',
        'serial_numbers',
        'batch_number',
        'batch_expires_on',
        'active',
        'pos_eligible',
    ];

    /**
     * Download CSV import template (sample or blank).
     */
    public function template(Request $r)
    {
        Gate::authorize('products.view');

        $blank = $r->boolean('blank', false);
        $rows = [self::CSV_HEADERS];

        if (! $blank) {
            $rows[] = [
                'single',
                '',
                '',
                '',
                'Samsung 55 Crystal 4K Smart TV',
                'SAM-TV-55CU7000',
                '8806094900011',
                'UA55CU7000',
                '4K UHD Smart LED Television with Crystal Processor',
                '24 Months',
                'Smart TVs',
                'Samsung',
                'pcs',
                '165000.00',
                '182000.00',
                '227700.00',
                '198000.00',
                '3',
                'serial',
                'CMB-MAIN',
                '2',
                'SN-TV55-000101|SN-TV55-000102',
                '',
                '',
                '1',
                '1',
            ];
            $rows[] = [
                'variant',
                'APL-IP15P',
                'Apple iPhone 15 Pro',
                'Color=Titanium Black; Storage=256GB',
                'Apple iPhone 15 Pro - 256GB Titanium Black',
                'APL-IP15P-BLK-256',
                '194253900101',
                'A2848',
                'ProRes OLED Flagship Smartphone',
                '12 Months',
                'Mobile Phones',
                'Apple',
                'pcs',
                '345000.00',
                '368000.00',
                '454250.00',
                '395000.00',
                '2',
                'serial',
                'CMB-MAIN',
                '3',
                '35890112000101|35890112000102|35890112000103',
                '',
                '',
                '1',
                '1',
            ];
            $rows[] = [
                'variant',
                'APL-IP15P',
                'Apple iPhone 15 Pro',
                'Color=Natural Titanium; Storage=512GB',
                'Apple iPhone 15 Pro - 512GB Natural Titanium',
                'APL-IP15P-NAT-512',
                '194253900102',
                'A2848',
                'ProRes OLED Flagship Smartphone 512GB',
                '12 Months',
                'Mobile Phones',
                'Apple',
                'pcs',
                '410000.00',
                '435000.00',
                '538200.00',
                '468000.00',
                '2',
                'serial',
                'CMB-MAIN',
                '2',
                '35890112000201|35890112000202',
                '',
                '',
                '1',
                '1',
            ];
            $rows[] = [
                'single',
                '',
                '',
                '',
                'Philips 1.5L Stainless Electric Kettle',
                'PHI-KTL-HD9306',
                '8710103821014',
                'HD9306/02',
                'Food-grade stainless steel fast-boil kettle',
                '12 Months',
                'Home Appliances',
                'Philips',
                'pcs',
                '7200.00',
                '8100.00',
                '10925.00',
                '9500.00',
                '10',
                'batch',
                'CMB-MAIN',
                '25',
                '',
                'LOT-PHI-2026Q4',
                '2028-12-31',
                '1',
                '1',
            ];
        }

        $handle = fopen('php://temp', 'r+');
        // UTF-8 BOM for Excel compatibility
        fwrite($handle, "\xEF\xBB\xBF");
        foreach ($rows as $row) {
            fputcsv($handle, $row);
        }
        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);

        $filename = $blank ? 'bulk_products_blank_template.csv' : 'bulk_products_template.csv';

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }

    /**
     * Pre-validate a bulk batch against live DB constraints without committing.
     */
    public function validateBatch(Request $r)
    {
        Gate::authorize('products.create');

        $payload = $r->validate([
            'items' => 'required|array|min:1|max:500',
            'items.*.product_mode' => 'nullable|in:single,variant',
            'items.*.parent_product_id' => 'nullable|integer|exists:products,id',
            'items.*.parent_sku' => 'nullable|string|max:60',
            'items.*.parent_name' => 'nullable|string|max:255',
            'items.*.variant_attributes' => 'nullable|array|max:20',
            'items.*.variant_attributes.*' => 'nullable|string|max:100',
            'items.*.name' => 'nullable|string|max:255',
            'items.*.sku' => 'nullable|string|max:60',
            'items.*.barcode' => 'nullable|string|max:80',
            'items.*.model_number' => 'nullable|string|max:120',
            'items.*.description' => 'nullable|string|max:4000',
            'items.*.warranty_period' => 'nullable|string|max:60',
            'items.*.category_id' => 'nullable|integer|exists:categories,id',
            'items.*.category_name' => 'nullable|string|max:255',
            'items.*.brand_id' => 'nullable|integer|exists:brands,id',
            'items.*.brand_name' => 'nullable|string|max:255',
            'items.*.unit' => 'nullable|string|max:20',
            'items.*.cash_price' => 'nullable|numeric|min:0|max:99999999|decimal:0,2',
            'items.*.cost_price' => 'nullable|numeric|min:0|max:99999999|decimal:0,2',
            'items.*.wholesale_price' => 'nullable|numeric|min:0|max:99999999|decimal:0,2',
            'items.*.installment_price' => 'nullable|numeric|min:0|max:99999999|decimal:0,2',
            'items.*.reorder_level' => 'nullable|numeric|min:0|max:99999999|decimal:0,3',
            'items.*.tracking_mode' => 'nullable|in:none,serial,batch',
            'items.*.stock' => 'nullable|numeric|min:0|max:99999999|decimal:0,3',
            'items.*.location_id' => 'nullable|integer|exists:inventory_locations,id',
            'items.*.warehouse_id' => 'nullable|integer|exists:warehouses,id',
            'items.*.warehouse_code' => 'nullable|string|max:60',
            'items.*.serials' => 'nullable|array|max:10000',
            'items.*.serials.*' => 'nullable|string|max:100',
            'items.*.auto_generate_serials' => 'nullable|boolean',
            'items.*.batch_number' => 'nullable|string|max:80',
            'items.*.batch_expires_on' => 'nullable|date_format:Y-m-d',
            'items.*.tax_rate_id' => 'nullable|integer|exists:tax_rates,id',
            'items.*.active' => 'nullable|boolean',
            'items.*.pos_eligible' => 'nullable|boolean',
        ]);

        $items = $payload['items'];
        $analysis = $this->analyzeItems($r->user(), $items);

        return response()->json($analysis);
    }

    /**
     * Atomically import a validated batch of Single and Variant-Serial products.
     */
    public function store(Request $r)
    {
        Gate::authorize('products.create');
        if (function_exists('set_time_limit')) {
            @set_time_limit(120);
        }

        $data = $r->validate([
            'idempotency_key' => 'sometimes|uuid',
            'items' => 'required|array|min:1|max:500',
            'items.*.product_mode' => 'sometimes|in:single,variant',
            'items.*.parent_product_id' => 'nullable|integer|exists:products,id',
            'items.*.parent_sku' => 'nullable|string|max:60',
            'items.*.parent_name' => 'nullable|string|max:255',
            'items.*.variant_attributes' => 'nullable|array|max:20',
            'items.*.variant_attributes.*' => 'required|string|max:100',
            'items.*.name' => 'required|string|max:255',
            'items.*.sku' => 'required|string|max:60',
            'items.*.barcode' => 'nullable|string|max:80',
            'items.*.model_number' => 'nullable|string|max:120',
            'items.*.description' => 'nullable|string|max:4000',
            'items.*.warranty_period' => 'nullable|string|max:60',
            'items.*.category_id' => 'nullable|integer|exists:categories,id',
            'items.*.category_name' => 'nullable|string|max:255',
            'items.*.brand_id' => 'nullable|integer|exists:brands,id',
            'items.*.brand_name' => 'nullable|string|max:255',
            'items.*.unit' => 'required|string|max:20',
            'items.*.cost_price' => 'required|numeric|min:0|max:99999999|decimal:0,2',
            'items.*.wholesale_price' => 'nullable|numeric|min:0|max:99999999|decimal:0,2',
            'items.*.installment_price' => 'nullable|numeric|min:0|max:99999999|decimal:0,2',
            'items.*.cash_price' => 'required|numeric|min:0|max:99999999|decimal:0,2',
            'items.*.reorder_level' => 'sometimes|numeric|min:0|max:99999999|decimal:0,3',
            'items.*.tracking_mode' => 'sometimes|in:none,serial,batch',
            'items.*.location_id' => 'nullable|integer|exists:inventory_locations,id',
            'items.*.warehouse_id' => 'nullable|integer|exists:warehouses,id',
            'items.*.warehouse_code' => 'nullable|string|max:60',
            'items.*.stock' => 'nullable|numeric|min:0|max:99999999|decimal:0,3',
            'items.*.serials' => 'sometimes|array|max:10000',
            'items.*.serials.*' => 'required|string|max:100',
            'items.*.auto_generate_serials' => 'sometimes|boolean',
            'items.*.batch_number' => 'nullable|string|max:80',
            'items.*.batch_expires_on' => 'nullable|date_format:Y-m-d',
            'items.*.tax_rate_id' => 'nullable|integer|exists:tax_rates,id',
            'items.*.active' => 'sometimes|boolean',
            'items.*.pos_eligible' => 'sometimes|boolean',
        ]);

        $actor = $r->user();
        $idempotencyKey = $data['idempotency_key'] ?? (string) Str::uuid();

        $runner = function () use ($actor, $data) {
            $items = $data['items'];
            $analysis = $this->analyzeItems($actor, $items);

            if (! $analysis['valid']) {
                $errors = [];
                foreach ($analysis['rows'] as $row) {
                    if ($row['status'] === 'error') {
                        $errors['items.'.$row['index']] = $row['errors'];
                    }
                }
                throw ValidationException::withMessages($errors);
            }

            return DB::transaction(function () use ($actor, $items) {
                $user = $actor;
                $canViewCost = $user && (
                    $user->hasRole('Super Administrator')
                    || $user->can('products.view_cost')
                    || $user->can('inventory.view_cost')
                    || $user->can('products.update_cost')
                );

                // Cache categories & brands case-insensitively
                $categoriesByName = Category::all()->keyBy(fn ($c) => mb_strtolower(trim($c->name)));
                $brandsByName = Brand::all()->keyBy(fn ($b) => mb_strtolower(trim($b->name)));

                $resolveCategory = function (?int $catId, ?string $catName) use (&$categoriesByName): ?int {
                    if ($catId) {
                        return $catId;
                    }
                    $clean = trim((string) $catName);
                    if ($clean === '' || $clean === '__custom') {
                        return Category::value('id');
                    }
                    $key = mb_strtolower($clean);
                    if (! $categoriesByName->has($key)) {
                        $created = Category::create(['name' => $clean]);
                        $categoriesByName->put($key, $created);
                    }

                    return $categoriesByName->get($key)->id;
                };

                $resolveBrand = function (?int $brandId, ?string $brandName) use (&$brandsByName): ?int {
                    if ($brandId) {
                        return $brandId;
                    }
                    $clean = trim((string) $brandName);
                    if ($clean === '' || $clean === '__custom') {
                        return Brand::value('id');
                    }
                    $key = mb_strtolower($clean);
                    if (! $brandsByName->has($key)) {
                        $created = Brand::create(['name' => $clean]);
                        $brandsByName->put($key, $created);
                    }

                    return $brandsByName->get($key)->id;
                };

                $existingProductsBySku = Product::select('id', 'sku')
                    ->get()
                    ->keyBy(fn ($p) => mb_strtoupper(trim($p->sku)));
                $seenSerials = DB::table('product_serials')->pluck('number')->flip()->all();
                $stockService = app(StockService::class);
                $operationId = (string) Str::uuid();
                $locationCache = [];
                $branchAccessCache = [];

                $createdProducts = [];
                $parentsCreated = 0;
                $variantsCreated = 0;
                $serialsRegistered = 0;
                $totalUnitsStocked = 0.0;

                // Track newly created or matched parent products by uppercase SKU
                $parentCacheBySku = [];

                // Pass 1: create standalone SINGLE products first so variants referencing them as parent_sku succeed
                $orderedIndices = [];
                foreach ($items as $idx => $item) {
                    if (($item['product_mode'] ?? 'single') === 'single') {
                        $orderedIndices[] = $idx;
                    }
                }
                foreach ($items as $idx => $item) {
                    if (($item['product_mode'] ?? 'single') !== 'single') {
                        $orderedIndices[] = $idx;
                    }
                }

                foreach ($orderedIndices as $idx) {
                    $item = $items[$idx];
                    $mode = $item['product_mode'] ?? 'single';
                    $sku = trim($item['sku']);
                    $skuKey = mb_strtoupper($sku);
                    $barcode = isset($item['barcode']) && trim((string) $item['barcode']) !== ''
                        ? trim((string) $item['barcode'])
                        : null;

                    $categoryId = $resolveCategory($item['category_id'] ?? null, $item['category_name'] ?? null);
                    $brandId = $resolveBrand($item['brand_id'] ?? null, $item['brand_name'] ?? null);
                    $trackingMode = $item['tracking_mode'] ?? 'none';

                    $parentId = null;
                    if ($mode === 'variant') {
                        if (! empty($item['parent_product_id'])) {
                            $parent = Product::whereKey((int) $item['parent_product_id'])->lockForUpdate()->firstOrFail();
                            abort_if(ProductVariant::where('product_id', $parent->id)->exists(), 422, "Row ".($idx + 1).": Selected parent product is already a variant.");
                            $parentId = $parent->id;
                        } else {
                            $parentSku = trim((string) ($item['parent_sku'] ?? ''));
                            if ($parentSku === '') {
                                $parentSku = 'GRP-'.preg_replace('/[^A-Z0-9]/', '', mb_strtoupper(Str::slug($item['parent_name'] ?? $item['name'], ''))).'-'.substr(md5($item['parent_name'] ?? $item['name']), 0, 4);
                            }
                            $parentSkuKey = mb_strtoupper($parentSku);

                            if (isset($parentCacheBySku[$parentSkuKey])) {
                                $parentId = $parentCacheBySku[$parentSkuKey]->id;
                            } elseif ($existingProductsBySku->has($parentSkuKey)) {
                                $existingParent = $existingProductsBySku->get($parentSkuKey);
                                abort_if(ProductVariant::where('product_id', $existingParent->id)->exists(), 422, "Row ".($idx + 1).": Parent SKU {$parentSku} belongs to a leaf variant.");
                                $parentCacheBySku[$parentSkuKey] = $existingParent;
                                $parentId = $existingParent->id;
                            } else {
                                $parentName = trim((string) ($item['parent_name'] ?? ''));
                                if ($parentName === '') {
                                    $parentName = trim(explode(' - ', $item['name'])[0]) ?: $item['name'];
                                }
                                $parentProduct = Product::create([
                                    'category_id' => $categoryId,
                                    'brand_id' => $brandId,
                                    'sku' => $parentSku,
                                    'barcode' => null,
                                    'name' => $parentName,
                                    'model_number' => isset($item['model_number']) && trim((string) $item['model_number']) !== '' ? trim((string) $item['model_number']) : null,
                                    'description' => isset($item['description']) && trim((string) $item['description']) !== '' ? trim((string) $item['description']) : null,
                                    'warranty_period' => isset($item['warranty_period']) && trim((string) $item['warranty_period']) !== '' ? trim((string) $item['warranty_period']) : null,
                                    'unit' => trim($item['unit']),
                                    'cost_price' => number_format((float) $item['cost_price'], 2, '.', ''),
                                    'wholesale_price' => isset($item['wholesale_price']) && $item['wholesale_price'] !== ''
                                        ? number_format((float) $item['wholesale_price'], 2, '.', '')
                                        : null,
                                    'installment_price' => isset($item['installment_price']) && $item['installment_price'] !== ''
                                        ? number_format((float) $item['installment_price'], 2, '.', '')
                                        : null,
                                    'cash_price' => number_format((float) $item['cash_price'], 2, '.', ''),
                                    'reorder_level' => number_format((float) ($item['reorder_level'] ?? 3), 3, '.', ''),
                                    'serial_tracked' => false,
                                    'batch_tracked' => false,
                                    'tax_rate_id' => $item['tax_rate_id'] ?? null,
                                    'active' => $item['active'] ?? true,
                                    'pos_eligible' => $item['pos_eligible'] ?? true,
                                ]);
                                $existingProductsBySku->put($parentSkuKey, $parentProduct);
                                $parentCacheBySku[$parentSkuKey] = $parentProduct;
                                $parentId = $parentProduct->id;
                                $parentsCreated++;
                                $createdProducts[] = $parentProduct;
                            }
                        }
                    }

                    $product = Product::create([
                        'category_id' => $categoryId,
                        'brand_id' => $brandId,
                        'sku' => $sku,
                        'barcode' => $barcode,
                        'name' => trim($item['name']),
                        'model_number' => isset($item['model_number']) && trim((string) $item['model_number']) !== '' ? trim((string) $item['model_number']) : null,
                        'description' => isset($item['description']) && trim((string) $item['description']) !== '' ? trim((string) $item['description']) : null,
                        'warranty_period' => isset($item['warranty_period']) && trim((string) $item['warranty_period']) !== '' ? trim((string) $item['warranty_period']) : null,
                        'unit' => trim($item['unit']),
                        'cost_price' => number_format((float) $item['cost_price'], 2, '.', ''),
                        'wholesale_price' => isset($item['wholesale_price']) && $item['wholesale_price'] !== ''
                            ? number_format((float) $item['wholesale_price'], 2, '.', '')
                            : null,
                        'installment_price' => isset($item['installment_price']) && $item['installment_price'] !== ''
                            ? number_format((float) $item['installment_price'], 2, '.', '')
                            : null,
                        'cash_price' => number_format((float) $item['cash_price'], 2, '.', ''),
                        'reorder_level' => number_format((float) ($item['reorder_level'] ?? 3), 3, '.', ''),
                        'serial_tracked' => $trackingMode === 'serial',
                        'batch_tracked' => $trackingMode === 'batch',
                        'tax_rate_id' => $item['tax_rate_id'] ?? null,
                        'active' => $item['active'] ?? true,
                        'pos_eligible' => $item['pos_eligible'] ?? true,
                    ]);

                    $existingProductsBySku->put($skuKey, $product);

                    if ($mode === 'variant' && $parentId) {
                        $attrs = $item['variant_attributes'] ?? [];
                        if (empty($attrs)) {
                            $attrs = ['Variant' => trim($item['name'])];
                        }
                        ProductVariant::create([
                            'parent_product_id' => $parentId,
                            'product_id' => $product->id,
                            'attributes' => $attrs,
                        ]);
                        $variantsCreated++;
                    }

                    // Opening stock allocation + serial / batch registration
                    $stock = (float) ($item['stock'] ?? 0);
                    $cleanSerials = array_values(array_filter(array_map('trim', $item['serials'] ?? []), fn ($s) => $s !== ''));
                    if ($stock <= 0 && count($cleanSerials) > 0 && $trackingMode === 'serial') {
                        $stock = (float) count($cleanSerials);
                    }

                    if ($stock > 0) {
                        $locCacheKey = ($item['location_id'] ?? '') . '|' . ($item['warehouse_id'] ?? '') . '|' . mb_strtoupper(trim((string) ($item['warehouse_code'] ?? '')));
                        if (! isset($locationCache[$locCacheKey])) {
                            $locationCache[$locCacheKey] = $this->resolveLocation($actor, $item);
                        }
                        $location = $locationCache[$locCacheKey];
                        if (! isset($branchAccessCache[$location->branch_id])) {
                            BranchAccess::ensure($actor, $location->branch_id);
                            $branchAccessCache[$location->branch_id] = true;
                        }

                        $trackingPayload = [];
                        $deltaScaled = Decimal::scaled(number_format($stock, 3, '.', ''), 3);

                        if ($trackingMode === 'serial') {
                            abort_unless($deltaScaled % 1000 === 0, 422, "Row ".($idx + 1).": Serialized stock quantity must be a whole number.");
                            $unitCount = intdiv($deltaScaled, 1000);
                            $autoGen = (bool) ($item['auto_generate_serials'] ?? false);

                            if (count($cleanSerials) < $unitCount) {
                                abort_unless($autoGen, 422, "Row ".($idx + 1).": Expected {$unitCount} serial number(s), got ".count($cleanSerials).".");
                                $prefix = 'SN-'.(preg_replace('/[^A-Z0-9]/', '', $skuKey) ?: 'ITEM');
                                while (count($cleanSerials) < $unitCount) {
                                    do {
                                        $candidate = $prefix.'-'.strtoupper(Str::random(6));
                                    } while (isset($seenSerials[$candidate]));
                                    $seenSerials[$candidate] = true;
                                    $cleanSerials[] = $candidate;
                                }
                            } else {
                                $cleanSerials = array_slice($cleanSerials, 0, $unitCount);
                                foreach ($cleanSerials as $sn) {
                                    $seenSerials[$sn] = true;
                                }
                            }

                            $trackingPayload = ['serials' => $cleanSerials];
                            $serialsRegistered += count($cleanSerials);
                        } elseif ($trackingMode === 'batch') {
                            $batchNo = trim((string) ($item['batch_number'] ?? ''));
                            if ($batchNo === '') {
                                $batchNo = 'LOT-'.(preg_replace('/[^A-Z0-9]/', '', $skuKey) ?: 'ITEM').'-'.now()->format('Ymd');
                            }
                            $trackingPayload = [
                                'batches' => [
                                    [
                                        'number' => $batchNo,
                                        'quantity' => Decimal::format($deltaScaled, 3),
                                        'expires_on' => $item['batch_expires_on'] ?? null,
                                    ],
                                ],
                            ];
                        }

                        $stockService->move(
                            $actor,
                            $location->id,
                            $product->id,
                            $deltaScaled,
                            'adjustment',
                            'Bulk Product Upload Opening Stock',
                            $operationId,
                            null,
                            (string) $product->cost_price,
                            $trackingPayload
                        );
                        $totalUnitsStocked += $stock;
                    }

                    $createdProducts[] = $product;
                }

                // Refresh all created products for accurate stock & relations
                $freshProducts = Product::whereIn('id', collect($createdProducts)->pluck('id'))
                    ->with(['category', 'brand', 'variantRecord'])
                    ->orderBy('id')
                    ->get();

                if ($canViewCost) {
                    $freshProducts->each->makeVisible(['cost_price', 'average_cost']);
                } else {
                    $freshProducts->each->makeHidden(['cost_price', 'average_cost']);
                }

                app(AuditService::class)->record(
                    $actor->id,
                    $actor->branches()->first()?->id,
                    'products.bulk_create',
                    'product',
                    $operationId,
                    [
                        'created_count' => $freshProducts->count(),
                        'parents_created' => $parentsCreated,
                        'variants_created' => $variantsCreated,
                        'serials_registered' => $serialsRegistered,
                        'total_units_stocked' => $totalUnitsStocked,
                    ]
                );

                return [
                    'message' => 'Bulk product upload completed successfully.',
                    'operation_id' => $operationId,
                    'created_count' => $freshProducts->count(),
                    'parents_created' => $parentsCreated,
                    'variants_created' => $variantsCreated,
                    'serials_registered' => $serialsRegistered,
                    'total_units_stocked' => $totalUnitsStocked,
                    'products' => $freshProducts->toArray(),
                ];
            });
        };

        $result = $r->filled('idempotency_key')
            ? app(IdempotencyService::class)->run(
                $actor,
                'products.bulk_create',
                $idempotencyKey,
                $data['items'],
                $runner
            )
            : $runner();

        return response()->json($result, 201);
    }

    private function analyzeItems($actor, array $items): array
    {
        $existingSkus = DB::table('products')->pluck('sku')->map(fn ($s) => mb_strtoupper(trim($s)))->flip()->all();
        $existingBarcodes = DB::table('products')->whereNotNull('barcode')->pluck('barcode')->map(fn ($b) => mb_strtoupper(trim($b)))->flip()->all();
        $existingSerials = DB::table('product_serials')->pluck('number')->flip()->all();
        $leafVariantProductIds = DB::table('product_variants')->pluck('product_id')->flip()->all();
        $existingProductIdsBySku = DB::table('products')->pluck('id', 'sku')->mapWithKeys(fn ($id, $sku) => [mb_strtoupper(trim($sku)) => $id])->all();

        $batchSkus = [];
        $batchBarcodes = [];
        $batchSerials = [];
        $batchSingleSkus = [];

        foreach ($items as $idx => $item) {
            $sku = mb_strtoupper(trim((string) ($item['sku'] ?? '')));
            if ($sku !== '') {
                $batchSkus[$sku][] = $idx;
                if (($item['product_mode'] ?? 'single') === 'single') {
                    $batchSingleSkus[$sku] = true;
                }
            }
            $bc = mb_strtoupper(trim((string) ($item['barcode'] ?? '')));
            if ($bc !== '') {
                $batchBarcodes[$bc][] = $idx;
            }
            foreach (($item['serials'] ?? []) as $sn) {
                $cleanSn = trim((string) $sn);
                if ($cleanSn !== '') {
                    $batchSerials[$cleanSn][] = $idx;
                }
            }
        }

        $rows = [];
        $validCount = 0;
        $errorCount = 0;
        $analyzeLocationCache = [];
        $analyzeBranchCache = [];

        foreach ($items as $idx => $item) {
            $errors = [];
            $warnings = [];

            $name = trim((string) ($item['name'] ?? ''));
            $sku = trim((string) ($item['sku'] ?? ''));
            $skuKey = mb_strtoupper($sku);
            $bc = trim((string) ($item['barcode'] ?? ''));
            $bcKey = mb_strtoupper($bc);
            $mode = $item['product_mode'] ?? 'single';
            $tracking = $item['tracking_mode'] ?? 'none';
            $stock = (float) ($item['stock'] ?? 0);
            $serials = array_values(array_filter(array_map('trim', $item['serials'] ?? []), fn ($s) => $s !== ''));
            $autoGenSerials = (bool) ($item['auto_generate_serials'] ?? false);

            if ($name === '') {
                $errors[] = 'Product name is required.';
            }
            if (trim((string) ($item['unit'] ?? '')) === '') {
                $errors[] = 'Unit of measure is required.';
            }
            if ($sku === '') {
                $errors[] = 'SKU is required.';
            } else {
                if (isset($existingSkus[$skuKey])) {
                    $errors[] = "SKU '{$sku}' already exists in catalog.";
                }
                if (count($batchSkus[$skuKey] ?? []) > 1) {
                    $errors[] = "Duplicate SKU '{$sku}' in upload batch.";
                }
            }

            if ($bc !== '') {
                if (isset($existingBarcodes[$bcKey])) {
                    $errors[] = "Barcode '{$bc}' already exists in catalog.";
                }
                if (count($batchBarcodes[$bcKey] ?? []) > 1) {
                    $errors[] = "Duplicate Barcode '{$bc}' in upload batch.";
                }
            }

            if ($item['cost_price'] === null || $item['cost_price'] === '' || (float) $item['cost_price'] < 0) {
                $errors[] = 'Valid cost price (>= 0) is required.';
            }
            if ($item['cash_price'] === null || $item['cash_price'] === '' || (float) $item['cash_price'] < 0) {
                $errors[] = 'Valid cash retail price (>= 0) is required.';
            } elseif (isset($item['cost_price']) && (float) $item['cash_price'] < (float) $item['cost_price']) {
                $warnings[] = 'Cash price is lower than cost price.';
            }

            if ($mode === 'variant') {
                if (! empty($item['parent_product_id'])) {
                    $pid = (int) $item['parent_product_id'];
                    if (! Product::whereKey($pid)->exists()) {
                        $errors[] = 'Selected parent product does not exist.';
                    } elseif (isset($leafVariantProductIds[$pid])) {
                        $errors[] = 'Selected parent product is already a variant SKU.';
                    }
                } elseif (! empty($item['parent_sku'])) {
                    $pSkuKey = mb_strtoupper(trim((string) $item['parent_sku']));
                    if (isset($existingProductIdsBySku[$pSkuKey]) && isset($leafVariantProductIds[$existingProductIdsBySku[$pSkuKey]])) {
                        $errors[] = "Parent SKU '{$item['parent_sku']}' belongs to a variant leaf SKU.";
                    }
                }
            }

            if ($stock > 0) {
                try {
                    $locKey = ($item['location_id'] ?? '') . '|' . ($item['warehouse_id'] ?? '') . '|' . mb_strtoupper(trim((string) ($item['warehouse_code'] ?? '')));
                    if (! isset($analyzeLocationCache[$locKey])) {
                        $analyzeLocationCache[$locKey] = $this->resolveLocation($actor, $item);
                    }
                    $location = $analyzeLocationCache[$locKey];
                    if (! $actor->hasRole('Super Administrator')) {
                        if (! array_key_exists($location->branch_id, $analyzeBranchCache)) {
                            $analyzeBranchCache[$location->branch_id] = $actor->branches()->where('branches.id', $location->branch_id)->exists();
                        }
                        if (! $analyzeBranchCache[$location->branch_id]) {
                            $errors[] = 'No branch access for selected warehouse location.';
                        }
                    }
                } catch (\Throwable $e) {
                    $errors[] = $e->getMessage();
                }

                if ($tracking === 'serial') {
                    if (floor($stock) !== $stock) {
                        $errors[] = 'Serialized stock quantity must be a whole number.';
                    } elseif (count($serials) !== (int) $stock && ! ($autoGenSerials && count($serials) <= (int) $stock)) {
                        $errors[] = 'Supply '.(int) $stock.' unique serials (currently '.count($serials).'), or enable Auto-Generate.';
                    }
                }
            }

            foreach ($serials as $sn) {
                if (isset($existingSerials[$sn])) {
                    $errors[] = "Serial '{$sn}' already exists in inventory.";
                }
                if (count($batchSerials[$sn] ?? []) > 1) {
                    $errors[] = "Duplicate serial '{$sn}' in batch.";
                }
            }

            $status = count($errors) > 0 ? 'error' : 'valid';
            if ($status === 'error') {
                $errorCount++;
            } else {
                $validCount++;
            }

            $rows[] = [
                'index' => $idx,
                'status' => $status,
                'errors' => $errors,
                'warnings' => $warnings,
            ];
        }

        return [
            'valid' => $errorCount === 0,
            'summary' => [
                'total' => count($items),
                'valid_count' => $validCount,
                'error_count' => $errorCount,
            ],
            'rows' => $rows,
        ];
    }

    private function ensureShowroomLocation(InventoryLocation $loc): InventoryLocation
    {
        $wh = $loc->warehouse ?? ($loc->warehouse_id ? Warehouse::find($loc->warehouse_id) : null);
        if ($wh && $wh->isReserveWarehouse()) {
            throw new \RuntimeException("Bulk upload stock must be received into a Showroom first ('{$loc->name}' is a Warehouse). Transfer to Warehouse after approval.");
        }

        return $loc;
    }

    private function resolveLocation($actor, array $item): InventoryLocation
    {
        if (! empty($item['location_id'])) {
            $loc = InventoryLocation::with('warehouse')->where('type', 'warehouse')->find((int) $item['location_id']);
            if (! $loc) {
                throw new \RuntimeException('Selected inventory location is not a valid fixed location.');
            }

            return $this->ensureShowroomLocation($loc);
        }

        if (! empty($item['warehouse_id'])) {
            $loc = InventoryLocation::with('warehouse')->where('type', 'warehouse')
                ->where('warehouse_id', (int) $item['warehouse_id'])
                ->first();
            if ($loc) {
                return $this->ensureShowroomLocation($loc);
            }
        }

        if (! empty($item['warehouse_code'])) {
            $code = trim((string) $item['warehouse_code']);
            $warehouse = Warehouse::whereRaw('UPPER(code) = ?', [mb_strtoupper($code)])
                ->orWhereRaw('UPPER(name) = ?', [mb_strtoupper($code)])
                ->first();
            if ($warehouse) {
                $loc = InventoryLocation::with('warehouse')->where('type', 'warehouse')->where('warehouse_id', $warehouse->id)->first();
                if ($loc) {
                    return $this->ensureShowroomLocation($loc);
                }
            }
            $loc = InventoryLocation::with('warehouse')->where('type', 'warehouse')->whereRaw('UPPER(name) = ?', [mb_strtoupper($code)])->first();
            if ($loc) {
                return $this->ensureShowroomLocation($loc);
            }
            throw new \RuntimeException("Showroom '{$code}' not found.");
        }

        $query = InventoryLocation::with('warehouse')
            ->join('warehouses as w', 'w.id', '=', 'inventory_locations.warehouse_id')
            ->where('inventory_locations.type', 'warehouse')
            ->where('w.active', true)
            ->select('inventory_locations.*');
        if (! $actor->hasRole('Super Administrator')) {
            $query->whereIn('inventory_locations.branch_id', $actor->branches()->select('branches.id'));
        }
        $fallback = (clone $query)
            ->whereIn('w.warehouse_type', ['showroom', 'branch_store'])
            ->orderBy('inventory_locations.id')
            ->first()
            ?? $query->where(function ($q) {
                $q->whereNull('w.warehouse_type')
                    ->orWhereNotIn('w.warehouse_type', ['warehouse', 'central_hub']);
            })->orderBy('inventory_locations.id')->first();

        if (! $fallback) {
            throw new \RuntimeException('No active Showroom location found for your branch.');
        }

        return $this->ensureShowroomLocation($fallback);
    }
}
