<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Warehouse extends Model
{
    protected $fillable = ['branch_id', 'code', 'name', 'warehouse_type', 'address', 'manager', 'phone', 'email', 'bin_capacity', 'operating_hours', 'security_type', 'active'];

    protected $casts = ['active' => 'boolean'];

    protected static function booted()
    {
        static::created(function ($warehouse) {
            InventoryLocation::firstOrCreate(
                ['warehouse_id' => $warehouse->id],
                ['branch_id' => $warehouse->branch_id, 'name' => $warehouse->name, 'type' => 'warehouse']
            );
        });

        static::updated(function ($warehouse) {
            InventoryLocation::where('warehouse_id', $warehouse->id)->update([
                'branch_id' => $warehouse->branch_id,
                'name' => $warehouse->name,
            ]);
        });
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function location()
    {
        return $this->hasOne(InventoryLocation::class);
    }
}
