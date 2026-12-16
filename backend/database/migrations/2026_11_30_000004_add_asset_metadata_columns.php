<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('assets')) {
            return;
        }

        Schema::table('assets', function (Blueprint $table) {
            if (! Schema::hasColumn('assets', 'category')) {
                $table->string('category', 120)->nullable()->after('name');
            }
            if (! Schema::hasColumn('assets', 'serial_number')) {
                $table->string('serial_number', 120)->nullable()->after('category');
            }
            if (! Schema::hasColumn('assets', 'location_detail')) {
                $table->string('location_detail', 255)->nullable()->after('serial_number');
            }
            if (! Schema::hasColumn('assets', 'useful_life_months')) {
                $table->integer('useful_life_months')->nullable()->after('purchase_cost');
            }
            if (! Schema::hasColumn('assets', 'notes')) {
                $table->text('notes')->nullable()->after('useful_life_months');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('assets')) {
            return;
        }

        Schema::table('assets', function (Blueprint $table) {
            $columns = array_values(array_filter(
                ['category', 'serial_number', 'location_detail', 'useful_life_months', 'notes'],
                fn (string $col) => Schema::hasColumn('assets', $col)
            ));

            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });
    }
};
