<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class InstallmentPayment extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected $casts = ['amount' => 'decimal:2'];

    public function account()
    {
        return $this->belongsTo(InstallmentAccount::class, 'installment_account_id');
    }

    public function actor()
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    public function reversal()
    {
        return $this->hasOne(PaymentReversal::class, 'installment_payment_id');
    }
}
