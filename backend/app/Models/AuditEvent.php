<?php

namespace App\Models;

/** Read model; writes belong to the corresponding domain service. */
class AuditEvent extends AppendOnlyRecord
{
    protected $table = 'audit_events';

    protected $guarded = ['*'];

    public $timestamps = false;

    protected $casts = [
        'changes' => 'array',
    ];
}
