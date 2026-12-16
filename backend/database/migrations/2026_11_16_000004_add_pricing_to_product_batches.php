<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('product_batches', function (Blueprint $table) {
            $table->decimal('cost_price', 18, 2)->nullable()->after('expires_on');
            $table->decimal('cash_price', 18, 2)->nullable()->after('cost_price');
            $table->decimal('wholesale_price', 18, 2)->nullable()->after('cash_price');
            $table->decimal('installment_price', 18, 2)->nullable()->after('wholesale_price');
            $table->text('notes')->nullable()->after('installment_price');
        });
    }

    public function down(): void
    {
        Schema::table('product_batches', function (Blueprint $table) {
            $table->dropColumn([
                'cost_price',
                'cash_price',
                'wholesale_price',
                'installment_price',
                'notes',
            ]);
        });
    }
};
