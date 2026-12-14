<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_balances', fn (Blueprint $t) => $t->decimal('average_cost', 18, 6)->default(0));
        Schema::table('stock_movements', fn (Blueprint $t) => $t->decimal('unit_cost', 18, 6)->default(0));
        Schema::table('sale_items', fn (Blueprint $t) => $t->decimal('unit_cost', 18, 6)->default(0));
        Schema::table('trips', fn (Blueprint $t) => $t->foreignId('submitted_by')->nullable()->constrained('users')->restrictOnDelete());
        Schema::create('stock_adjustment_requests', function (Blueprint $t) {
            $t->id();
            $t->uuid('reference')->unique();
            $t->foreignId('branch_id')->constrained()->restrictOnDelete();
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $t->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->json('payload');
            $t->enum('status', ['pending', 'approved', 'rejected'])->default('pending');
            $t->timestamps();
        });
        Schema::create('purchases', function (Blueprint $t) {
            $t->id();
            $t->uuid('reference')->unique();
            $t->foreignId('branch_id')->constrained()->restrictOnDelete();
            $t->foreignId('supplier_id')->constrained()->restrictOnDelete();
            $t->foreignId('warehouse_id')->constrained()->restrictOnDelete();
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $t->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->decimal('total', 18, 2);
            $t->string('supplier_invoice')->nullable();
            $t->enum('status', ['pending', 'received'])->default('pending');
            $t->timestamps();
            $t->unique(['supplier_id', 'supplier_invoice']);
        });
        Schema::create('purchase_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('purchase_id')->constrained()->restrictOnDelete();
            $t->foreignId('product_id')->constrained()->restrictOnDelete();
            $t->decimal('quantity', 18, 3);
            $t->decimal('unit_cost', 18, 2);
            $t->decimal('line_total', 18, 2);
            $t->unique(['purchase_id', 'product_id']);
        });
        Schema::create('supplier_payments', function (Blueprint $t) {
            $t->id();
            $t->uuid('receipt')->unique();
            $t->foreignId('purchase_id')->constrained()->restrictOnDelete();
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $t->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->decimal('amount', 18, 2);
            $t->string('method', 30);
            $t->string('external_reference')->nullable();
            $t->enum('status', ['pending', 'approved', 'rejected'])->default('pending');
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['supplier_payments', 'purchase_items', 'purchases', 'stock_adjustment_requests'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('trips', fn (Blueprint $t) => $t->dropConstrainedForeignId('submitted_by'));
        Schema::table('stock_balances', fn (Blueprint $t) => $t->dropColumn('average_cost'));
        Schema::table('stock_movements', fn (Blueprint $t) => $t->dropColumn('unit_cost'));
        Schema::table('sale_items', fn (Blueprint $t) => $t->dropColumn('unit_cost'));
    }
};
