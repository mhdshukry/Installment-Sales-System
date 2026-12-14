<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            return;
        }
        if (Schema::hasTable('inventory_locations')) {
            if (! Schema::hasIndex('inventory_locations', 'inventory_locations_warehouse_id_lookup')) {
                Schema::table('inventory_locations', function (Blueprint $table) {
                    $table->index('warehouse_id', 'inventory_locations_warehouse_id_lookup');
                });
            }
            if (Schema::hasIndex('inventory_locations', 'inventory_locations_warehouse_id_unique')) {
                Schema::table('inventory_locations', function (Blueprint $table) {
                    $table->dropUnique(['warehouse_id']);
                });
            }
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            return;
        }
        if (Schema::hasTable('inventory_locations')) {
            Schema::table('inventory_locations', function (Blueprint $table) {
                $table->unique('warehouse_id');
                $table->dropIndex('inventory_locations_warehouse_id_lookup');
            });
        }
    }
};
