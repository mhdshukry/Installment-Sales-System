<?php

namespace App\Models;

use App\Traits\HasFieldPermissions;
use Illuminate\Database\Eloquent\Model;

class Customer extends Model
{
    use HasFieldPermissions;

    protected $fillable = ['branch_id', 'code', 'name', 'phone', 'secondary_phone', 'email', 'address', 'identity_number', 'blocked', 'active', 'sms_consent', 'date_of_birth', 'birthday_sms_consent', 'employer', 'designation', 'employment_type', 'monthly_income', 'credit_limit', 'credit_score', 'guarantor_name', 'guarantor_nic', 'guarantor_phone', 'guarantor_relation', 'guarantor_address', 'notes'];

    protected $hidden = ['identity_number', 'guarantor_nic', 'monthly_income', 'credit_limit', 'credit_score'];

    protected $casts = ['blocked' => 'boolean', 'active' => 'boolean', 'sms_consent' => 'boolean', 'birthday_sms_consent' => 'boolean', 'date_of_birth' => 'date:Y-m-d'];

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function installmentAccounts()
    {
        return $this->hasMany(InstallmentAccount::class);
    }
}
