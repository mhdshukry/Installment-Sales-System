<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Read model; writes belong to the corresponding domain service. */
class SaleReturn extends Model
{
    protected $table = 'sale_returns';

    protected $guarded = ['*'];

    public $timestamps = false;

    protected $casts = [
        'refund_total' => 'decimal:2',
    ];
}
