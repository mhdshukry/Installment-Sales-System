<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class InstallmentAccount extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['terms' => 'array', 'principal' => 'decimal:2', 'interest' => 'decimal:2', 'deposit' => 'decimal:2'];

    public function schedules()
    {
        return $this->hasMany(InstallmentSchedule::class);
    }

    public function payments()
    {
        return $this->hasMany(InstallmentPayment::class);
    }

    public function guarantors()
    {
        return $this->belongsToMany(Guarantor::class, 'installment_account_guarantor');
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function schemeVersion()
    {
        return $this->belongsTo(InstallmentSchemeVersion::class, 'installment_scheme_version_id');
    }

    public function sale()
    {
        return $this->belongsTo(Sale::class);
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }
}
