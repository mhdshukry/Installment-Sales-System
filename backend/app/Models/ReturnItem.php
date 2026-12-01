<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Read model; writes belong to the corresponding domain service. */
class ReturnItem extends Model
{
    protected $table = 'return_items';

    protected $guarded = ['*'];

    public $timestamps = false;

    protected $casts = [
        'quantity' => 'decimal:3',
        'refund_amount' => 'decimal:2',
    ];
}
