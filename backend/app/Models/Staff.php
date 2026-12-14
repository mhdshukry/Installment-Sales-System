<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Staff extends Model
{
    protected $table = 'staff';

    protected $fillable = [
        'branch_id',
        'user_id',
        'vehicle_id',
        'assigned_vehicle',
        'code',
        'name',
        'designation',
        'phone',
        'email',
        'monthly_sales_target',
        'identity_number',
        'joined_date',
        'address',
        'notes',
        'active',
    ];

    protected $casts = [
        'active' => 'boolean',
        'monthly_sales_target' => 'decimal:2',
    ];

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function vehicle()
    {
        return $this->belongsTo(Vehicle::class);
    }
}
