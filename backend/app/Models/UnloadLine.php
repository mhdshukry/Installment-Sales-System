<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Read model; writes belong to the corresponding domain service. */
class UnloadLine extends Model
{
    protected $table = 'unload_lines';

    protected $guarded = ['*'];

    public $timestamps = false;

    protected $casts = [
        'expected' => 'decimal:3',
        'counted' => 'decimal:3',
        'damaged' => 'decimal:3',
    ];
}
