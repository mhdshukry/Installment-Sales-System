<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Read model; writes belong to the corresponding domain service. */
class GpsLocation extends Model
{
    protected $table = 'gps_locations';

    protected $guarded = ['*'];

    public $timestamps = false;

    protected $casts = [
        'latitude' => 'decimal:7',
        'longitude' => 'decimal:7',
        'captured_at' => 'datetime',
    ];
}
