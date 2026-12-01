<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Branch extends Model
{
    protected $fillable = [
        'company_id',
        'code',
        'name',
        'branch_type',
        'address',
        'phone',
        'email',
        'manager_name',
        'active',
    ];

    protected $casts = ['active' => 'boolean'];

    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    public function users()
    {
        return $this->belongsToMany(User::class);
    }

    public function warehouses()
    {
        return $this->hasMany(Warehouse::class);
    }
}
