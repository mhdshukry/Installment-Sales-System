<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('service_records', function (Blueprint $table) {
            $table->id();
            $table->string('service_job_number', 50)->unique();
            $table->string('warranty_claim_number', 50)->nullable();
            $table->string('warranty_number', 50)->nullable();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->string('customer_name');
            $table->string('customer_phone', 40);
            $table->string('customer_nic', 40);
            $table->text('customer_address')->nullable();
            $table->foreignId('product_id')->nullable()->constrained('products')->nullOnDelete();
            $table->string('product_name');
            $table->string('brand_name')->default('Generic');
            $table->string('sku')->default('SKU-SRV');
            $table->string('serial_number', 100);
            $table->string('branch_name')->default('Colombo Main Hub');
            $table->enum('service_type', ['repair', 'maintenance', 'part_replacement', 'inspection_safety_check'])->default('repair');
            $table->enum('service_location', ['in_house_workshop', 'customer_onsite', 'supplier_rma'])->default('in_house_workshop');
            $table->string('workshop_bay')->nullable();
            $table->string('technician');
            $table->string('technician_phone')->nullable();
            $table->date('service_date');
            $table->date('completed_date')->nullable();
            $table->text('customer_reported_issue');
            $table->text('diagnostic_findings')->nullable();
            $table->text('action_taken')->nullable();
            $table->text('resolution')->nullable();
            $table->json('parts_replaced')->nullable();
            $table->decimal('labor_cost', 18, 2)->default(0);
            $table->decimal('parts_total_cost', 18, 2)->default(0);
            $table->decimal('discount_amount', 18, 2)->default(0);
            $table->decimal('net_total_cost', 18, 2)->default(0);
            $table->enum('billing_type', ['free_under_warranty', 'paid_by_customer', 'installment_billed'])->default('free_under_warranty');
            $table->enum('payment_status', ['settled', 'pending', 'waived'])->default('settled');
            $table->enum('status', ['completed', 'in_progress', 'testing_bench', 'cancelled'])->default('in_progress');
            $table->unsignedInteger('warranty_extended_months')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('service_records');
    }
};
