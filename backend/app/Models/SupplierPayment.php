<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Read model; writes belong to the corresponding domain service. */
class SupplierPayment extends Model
{
    protected $table = 'supplier_payments';

    protected $guarded = ['*'];

    public $timestamps = false;

    protected $casts = [
        'amount' => 'decimal:2',
    ];
}
