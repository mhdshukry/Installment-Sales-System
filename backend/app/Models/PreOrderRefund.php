<?php

namespace App\Models;

/** Read model; writes belong to the corresponding domain service. */
class PreOrderRefund extends AppendOnlyRecord
{
    protected $table = 'pre_order_refunds';

    protected $guarded = ['*'];

    public $timestamps = false;

    protected $casts = [
        'amount' => 'decimal:2',
    ];
}
