<?php

namespace App\Models;

/** Read model; writes belong to the corresponding domain service. */
class Refund extends AppendOnlyRecord
{
    protected $table = 'refunds';

    protected $guarded = ['*'];

    public $timestamps = false;

    protected $casts = [
        'amount' => 'decimal:2',
    ];
}
