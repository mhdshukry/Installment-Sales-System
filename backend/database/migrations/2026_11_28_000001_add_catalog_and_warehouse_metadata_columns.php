<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $t) {
            if (! Schema::hasColumn('products', 'installment_price')) {
                $t->decimal('installment_price', 18, 2)->nullable()->after('cash_price');
            }
            if (! Schema::hasColumn('products', 'model_number')) {
                $t->string('model_number', 120)->nullable()->after('name');
            }
            if (! Schema::hasColumn('products', 'description')) {
                $t->text('description')->nullable()->after('model_number');
            }
            if (! Schema::hasColumn('products', 'warranty_period')) {
                $t->string('warranty_period', 60)->nullable()->after('batch_tracked');
            }
        });

        Schema::table('warehouses', function (Blueprint $t) {
            if (! Schema::hasColumn('warehouses', 'manager')) {
                $t->string('manager', 255)->nullable()->after('address');
            }
            if (! Schema::hasColumn('warehouses', 'phone')) {
                $t->string('phone', 40)->nullable()->after('manager');
            }
            if (! Schema::hasColumn('warehouses', 'email')) {
                $t->string('email', 255)->nullable()->after('phone');
            }
            if (! Schema::hasColumn('warehouses', 'bin_capacity')) {
                $t->string('bin_capacity', 120)->nullable()->after('email');
            }
            if (! Schema::hasColumn('warehouses', 'operating_hours')) {
                $t->string('operating_hours', 120)->nullable()->after('bin_capacity');
            }
            if (! Schema::hasColumn('warehouses', 'security_type')) {
                $t->string('security_type', 120)->nullable()->after('operating_hours');
            }
        });

        Schema::table('customers', function (Blueprint $t) {
            if (! Schema::hasColumn('customers', 'secondary_phone')) {
                $t->string('secondary_phone', 30)->nullable()->after('phone');
            }
            if (! Schema::hasColumn('customers', 'designation')) {
                $t->string('designation', 120)->nullable()->after('employer');
            }
            if (! Schema::hasColumn('customers', 'employment_type')) {
                $t->string('employment_type', 60)->nullable()->after('designation');
            }
            if (! Schema::hasColumn('customers', 'guarantor_address')) {
                $t->text('guarantor_address')->nullable()->after('guarantor_relation');
            }
            if (! Schema::hasColumn('customers', 'notes')) {
                $t->text('notes')->nullable()->after('guarantor_address');
            }
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $t) {
            $cols = array_filter(['installment_price', 'model_number', 'description', 'warranty_period'], fn ($c) => Schema::hasColumn('products', $c));
            if ($cols !== []) {
                $t->dropColumn($cols);
            }
        });

        Schema::table('warehouses', function (Blueprint $t) {
            $cols = array_filter(['manager', 'phone', 'email', 'bin_capacity', 'operating_hours', 'security_type'], fn ($c) => Schema::hasColumn('warehouses', $c));
            if ($cols !== []) {
                $t->dropColumn($cols);
            }
        });

        Schema::table('customers', function (Blueprint $t) {
            $cols = array_filter(['secondary_phone', 'designation', 'employment_type', 'guarantor_address', 'notes'], fn ($c) => Schema::hasColumn('customers', $c));
            if ($cols !== []) {
                $t->dropColumn($cols);
            }
        });
    }
};
