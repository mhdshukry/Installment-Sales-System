<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['roles', 'tax_rates', 'installment_schemes'] as $tableName) {
            if (Schema::hasTable($tableName) && ! Schema::hasColumn($tableName, 'description')) {
                Schema::table($tableName, function (Blueprint $table) {
                    $table->text('description')->nullable();
                });
            }
        }
    }

    public function down(): void
    {
        foreach (['roles', 'tax_rates', 'installment_schemes'] as $tableName) {
            if (Schema::hasTable($tableName) && Schema::hasColumn($tableName, 'description')) {
                Schema::table($tableName, function (Blueprint $table) {
                    $table->dropColumn('description');
                });
            }
        }
    }
};
