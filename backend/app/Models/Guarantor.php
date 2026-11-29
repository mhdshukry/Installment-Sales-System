<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Guarantor extends Model
{
    protected $fillable = [
        'branch_id',
        'name',
        'identity_number',
        'phone',
        'address',
        'employer_name',
        'occupation',
        'monthly_income',
        'relationship',
        'notes',
        'active',
    ];

    protected $casts = [
        'active' => 'boolean',
        'monthly_income' => 'decimal:2',
    ];

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }
}
