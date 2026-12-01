<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Read model; writes belong to the corresponding domain service. */
class StockAdjustmentRequest extends Model
{
    protected $table = 'stock_adjustment_requests';

    protected $guarded = ['*'];

    public $timestamps = false;

    protected $casts = [
        'payload' => 'array',
    ];
}
