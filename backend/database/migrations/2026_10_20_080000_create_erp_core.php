<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('companies', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('registration_number')->nullable();
            $t->text('address')->nullable();
            $t->string('phone', 30)->nullable();
            $t->string('currency', 3)->default('LKR');
            $t->string('timezone')->default('Asia/Colombo');
            $t->timestamps();
        });
        Schema::create('branches', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->restrictOnDelete();
            $t->string('code', 30)->unique();
            $t->string('name');
            $t->text('address')->nullable();
            $t->string('phone', 30)->nullable();
            $t->boolean('active')->default(true);
            $t->timestamps();
        });
        Schema::create('branch_user', function (Blueprint $t) {
            $t->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->primary(['branch_id', 'user_id']);
        });
        Schema::table('users', function (Blueprint $t) {
            $t->boolean('active')->default(true);
        });
        Schema::create('warehouses', function (Blueprint $t) {
            $t->id();
            $t->foreignId('branch_id')->constrained()->restrictOnDelete();
            $t->string('code', 30)->unique();
            $t->string('name');
            $t->text('address')->nullable();
            $t->boolean('active')->default(true);
            $t->timestamps();
        });
        foreach (['categories', 'brands'] as $table) {
            Schema::create($table, function (Blueprint $t) {
                $t->id();
                $t->string('name')->unique();
                $t->timestamps();
            });
        }
        Schema::create('products', function (Blueprint $t) {
            $t->id();
            $t->foreignId('category_id')->nullable()->constrained()->restrictOnDelete();
            $t->foreignId('brand_id')->nullable()->constrained()->restrictOnDelete();
            $t->string('sku', 60)->unique();
            $t->string('barcode', 80)->nullable()->unique();
            $t->string('name')->index();
            $t->string('unit', 20)->default('piece');
            $t->decimal('cost_price', 18, 2)->default(0);
            $t->decimal('cash_price', 18, 2);
            $t->decimal('reorder_level', 18, 3)->default(0);
            $t->boolean('serial_tracked')->default(false);
            $t->boolean('active')->default(true);
            $t->timestamps();
        });
        foreach (['customers', 'suppliers'] as $table) {
            Schema::create($table, function (Blueprint $t) use ($table) {
                $t->id();
                $t->foreignId('branch_id')->constrained()->restrictOnDelete();
                $t->string('code', 40)->unique();
                $t->string('name')->index();
                $t->string('phone', 30)->nullable();
                $t->string('email')->nullable();
                $t->text('address')->nullable();
                if ($table === 'customers') {
                    $t->string('identity_number', 40)->nullable()->unique();
                    $t->boolean('blocked')->default(false);
                }
                $t->boolean('active')->default(true);
                $t->timestamps();
            });
        }
        Schema::create('vehicles', function (Blueprint $t) {
            $t->id();
            $t->foreignId('branch_id')->constrained()->restrictOnDelete();
            $t->string('registration_number', 30)->unique();
            $t->string('make')->nullable();
            $t->string('model')->nullable();
            $t->string('chassis_number')->nullable()->unique();
            $t->date('insurance_expiry')->nullable()->index();
            $t->date('licence_expiry')->nullable()->index();
            $t->unsignedBigInteger('mileage')->default(0);
            $t->boolean('active')->default(true);
            $t->timestamps();
        });
        Schema::create('routes', function (Blueprint $t) {
            $t->id();
            $t->foreignId('branch_id')->constrained()->restrictOnDelete();
            $t->string('code', 30)->unique();
            $t->string('name');
            $t->boolean('active')->default(true);
            $t->timestamps();
        });
        Schema::create('staff', function (Blueprint $t) {
            $t->id();
            $t->foreignId('branch_id')->constrained()->restrictOnDelete();
            $t->foreignId('user_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $t->string('code', 40)->unique();
            $t->string('name');
            $t->string('designation');
            $t->string('phone', 30)->nullable();
            $t->boolean('active')->default(true);
            $t->timestamps();
        });
        Schema::create('inventory_locations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('branch_id')->constrained()->restrictOnDelete();
            $t->foreignId('warehouse_id')->nullable()->constrained()->restrictOnDelete();
            $t->foreignId('vehicle_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $t->string('name');
            $t->enum('type', ['warehouse', 'vehicle']);
            $t->timestamps();
        });
        Schema::create('stock_balances', function (Blueprint $t) {
            $t->id();
            $t->foreignId('inventory_location_id')->constrained()->restrictOnDelete();
            $t->foreignId('product_id')->constrained()->restrictOnDelete();
            $t->decimal('quantity', 18, 3)->default(0);
            $t->decimal('reserved', 18, 3)->default(0);
            $t->decimal('quarantined', 18, 3)->default(0);
            $t->unique(['inventory_location_id', 'product_id']);
            $t->timestamps();
        });
        Schema::create('sales', function (Blueprint $t) {
            $t->id();
            $t->uuid('reference')->unique();
            $t->foreignId('branch_id')->constrained()->restrictOnDelete();
            $t->foreignId('inventory_location_id')->constrained()->restrictOnDelete();
            $t->foreignId('customer_id')->nullable()->constrained()->restrictOnDelete();
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $t->decimal('total', 18, 2);
            $t->enum('status', ['posted', 'reversed'])->default('posted');
            $t->timestamps();
            $t->index(['branch_id', 'created_at']);
        });
        Schema::create('sale_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('sale_id')->constrained()->restrictOnDelete();
            $t->foreignId('product_id')->constrained()->restrictOnDelete();
            $t->decimal('quantity', 18, 3);
            $t->decimal('unit_price', 18, 2);
            $t->decimal('line_total', 18, 2);
            $t->timestamps();
        });
        Schema::create('sale_payments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('sale_id')->constrained()->restrictOnDelete();
            $t->decimal('amount', 18, 2);
            $t->string('method', 30);
            $t->string('external_reference')->nullable();
            $t->timestamps();
        });
        Schema::create('stock_movements', function (Blueprint $t) {
            $t->id();
            $t->uuid('reference')->unique();
            $t->uuid('operation_id')->index();
            $t->foreignId('inventory_location_id')->constrained()->restrictOnDelete();
            $t->foreignId('product_id')->constrained()->restrictOnDelete();
            $t->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $t->foreignId('sale_id')->nullable()->constrained()->restrictOnDelete();
            $t->decimal('quantity', 18, 3);
            $t->string('type', 30);
            $t->text('reason');
            $t->timestamp('created_at')->useCurrent();
            $t->index(['inventory_location_id', 'product_id', 'created_at'], 'stock_movements_location_product_date_idx');
        });
        Schema::create('audit_events', function (Blueprint $t) {
            $t->id();
            $t->foreignId('actor_id')->nullable()->constrained('users')->restrictOnDelete();
            $t->foreignId('branch_id')->nullable()->constrained()->restrictOnDelete();
            $t->string('action')->index();
            $t->string('subject_type');
            $t->string('subject_id');
            $t->json('changes')->nullable();
            $t->timestamp('created_at')->useCurrent();
        });
        Schema::create('idempotency_keys', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->restrictOnDelete();
            $t->string('key', 80);
            $t->string('action', 60);
            $t->char('request_hash', 64);
            $t->json('response')->nullable();
            $t->timestamps();
            $t->unique(['user_id', 'action', 'key']);
        });
    }

    public function down(): void
    {
        foreach (['idempotency_keys', 'audit_events', 'stock_movements', 'sale_payments', 'sale_items', 'sales', 'stock_balances', 'inventory_locations', 'staff', 'routes', 'vehicles', 'suppliers', 'customers', 'products', 'brands', 'categories', 'warehouses', 'branch_user', 'branches', 'companies'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('active'));
    }
};
