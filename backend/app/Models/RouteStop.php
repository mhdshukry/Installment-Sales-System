<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Read model; writes belong to the corresponding domain service. */
class RouteStop extends Model
{
    protected $table = 'route_stops';

    protected $guarded = ['*'];

    public $timestamps = false;

    protected $casts = [
    ];
}
