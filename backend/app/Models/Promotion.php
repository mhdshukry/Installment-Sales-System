<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Promotion extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'active' => 'boolean',
        'discount_percent' => 'decimal:4',
        'discount_amount' => 'decimal:2',
        'min_order_amount' => 'decimal:2',
        'min_quantity' => 'decimal:3',
        'free_quantity' => 'decimal:3',
        'buy_quantity' => 'decimal:3',
        'get_quantity' => 'decimal:3',
        'get_discount_percent' => 'decimal:4',
        'usage_limit' => 'integer',
        'usage_count' => 'integer',
        'starts_on' => 'date:Y-m-d',
        'ends_on' => 'date:Y-m-d',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'category_id');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'branch_id');
    }

    public function freeProduct(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'free_product_id');
    }

    public function buyProduct(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'buy_product_id');
    }

    public function getProduct(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'get_product_id');
    }
}
