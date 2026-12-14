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
            Schema::table('promotions', function (Blueprint $table) {
                if (! Schema::hasColumn('promotions', 'name')) $table->string('name', 255)->default('Promotional Offer');
                if (! Schema::hasColumn('promotions', 'type')) $table->string('type', 40)->default('product_discount');
                if (! Schema::hasColumn('promotions', 'description')) $table->text('description')->nullable();
                if (! Schema::hasColumn('promotions', 'category_id')) $table->unsignedBigInteger('category_id')->nullable();
                if (! Schema::hasColumn('promotions', 'min_quantity')) $table->decimal('min_quantity', 12, 3)->default(1);
                if (! Schema::hasColumn('promotions', 'min_order_amount')) $table->decimal('min_order_amount', 18, 2)->default(0);
                if (! Schema::hasColumn('promotions', 'discount_amount')) $table->decimal('discount_amount', 18, 2)->default(0);
                if (! Schema::hasColumn('promotions', 'free_product_id')) $table->unsignedBigInteger('free_product_id')->nullable();
                if (! Schema::hasColumn('promotions', 'free_quantity')) $table->decimal('free_quantity', 12, 3)->default(0);
                if (! Schema::hasColumn('promotions', 'buy_product_id')) $table->unsignedBigInteger('buy_product_id')->nullable();
                if (! Schema::hasColumn('promotions', 'buy_quantity')) $table->decimal('buy_quantity', 12, 3)->default(1);
                if (! Schema::hasColumn('promotions', 'get_product_id')) $table->unsignedBigInteger('get_product_id')->nullable();
                if (! Schema::hasColumn('promotions', 'get_quantity')) $table->decimal('get_quantity', 12, 3)->default(1);
                if (! Schema::hasColumn('promotions', 'get_discount_percent')) $table->decimal('get_discount_percent', 7, 4)->default(100);
                if (! Schema::hasColumn('promotions', 'customer_group')) $table->string('customer_group', 30)->default('all');
                if (! Schema::hasColumn('promotions', 'usage_limit')) $table->unsignedInteger('usage_limit')->nullable();
                if (! Schema::hasColumn('promotions', 'usage_count')) $table->unsignedInteger('usage_count')->default(0);
            });
            return;
        }

        if (Schema::hasColumn('promotions', 'name')) {
            return;
        }

        // First drop old foreign key so product_id can become nullable
        Schema::table('promotions', function (Blueprint $table) {
            $table->dropForeign('promotions_product_id_foreign');
        });

        // Use direct DB statement for column modify to ensure full cross-version compatibility
        DB::statement('ALTER TABLE promotions MODIFY product_id BIGINT UNSIGNED NULL');

        Schema::table('promotions', function (Blueprint $table) {
            $table->foreign('product_id')->references('id')->on('products')->nullOnDelete();

            $table->string('name', 255)->default('Promotional Offer')->after('code');
            $table->string('type', 40)->default('product_discount')->after('name');
            $table->text('description')->nullable()->after('type');

            $table->foreignId('category_id')->nullable()->after('product_id')->constrained()->nullOnDelete();
            $table->decimal('min_quantity', 12, 3)->default(1)->after('category_id');
            $table->decimal('min_order_amount', 18, 2)->default(0)->after('min_quantity');

            $table->decimal('discount_amount', 18, 2)->default(0)->after('discount_percent');

            // Free issue
            $table->foreignId('free_product_id')->nullable()->after('discount_amount')->constrained('products')->nullOnDelete();
            $table->decimal('free_quantity', 12, 3)->default(0)->after('free_product_id');

            // BXGY (Buy X Get Y)
            $table->foreignId('buy_product_id')->nullable()->after('free_quantity')->constrained('products')->nullOnDelete();
            $table->decimal('buy_quantity', 12, 3)->default(1)->after('buy_product_id');
            $table->foreignId('get_product_id')->nullable()->after('buy_quantity')->constrained('products')->nullOnDelete();
            $table->decimal('get_quantity', 12, 3)->default(1)->after('get_product_id');
            $table->decimal('get_discount_percent', 7, 4)->default(100)->after('get_quantity');

            // Settings
            $table->string('customer_group', 30)->default('all')->after('get_discount_percent');
            $table->unsignedInteger('usage_limit')->nullable()->after('customer_group');
            $table->unsignedInteger('usage_count')->default(0)->after('usage_limit');
        });
    }

    public function down(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'])) {
            return;
        }
        Schema::table('promotions', function (Blueprint $table) {
            $table->dropForeign(['category_id']);
            $table->dropForeign(['free_product_id']);
            $table->dropForeign(['buy_product_id']);
            $table->dropForeign(['get_product_id']);
            $table->dropColumn([
                'name',
                'type',
                'description',
                'category_id',
                'min_quantity',
                'min_order_amount',
                'discount_amount',
                'free_product_id',
                'free_quantity',
                'buy_product_id',
                'buy_quantity',
                'get_product_id',
                'get_quantity',
                'get_discount_percent',
                'customer_group',
                'usage_limit',
                'usage_count',
            ]);
        });
    }
};
