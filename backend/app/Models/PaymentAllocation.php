<?php

namespace App\Models;

/** Read model; writes belong to the corresponding domain service. */
class PaymentAllocation extends AppendOnlyRecord
{
    protected $table = 'payment_allocations';

    protected $guarded = ['*'];

    public $timestamps = false;

    protected $casts = [
        'principal' => 'decimal:2',
        'interest' => 'decimal:2',
    ];
}
