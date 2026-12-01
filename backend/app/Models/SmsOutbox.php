<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Read model; writes belong to the corresponding domain service. */
class SmsOutbox extends Model
{
    protected $table = 'sms_outbox';

    protected $guarded = ['*'];

    public $timestamps = false;

    protected $casts = [
        'payload' => 'array',
        'sent_at' => 'datetime',
    ];
}
