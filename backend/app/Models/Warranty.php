<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Read model; writes belong to the corresponding domain service. */
class Warranty extends Model
{
    protected $table = 'warranties';

    protected $guarded = ['*'];

    public $timestamps = false;

    protected $casts = [
        'starts_on' => 'date',
        'ends_on' => 'date',
    ];
}
