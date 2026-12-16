<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Widen purchases.status to varchar(20) so 'pending', 'partial', and 'received' work on both MySQL & SQLite.
        Schema::table('purchases', function (Blueprint $table) {
            $table->string('status', 20)->default('pending')->change();
        });

        if (! Schema::hasTable('product_supplier')) {
            Schema::create('product_supplier', function (Blueprint $table) {
                $table->id();
                $table->foreignId('supplier_id')->constrained('suppliers')->cascadeOnDelete();
                $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
                $table->string('supplier_sku', 100)->nullable();
                $table->decimal('agreed_unit_cost', 18, 2)->nullable();
                $table->decimal('last_unit_cost', 18, 2)->nullable();
                $table->unsignedInteger('lead_time_days')->nullable();
                $table->boolean('is_preferred')->default(false);
                $table->timestamps();
                $table->unique(['supplier_id', 'product_id']);
            });
        }

        if (! Schema::hasTable('purchase_receipts')) {
            Schema::create('purchase_receipts', function (Blueprint $table) {
                $table->id();
                $table->foreignId('purchase_id')->constrained('purchases')->cascadeOnDelete();
                $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
                $table->foreignId('warehouse_id')->constrained('warehouses')->restrictOnDelete();
                $table->foreignId('received_by')->constrained('users')->restrictOnDelete();
                $table->string('grn_number', 100)->unique();
                $table->string('supplier_invoice')->nullable();
                $table->decimal('total_received_value', 18, 2)->default(0);
                $table->text('notes')->nullable();
                $table->timestamp('received_at')->useCurrent();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('purchase_receipt_items')) {
            Schema::create('purchase_receipt_items', function (Blueprint $table) {
                $table->id();
                $table->foreignId('purchase_receipt_id')->constrained('purchase_receipts')->cascadeOnDelete();
                $table->foreignId('purchase_item_id')->constrained('purchase_items')->cascadeOnDelete();
                $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
                $table->decimal('quantity_received', 18, 3);
                $table->decimal('unit_cost', 18, 2);
                $table->decimal('line_total', 18, 2);
                $table->json('tracking')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('purchase_receipt_items');
        Schema::dropIfExists('purchase_receipts');
        Schema::dropIfExists('product_supplier');
    }
};
