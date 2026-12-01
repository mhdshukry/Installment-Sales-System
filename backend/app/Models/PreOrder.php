<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Read model; writes belong to the corresponding domain service. */
class PreOrder extends Model
{
    protected $table = 'pre_orders';

    protected $guarded = ['*'];

    public $timestamps = false;

    protected $casts = [
        'total' => 'decimal:2',
        'expected_on' => 'date',
    ];
}
