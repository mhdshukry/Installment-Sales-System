<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Read model; writes belong to the corresponding domain service. */
class SmsTemplate extends Model
{
    protected $table = 'sms_templates';

    protected $guarded = ['*'];

    public $timestamps = false;

    protected $casts = [
        'active' => 'boolean',
    ];
}
