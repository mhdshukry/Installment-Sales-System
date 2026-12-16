<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $warehouses = DB::table('warehouses')->get();

        foreach ($warehouses as $w) {
            $name = trim((string) $w->name);
            $newName = $name;

            if (preg_match('/\s+Showroom\s+Store$/i', $newName)) {
                $newName = preg_replace('/\s+Showroom\s+Store$/i', ' Showroom', $newName);
            } elseif (preg_match('/\s+Branch\s+Store$/i', $newName)) {
                $newName = preg_replace('/\s+Branch\s+Store$/i', ' Showroom', $newName);
            } elseif ($w->warehouse_type === 'showroom' && preg_match('/\s+Store$/i', $newName)) {
                $newName = preg_replace('/\s+Store$/i', '', $newName);
            }

            if (strcasecmp($newName, 'Middeniya Central Warehouse') === 0) {
                $newName = 'Middeniya Warehouse';
            }

            $newName = trim((string) $newName);
            if ($newName !== '' && $newName !== $name) {
                DB::table('warehouses')->where('id', $w->id)->update(['name' => $newName]);
                DB::table('inventory_locations')->where('warehouse_id', $w->id)->update(['name' => $newName]);
            }
        }
    }

    public function down(): void
    {
        // Name normalization only; safe no-op on rollback.
    }
};
