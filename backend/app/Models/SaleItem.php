<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SaleItem extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['quantity' => 'decimal:3', 'unit_price' => 'decimal:2', 'line_total' => 'decimal:2','discount'=>'decimal:2','tax'=>'decimal:2','pricing_snapshot'=>'array','tracking'=>'array'];

    public function product()
    {
        return $this->belongsTo(Product::class);
    }
}
