<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class InventoryLocation extends Model
{
    protected $fillable = ['branch_id', 'warehouse_id', 'vehicle_id', 'name', 'type'];

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function vehicle()
    {
        return $this->belongsTo(Vehicle::class);
    }

    public function balances()
    {
        return $this->hasMany(StockBalance::class);
    }

    public function facilityRole(): string
    {
        if ($this->type === 'vehicle') {
            return 'vehicle';
        }

        return $this->warehouse ? $this->warehouse->facilityRole() : 'showroom';
    }
}
