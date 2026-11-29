<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CustomerDocument extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['path', 'sha256'];

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }
}
