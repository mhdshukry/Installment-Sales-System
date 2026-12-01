<?php

namespace App\Models;

/** Read model; writes belong to the corresponding domain service. */
class ReceivableLedgerEntry extends AppendOnlyRecord
{
    protected $table = 'receivable_ledger';

    protected $guarded = ['*'];

    public $timestamps = false;

    protected $casts = [
        'debit' => 'decimal:2',
        'credit' => 'decimal:2',
    ];
}
