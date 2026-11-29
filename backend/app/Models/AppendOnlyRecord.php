<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

abstract class AppendOnlyRecord extends Model
{
    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('Append-only record; post a compensating transaction.'));
        static::deleting(fn () => throw new \LogicException('Append-only record; post a compensating transaction.'));
    }
}
