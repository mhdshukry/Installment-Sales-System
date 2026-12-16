<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vehicles', function (Blueprint $table) {
            if (! Schema::hasColumn('vehicles', 'type')) {
                $table->string('type', 40)->nullable()->after('model');
            }
            if (! Schema::hasColumn('vehicles', 'capacity_kg')) {
                $table->unsignedInteger('capacity_kg')->nullable()->after('type');
            }
            if (! Schema::hasColumn('vehicles', 'mileage')) {
                $table->unsignedBigInteger('mileage')->default(0)->after('capacity_kg');
            }
        });
    }

    public function down(): void
    {
        Schema::table('vehicles', function (Blueprint $table) {
            $cols = array_filter(['type', 'capacity_kg'], fn ($c) => Schema::hasColumn('vehicles', $c));
            if ($cols !== []) {
                $table->dropColumn($cols);
            }
        });
    }
};
