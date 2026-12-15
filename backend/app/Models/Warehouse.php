<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Warehouse extends Model
{
    public const TYPE_SHOWROOM = 'showroom';
    public const TYPE_WAREHOUSE = 'warehouse';

    protected $fillable = ['branch_id', 'code', 'name', 'warehouse_type', 'address', 'manager', 'phone', 'email', 'bin_capacity', 'operating_hours', 'security_type', 'active'];

    protected $casts = ['active' => 'boolean'];

    public function facilityRole(): string
    {
        if (in_array($this->warehouse_type, [self::TYPE_WAREHOUSE, 'central_hub'], true)) {
            return 'warehouse';
        }
        if (in_array($this->warehouse_type, [self::TYPE_SHOWROOM, 'branch_store'], true)) {
            return 'showroom';
        }
        if (str_contains(strtolower((string) $this->name), 'showroom')) {
            return 'showroom';
        }
        if (self::where('branch_id', $this->branch_id)->whereIn('warehouse_type', [self::TYPE_SHOWROOM, 'branch_store'])->exists()) {
            return 'warehouse';
        }

        return 'showroom';
    }

    public function isReserveWarehouse(): bool
    {
        return $this->facilityRole() === 'warehouse';
    }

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
