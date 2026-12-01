<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Trip extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['scheduled_date' => 'date:Y-m-d', 'started_at' => 'datetime', 'ended_at' => 'datetime'];

    public function vehicle()
    {
        return $this->belongsTo(Vehicle::class);
    }

    public function activeVehicle()
    {
        return $this->belongsTo(Vehicle::class, 'active_vehicle_id');
    }

    public function route()
    {
        return $this->belongsTo(DeliveryRoute::class, 'route_id');
    }

    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function staff()
    {
        return $this->belongsToMany(User::class, 'trip_staff');
    }

    public function manifest()
    {
        return $this->hasMany(ManifestLine::class);
    }

    public function sales()
    {
        return $this->hasMany(Sale::class);
    }
}
