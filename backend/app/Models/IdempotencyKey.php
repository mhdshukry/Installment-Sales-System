<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Read model; writes belong to the corresponding domain service. */
class IdempotencyKey extends Model
{
    protected $table = 'idempotency_keys';

    protected $guarded = ['*'];

    public $timestamps = false;

    protected $casts = [
        'response' => 'array',
    ];
}
