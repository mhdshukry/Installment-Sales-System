<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StockBalance extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['quantity' => 'decimal:3', 'reserved' => 'decimal:3', 'quarantined' => 'decimal:3', 'average_cost' => 'decimal:6'];

    public function product()
    {
        return $this->belongsTo(Product::class);
    }
}
