<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('products', 'wholesale_price')) {
            Schema::table('products', function (Blueprint $t) {
                $t->decimal('wholesale_price', 18, 2)->nullable()->after('cost_price');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('products', 'wholesale_price')) {
            Schema::table('products', function (Blueprint $t) {
                $t->dropColumn('wholesale_price');
            });
        }
    }
};

