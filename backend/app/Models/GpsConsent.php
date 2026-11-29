<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Read model; writes belong to the corresponding domain service. */
class GpsConsent extends Model
{
    protected $table = 'gps_consents';

    protected $guarded = ['*'];

    public $timestamps = false;

    protected $casts = [
        'consented_at' => 'datetime',
        'revoked_at' => 'datetime',
    ];
}
