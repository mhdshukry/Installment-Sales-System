<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchases', function (Blueprint $table) {
            if (! Schema::hasColumn('purchases', 'order_date')) {
                $table->date('order_date')->nullable()->after('supplier_invoice');
            }
            if (! Schema::hasColumn('purchases', 'payment_terms')) {
                $table->string('payment_terms', 100)->nullable()->after('expected_on');
            }
            if (! Schema::hasColumn('purchases', 'shipping_method')) {
                $table->string('shipping_method', 100)->nullable()->after('payment_terms');
            }
            if (! Schema::hasColumn('purchases', 'priority')) {
                $table->string('priority', 20)->default('standard')->after('shipping_method');
            }
            if (! Schema::hasColumn('purchases', 'discount_total')) {
                $table->decimal('discount_total', 18, 2)->default(0)->after('total');
            }
            if (! Schema::hasColumn('purchases', 'shipping_fee')) {
                $table->decimal('shipping_fee', 18, 2)->default(0)->after('discount_total');
            }
            if (! Schema::hasColumn('purchases', 'vat_rate')) {
                $table->decimal('vat_rate', 5, 2)->default(0)->after('shipping_fee');
            }
            if (! Schema::hasColumn('purchases', 'tax_total')) {
                $table->decimal('tax_total', 18, 2)->default(0)->after('vat_rate');
            }
            if (! Schema::hasColumn('purchases', 'terms_conditions')) {
                $table->text('terms_conditions')->nullable()->after('notes');
            }
        });

        Schema::table('purchase_items', function (Blueprint $table) {
            if (! Schema::hasColumn('purchase_items', 'discount_percent')) {
                $table->decimal('discount_percent', 5, 2)->default(0)->after('unit_cost');
            }
        });

        // Remove restrictive view if unneeded — keep view untouched, column additions are purely additive.
        if (Schema::hasTable('purchases')) {
            DB::table('purchases')->whereNull('discount_total')->update(['discount_total' => 0]);
        }
    }

    public function down(): void
    {
        Schema::table('purchase_items', function (Blueprint $table) {
            if (Schema::hasColumn('purchase_items', 'discount_percent')) {
                $table->dropColumn('discount_percent');
            }
        });

        Schema::table('purchases', function (Blueprint $table) {
            $cols = array_filter([
                'order_date', 'payment_terms', 'shipping_method', 'priority',
                'discount_total', 'shipping_fee', 'vat_rate', 'tax_total', 'terms_conditions',
            ], fn ($c) => Schema::hasColumn('purchases', $c));
            if ($cols !== []) {
                $table->dropColumn($cols);
            }
        });
    }
};
