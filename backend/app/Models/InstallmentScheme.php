<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class InstallmentScheme extends Model
{
    protected $fillable = ['name', 'active', 'description'];

    protected $casts = ['active' => 'boolean'];

    public function versions()
    {
        return $this->hasMany(InstallmentSchemeVersion::class);
    }
}
