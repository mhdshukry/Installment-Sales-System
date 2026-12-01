<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Read model; writes belong to the corresponding domain service. */
class Quotation extends Model
{
    protected $table = 'quotations';

    protected $guarded = ['*'];

    public $timestamps = false;

    protected $casts = [
        'total' => 'decimal:2',
        'valid_until' => 'date',
    ];
}
