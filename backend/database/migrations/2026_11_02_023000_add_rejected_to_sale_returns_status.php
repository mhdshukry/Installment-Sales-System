<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb']) || ! Schema::hasTable('sale_returns')) {
            return;
        }
        DB::statement("ALTER TABLE sale_returns MODIFY COLUMN status ENUM('pending', 'approved', 'rejected') NOT NULL DEFAULT 'pending'");
    }

    public function down(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb']) || ! Schema::hasTable('sale_returns')) {
            return;
        }
        DB::statement("ALTER TABLE sale_returns MODIFY COLUMN status ENUM('pending', 'approved') NOT NULL DEFAULT 'pending'");
    }
};
