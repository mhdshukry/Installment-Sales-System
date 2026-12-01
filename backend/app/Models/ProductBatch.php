<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ProductBatch extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'expires_on' => 'date',
        'cost_price' => 'decimal:2',
        'cash_price' => 'decimal:2',
        'wholesale_price' => 'decimal:2',
        'installment_price' => 'decimal:2',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function balances(): HasMany
    {
        return $this->hasMany(BatchBalance::class);
    }
}
