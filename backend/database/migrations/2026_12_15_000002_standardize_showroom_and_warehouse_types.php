<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('warehouses') || ! Schema::hasTable('branches')) {
            return;
        }

        // 1. Classify existing null-type warehouses deterministically
        $warehouses = DB::table('warehouses')->get();
        foreach ($warehouses as $w) {
            if (! empty($w->warehouse_type)) {
                continue;
            }
            $lower = strtolower((string) $w->name);
            if (str_contains($lower, 'showroom')) {
                DB::table('warehouses')->where('id', $w->id)->update(['warehouse_type' => 'showroom']);
            } elseif (str_contains($lower, 'central') || str_contains($lower, 'warehouse') || str_contains($lower, 'depot')) {
                DB::table('warehouses')->where('id', $w->id)->update(['warehouse_type' => 'warehouse']);
            } else {
                DB::table('warehouses')->where('id', $w->id)->update(['warehouse_type' => 'showroom']);
            }
        }

        // 2. Ensure every Head Office branch has BOTH a Showroom and a Warehouse
        $headOffices = DB::table('branches')->where('branch_type', 'head_office')->get();
        foreach ($headOffices as $ho) {
            $hasShowroom = DB::table('warehouses')
                ->where('branch_id', $ho->id)
                ->whereIn('warehouse_type', ['showroom', 'branch_store'])
                ->exists();

            if (! $hasShowroom) {
                $baseCode = preg_replace('/[^A-Za-z0-9\-]/', '', strtoupper((string) ($ho->code ?: 'HO')));
                $shwCode = 'SHW-' . $baseCode;
                if (DB::table('warehouses')->where('code', $shwCode)->exists()) {
                    $shwCode .= '-' . $ho->id;
                }
                $baseName = trim(preg_replace('/\s*\(head office\)\s*/i', '', (string) $ho->name));
                $shwName = ($baseName !== '' ? $baseName : 'Head Office') . ' Showroom';

                $whId = DB::table('warehouses')->insertGetId([
                    'branch_id' => $ho->id,
                    'code' => $shwCode,
                    'name' => $shwName,
                    'warehouse_type' => 'showroom',
                    'address' => $ho->address,
                    'phone' => $ho->phone,
                    'email' => $ho->email,
                    'active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                DB::table('inventory_locations')->insert([
                    'branch_id' => $ho->id,
                    'warehouse_id' => $whId,
                    'vehicle_id' => null,
                    'name' => $shwName,
                    'type' => 'warehouse',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            $hasWarehouse = DB::table('warehouses')
                ->where('branch_id', $ho->id)
                ->whereIn('warehouse_type', ['warehouse', 'central_hub'])
                ->exists();

            if (! $hasWarehouse) {
                $baseCode = preg_replace('/[^A-Za-z0-9\-]/', '', strtoupper((string) ($ho->code ?: 'HO')));
                $whCode = 'WH-' . $baseCode;
                if (DB::table('warehouses')->where('code', $whCode)->exists()) {
                    $whCode .= '-' . $ho->id;
                }
                $baseName = trim(preg_replace('/\s*\(head office\)\s*/i', '', (string) $ho->name));
                $whName = ($baseName !== '' ? $baseName : 'Head Office') . ' Warehouse';

                $whId = DB::table('warehouses')->insertGetId([
                    'branch_id' => $ho->id,
                    'code' => $whCode,
                    'name' => $whName,
                    'warehouse_type' => 'warehouse',
                    'address' => $ho->address,
                    'phone' => $ho->phone,
                    'email' => $ho->email,
                    'active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                DB::table('inventory_locations')->insert([
                    'branch_id' => $ho->id,
                    'warehouse_id' => $whId,
                    'vehicle_id' => null,
                    'name' => $whName,
                    'type' => 'warehouse',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        // Non-destructive metadata standardization migration
    }
};
