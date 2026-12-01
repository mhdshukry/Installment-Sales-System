<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class VehicleMaintenanceLog extends Model
{
    protected $fillable = [
        'vehicle_id',
        'branch_id',
        'created_by',
        'service_date',
        'odometer_km',
        'service_type',
        'workshop_name',
        'technician_name',
        'cost_lkr',
        'invoice_ref',
        'notes',
    ];

    protected $casts = [
        'service_date' => 'date',
        'odometer_km' => 'integer',
        'cost_lkr' => 'float',
    ];

    public function vehicle()
    {
        return $this->belongsTo(Vehicle::class);
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}

