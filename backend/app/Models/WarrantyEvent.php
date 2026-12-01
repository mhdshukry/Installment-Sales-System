<?php

namespace App\Models;

/** Read model; writes belong to the corresponding domain service. */
class WarrantyEvent extends AppendOnlyRecord
{
    protected $table = 'warranty_events';

    protected $guarded = ['*'];

    public $timestamps = false;

    protected $casts = [
    ];
}
