<?php

namespace App\Models;

/** Read model; writes belong to the corresponding domain service. */
class PaymentReversal extends AppendOnlyRecord
{
    protected $table = 'payment_reversals';

    protected $guarded = ['*'];

    public $timestamps = false;

    protected $casts = [
    ];
}
