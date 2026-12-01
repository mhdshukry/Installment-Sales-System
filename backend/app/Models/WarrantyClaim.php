<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Read model; writes belong to the corresponding domain service. */
class WarrantyClaim extends Model
{
    protected $table = 'warranty_claims';

    protected $guarded = ['*'];

    public $timestamps = false;

    protected $casts = [
    ];
}
