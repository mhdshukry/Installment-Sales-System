<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Vehicle extends Model
{
    protected $fillable = ['branch_id', 'registration_number', 'make', 'model', 'type', 'capacity_kg', 'mileage', 'chassis_number', 'insurance_expiry', 'licence_expiry', 'active'];

    protected $casts = ['insurance_expiry' => 'date', 'licence_expiry' => 'date', 'active' => 'boolean', 'capacity_kg' => 'integer', 'mileage' => 'integer'];

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function location()
    {
        return $this->hasOne(InventoryLocation::class);
    }

    public function trips()
    {
        return $this->hasMany(Trip::class);
    }

    public function activeTrip()
    {
        return $this->hasOne(Trip::class, 'active_vehicle_id');
    }

    public function maintenanceLogs()
    {
        return $this->hasMany(VehicleMaintenanceLog::class)->latest('service_date');
    }
}
