<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Read model; writes belong to the corresponding domain service. */
class Asset extends Model
{
    protected $table = 'assets';

    protected $guarded = ['*'];

    public $timestamps = false;

    protected $casts = [
        'purchase_cost' => 'decimal:2',
        'purchased_on' => 'date',
    ];
}
