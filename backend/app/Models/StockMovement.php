<?php

namespace App\Models;

/** Read model; writes belong to the corresponding domain service. */
class StockMovement extends AppendOnlyRecord
{
    protected $table = 'stock_movements';

    protected $guarded = ['*'];

    public $timestamps = false;

    protected $casts = [
        'quantity' => 'decimal:3',
        'unit_cost' => 'decimal:6',
    ];
}
