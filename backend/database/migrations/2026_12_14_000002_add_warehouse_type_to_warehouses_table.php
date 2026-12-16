<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('warehouses') && ! Schema::hasColumn('warehouses', 'warehouse_type')) {
            Schema::table('warehouses', function (Blueprint $table) {
                $table->string('warehouse_type', 40)->nullable()->after('name');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('warehouses') && Schema::hasColumn('warehouses', 'warehouse_type')) {
            Schema::table('warehouses', function (Blueprint $table) {
                $table->dropColumn('warehouse_type');
            });
        }
    }
};
