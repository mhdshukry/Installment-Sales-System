<?php

namespace App\Models;

/** Read model; writes belong to the corresponding domain service. */
class AssetEvent extends AppendOnlyRecord
{
    protected $table = 'asset_events';

    protected $guarded = ['*'];

    public $timestamps = false;

    protected $casts = [
    ];
}
