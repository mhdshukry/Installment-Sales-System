<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Read model; writes belong to the corresponding domain service. */
class DocumentSequence extends Model
{
    protected $table = 'document_sequences';

    protected $guarded = ['*'];

    public $timestamps = false;

    protected $casts = [
    ];
}
