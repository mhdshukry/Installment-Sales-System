<?php

namespace App\Models;

use App\Traits\HasFieldPermissions;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;

class Product extends Model
{
    use HasFieldPermissions;

    public function trackingMode(): array { return ['serial_tracked'=>$this->serial_tracked,'batch_tracked'=>$this->batch_tracked]; }
    protected static function booted(): void
    {
        static::updating(function(Product $product){
            if($product->isDirty(['serial_tracked','batch_tracked']) && \Illuminate\Support\Facades\DB::table('stock_movements')->where('product_id',$product->id)->exists()) abort(422,'Tracking mode cannot change after inventory posting.');
            abort_if($product->serial_tracked && $product->batch_tracked,422,'Use one tracking mode per SKU.');
        });
        static::creating(fn(Product $product)=>abort_if($product->serial_tracked && $product->batch_tracked,422,'Use one tracking mode per SKU.'));
    }
    protected $fillable = ['category_id', 'brand_id', 'sku', 'barcode', 'name', 'model_number', 'description', 'unit', 'cost_price', 'cash_price', 'wholesale_price', 'installment_price', 'reorder_level', 'serial_tracked', 'batch_tracked', 'warranty_period', 'tax_rate_id', 'active', 'pos_eligible'];

    protected $casts = ['cost_price' => 'decimal:2', 'cash_price' => 'decimal:2', 'wholesale_price' => 'decimal:2', 'installment_price' => 'decimal:2', 'reorder_level' => 'decimal:3', 'serial_tracked' => 'boolean', 'batch_tracked' => 'boolean', 'active' => 'boolean', 'pos_eligible' => 'boolean'];

    protected $appends = ['category_name', 'brand_name', 'stock', 'installment_price', 'average_cost'];

    protected $hidden = ['cost_price', 'average_cost'];

    public ?float $scopedStock = null;

    public ?string $scopedAverageCost = null;

    public function getCategoryNameAttribute(): ?string
    {
        return $this->category?->name;
    }

    public function getBrandNameAttribute(): ?string
    {
        return $this->brand?->name;
    }

    public function getStockAttribute(): float
    {
        if ($this->scopedStock !== null) {
            return $this->scopedStock;
        }

        $sum = \Illuminate\Support\Facades\DB::table('stock_balances')
            ->where('product_id', $this->id)
            ->sum('quantity');

        return (float) $sum;
    }

    public function getAverageCostAttribute(): string
    {
        if ($this->scopedAverageCost !== null) {
            return $this->scopedAverageCost;
        }

        $balances = \Illuminate\Support\Facades\DB::table('stock_balances')
            ->where('product_id', $this->id)
            ->where('quantity', '>', 0)
            ->get(['quantity', 'average_cost']);

        $totalQty = 0.0;
        $totalVal = 0.0;
        foreach ($balances as $row) {
            $q = (float) $row->quantity;
            $c = (float) $row->average_cost;
            if ($q > 0) {
                $totalQty += $q;
                $totalVal += $q * $c;
            }
        }

        if ($totalQty > 0) {
            return number_format($totalVal / $totalQty, 2, '.', '');
        }

        return number_format((float) ($this->cost_price ?? 0), 2, '.', '');
    }

    public function getInstallmentPriceAttribute($value = null): string
    {
        if ($value !== null && (float) $value > 0) {
            return (string) number_format((float) $value, 2, '.', '');
        }

        return (string) number_format((float) $this->cash_price * 1.15, 2, '.', '');
    }

    public function category()
    {
        return $this->belongsTo(Category::class);
    }

    public function brand()
    {
        return $this->belongsTo(Brand::class);
    }

    public function taxRate()
    {
        return $this->belongsTo(TaxRate::class, 'tax_rate_id');
    }

    public function variants()
    {
        return $this->hasMany(ProductVariant::class, 'parent_product_id');
    }

    public function variantRecord()
    {
        return $this->hasOne(ProductVariant::class, 'product_id');
    }

    public function stockBalances()
    {
        return $this->hasMany(StockBalance::class);
    }

    public function serials()
    {
        return $this->hasMany(ProductSerial::class);
    }

    public function availableSerials()
    {
        return $this->hasMany(ProductSerial::class)->where('status', 'available');
    }

    public function soldSerials()
    {
        return $this->hasMany(ProductSerial::class)->where('status', 'sold');
    }

    public function installmentContracts()
    {
        return $this->hasManyThrough(
            InstallmentAccount::class,
            SaleItem::class,
            'product_id', // Foreign key on sale_items table
            'sale_id',    // Foreign key on installment_accounts table
            'id',         // Local key on products table
            'id'          // Local key on sale_items table
        )->whereHas('sale', function ($q) {
            $q->where('status', 'posted');
        });
    }
}
