<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('trips', fn (Blueprint $t) => $t->foreignId('loaded_by')->nullable()->constrained('users')->restrictOnDelete());
        Schema::create('sale_returns', function (Blueprint $t) {
            $t->id();
            $t->uuid('reference')->unique();
            $t->foreignId('sale_id')->constrained()->restrictOnDelete();
            $t->foreignId('branch_id')->constrained()->restrictOnDelete();
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $t->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->foreignId('inventory_location_id')->constrained()->restrictOnDelete();
            $t->text('reason');
            $t->enum('status', ['pending', 'approved', 'rejected'])->default('pending');
            $t->decimal('refund_total', 18, 2);
            $t->timestamps();
        });
        Schema::create('return_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('sale_return_id')->constrained()->restrictOnDelete();
            $t->foreignId('sale_item_id')->constrained()->restrictOnDelete();
            $t->decimal('quantity', 18, 3);
            $t->decimal('refund_amount', 18, 2);
            $t->unique(['sale_return_id', 'sale_item_id']);
        });
        Schema::create('refunds', function (Blueprint $t) {
            $t->id();
            $t->uuid('reference')->unique();
            $t->foreignId('sale_return_id')->unique()->constrained()->restrictOnDelete();
            $t->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $t->decimal('amount', 18, 2);
            $t->string('method', 30);
            $t->string('external_reference')->nullable();
            $t->timestamp('created_at')->useCurrent();
        });
        Schema::create('warranties', function (Blueprint $t) {
            $t->id();
            $t->foreignId('sale_item_id')->constrained()->restrictOnDelete();
            $t->string('serial_number', 100)->unique();
            $t->date('starts_on');
            $t->date('ends_on');
            $t->text('terms');
            $t->timestamps();
        });
        Schema::create('warranty_claims', function (Blueprint $t) {
            $t->id();
            $t->uuid('reference')->unique();
            $t->foreignId('warranty_id')->constrained()->restrictOnDelete();
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $t->text('complaint');
            $t->enum('status', ['submitted', 'inspecting', 'sent_to_supplier', 'repaired', 'replaced', 'rejected', 'closed'])->default('submitted');
            $t->timestamps();
        });
        Schema::create('warranty_events', function (Blueprint $t) {
            $t->id();
            $t->foreignId('warranty_claim_id')->constrained()->restrictOnDelete();
            $t->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $t->string('status', 30);
            $t->text('note');
            $t->timestamp('created_at')->useCurrent();
        });
        Schema::create('expense_categories', function (Blueprint $t) {
            $t->id();
            $t->string('name')->unique();
            $t->timestamps();
        });
        Schema::create('expenses', function (Blueprint $t) {
            $t->id();
            $t->uuid('reference')->unique();
            $t->foreignId('branch_id')->constrained()->restrictOnDelete();
            $t->foreignId('expense_category_id')->constrained()->restrictOnDelete();
            $t->foreignId('trip_id')->nullable()->constrained()->restrictOnDelete();
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $t->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->decimal('amount', 18, 2);
            $t->string('method', 30);
            $t->date('expense_date');
            $t->text('description');
            $t->enum('status', ['pending', 'approved', 'rejected'])->default('pending');
            $t->timestamps();
        });
        Schema::create('assets', function (Blueprint $t) {
            $t->id();
            $t->foreignId('branch_id')->constrained()->restrictOnDelete();
            $t->string('code', 40)->unique();
            $t->string('name');
            $t->date('purchased_on');
            $t->decimal('purchase_cost', 18, 2);
            $t->foreignId('staff_id')->nullable()->constrained('staff')->restrictOnDelete();
            $t->enum('status', ['active', 'maintenance', 'disposed'])->default('active');
            $t->timestamps();
        });
        Schema::create('asset_events', function (Blueprint $t) {
            $t->id();
            $t->foreignId('asset_id')->constrained()->restrictOnDelete();
            $t->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $t->string('type', 30);
            $t->text('note');
            $t->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        foreach (['asset_events', 'assets', 'expenses', 'expense_categories', 'warranty_events', 'warranty_claims', 'warranties', 'refunds', 'return_items', 'sale_returns'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('trips', fn (Blueprint $t) => $t->dropConstrainedForeignId('loaded_by'));
    }
};
