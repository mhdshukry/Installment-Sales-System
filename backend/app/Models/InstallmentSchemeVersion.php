<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class InstallmentSchemeVersion extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected $casts = ['period_interest_rate' => 'decimal:4', 'minimum_deposit_percent' => 'decimal:4'];

    public function scheme()
    {
        return $this->belongsTo(InstallmentScheme::class, 'installment_scheme_id');
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('Scheme versions are immutable.'));
        static::deleting(fn () => throw new \LogicException('Scheme versions are immutable.'));
    }
}
