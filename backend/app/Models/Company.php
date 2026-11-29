<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Company extends Model
{
    protected $fillable = ['name', 'registration_number', 'address', 'phone', 'email', 'tax_number', 'currency', 'timezone'];

    public function branches()
    {
        return $this->hasMany(Branch::class);
    }
}
