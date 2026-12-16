<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('customer_documents')) {
            Schema::table('customer_documents', function (Blueprint $table) {
                if (! Schema::hasColumn('customer_documents', 'subtype')) {
                    $table->string('subtype', 64)->nullable()->after('type');
                }
                if (! Schema::hasColumn('customer_documents', 'label')) {
                    $table->string('label', 255)->nullable()->after('subtype');
                }
            });
        }

        if (Schema::hasTable('warranty_claims')) {
            Schema::table('warranty_claims', function (Blueprint $table) {
                if (! Schema::hasColumn('warranty_claims', 'service_job_number')) {
                    $table->string('service_job_number', 64)->nullable();
                }
                if (! Schema::hasColumn('warranty_claims', 'converted_to_service')) {
                    $table->boolean('converted_to_service')->default(false);
                }
                if (! Schema::hasColumn('warranty_claims', 'rejection_reason')) {
                    $table->text('rejection_reason')->nullable();
                }
            });
        }

        if (Schema::hasTable('service_records')) {
            Schema::table('service_records', function (Blueprint $table) {
                if (! Schema::hasColumn('service_records', 'warranty_id')) {
                    $table->foreignId('warranty_id')->nullable()->after('warranty_number')->constrained('warranties')->nullOnDelete();
                }
                if (! Schema::hasColumn('service_records', 'inventory_location_id')) {
                    $table->foreignId('inventory_location_id')->nullable()->after('branch_id')->constrained('inventory_locations')->nullOnDelete();
                }
                if (! Schema::hasColumn('service_records', 'installment_account_id')) {
                    $table->foreignId('installment_account_id')->nullable()->after('customer_id')->constrained('installment_accounts')->nullOnDelete();
                }
                if (! Schema::hasColumn('service_records', 'sale_id')) {
                    $table->foreignId('sale_id')->nullable()->after('installment_account_id')->constrained('sales')->nullOnDelete();
                }
                if (! Schema::hasColumn('service_records', 'parts_deducted')) {
                    $table->boolean('parts_deducted')->default(false);
                }
                if (! Schema::hasColumn('service_records', 'warranty_extended_applied')) {
                    $table->boolean('warranty_extended_applied')->default(false);
                }
                if (! Schema::hasColumn('service_records', 'billing_posted')) {
                    $table->boolean('billing_posted')->default(false);
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('service_records')) {
            Schema::table('service_records', function (Blueprint $table) {
                foreach (['warranty_id', 'inventory_location_id', 'installment_account_id', 'sale_id'] as $fk) {
                    if (Schema::hasColumn('service_records', $fk)) {
                        $table->dropConstrainedForeignId($fk);
                    }
                }
                foreach (['parts_deducted', 'warranty_extended_applied', 'billing_posted'] as $col) {
                    if (Schema::hasColumn('service_records', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        if (Schema::hasTable('warranty_claims')) {
            Schema::table('warranty_claims', function (Blueprint $table) {
                foreach (['service_job_number', 'converted_to_service', 'rejection_reason'] as $col) {
                    if (Schema::hasColumn('warranty_claims', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        if (Schema::hasTable('customer_documents')) {
            Schema::table('customer_documents', function (Blueprint $table) {
                foreach (['subtype', 'label'] as $col) {
                    if (Schema::hasColumn('customer_documents', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }
    }
};
