<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Read model; writes belong to the corresponding domain service. */
class PreOrderItem extends Model
{
    protected $table = 'pre_order_items';

    protected $guarded = ['*'];

    public $timestamps = false;

    protected $casts = [
        'quantity' => 'decimal:3',
        'unit_price' => 'decimal:2',
        'line_total' => 'decimal:2',
    ];
}
