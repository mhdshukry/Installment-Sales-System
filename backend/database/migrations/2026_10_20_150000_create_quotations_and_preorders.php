<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['quotations', 'pre_orders'] as $table) {
            Schema::create($table, function (Blueprint $t) use ($table) {
                $t->id();
                $t->uuid('reference')->unique();
                $t->foreignId('branch_id')->constrained()->restrictOnDelete();
                $t->foreignId('customer_id')->constrained()->restrictOnDelete();
                $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
                $t->foreignId('inventory_location_id')->constrained()->restrictOnDelete();
                $t->foreignId('sale_id')->nullable()->unique()->constrained()->restrictOnDelete();
                $t->decimal('total', 18, 2);
                $t->text('terms');
                if ($table === 'quotations') {
                    $t->date('valid_until');
                    $t->enum('status', ['issued', 'converted', 'cancelled'])->default('issued');
                } else {
                    $t->date('expected_on');
                    $t->enum('status', ['pending', 'fulfilled', 'cancelled'])->default('pending');
                }
                $t->timestamps();
            });
        }
        foreach (['quotation_items', 'pre_order_items'] as $table) {
            Schema::create($table, function (Blueprint $t) use ($table) {
                $t->id();
                $t->foreignId($table === 'quotation_items' ? 'quotation_id' : 'pre_order_id')->constrained()->restrictOnDelete();
                $t->foreignId('product_id')->constrained()->restrictOnDelete();
                $t->decimal('quantity', 18, 3);
                $t->decimal('unit_price', 18, 2);
                $t->decimal('line_total', 18, 2);
            });
        }
        Schema::create('pre_order_deposits', function (Blueprint $t) {
            $t->id();
            $t->uuid('receipt')->unique();
            $t->foreignId('pre_order_id')->unique()->constrained()->restrictOnDelete();
            $t->decimal('amount', 18, 2);
            $t->string('method', 30);
            $t->string('external_reference')->nullable();
            $t->timestamp('created_at')->useCurrent();
        });
        Schema::create('pre_order_refunds', function (Blueprint $t) {
            $t->id();
            $t->uuid('receipt')->unique();
            $t->foreignId('pre_order_id')->unique()->constrained()->restrictOnDelete();
            $t->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $t->decimal('amount', 18, 2);
            $t->string('method', 30);
            $t->text('reason');
            $t->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        foreach (['pre_order_refunds', 'pre_order_deposits', 'pre_order_items', 'quotation_items', 'pre_orders', 'quotations'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
