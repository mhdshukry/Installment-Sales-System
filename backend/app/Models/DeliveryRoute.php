<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DeliveryRoute extends Model
{
    protected $table = 'routes';

    protected $fillable = ['branch_id', 'code', 'name', 'active', 'planning'];

    protected $casts = ['active' => 'boolean', 'planning' => 'array'];

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }
}
