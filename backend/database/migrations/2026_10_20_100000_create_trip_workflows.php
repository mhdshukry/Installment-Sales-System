<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('trips', function (Blueprint $t) {
            $t->id();
            $t->uuid('reference')->unique();
            $t->foreignId('branch_id')->constrained()->restrictOnDelete();
            $t->foreignId('vehicle_id')->constrained()->restrictOnDelete();
            $t->foreignId('active_vehicle_id')->nullable()->unique()->constrained('vehicles')->restrictOnDelete();
            $t->foreignId('warehouse_id')->constrained()->restrictOnDelete();
            $t->foreignId('route_id')->constrained()->restrictOnDelete();
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $t->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->date('scheduled_date');
            $t->enum('status', ['draft', 'loading', 'awaiting_approval', 'ready', 'in_progress', 'end_requested', 'reconciling', 'closed', 'cancelled'])->default('draft');
            $t->unsignedBigInteger('opening_mileage')->nullable();
            $t->unsignedBigInteger('closing_mileage')->nullable();
            $t->timestamp('started_at')->nullable();
            $t->timestamp('ended_at')->nullable();
            $t->timestamps();
        });
        Schema::create('trip_staff', function (Blueprint $t) {
            $t->foreignId('trip_id')->constrained()->restrictOnDelete();
            $t->foreignId('user_id')->constrained()->restrictOnDelete();
            $t->primary(['trip_id', 'user_id']);
        });
        Schema::create('manifest_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('trip_id')->constrained()->restrictOnDelete();
            $t->foreignId('product_id')->constrained()->restrictOnDelete();
            $t->decimal('quantity', 18, 3);
            $t->unique(['trip_id', 'product_id']);
        });
        Schema::create('unload_reconciliations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('trip_id')->unique()->constrained()->restrictOnDelete();
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $t->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->enum('status', ['pending', 'approved'])->default('pending');
            $t->timestamps();
        });
        Schema::create('unload_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('unload_reconciliation_id')->constrained()->restrictOnDelete();
            $t->foreignId('product_id')->constrained()->restrictOnDelete();
            $t->decimal('expected', 18, 3);
            $t->decimal('counted', 18, 3);
            $t->decimal('damaged', 18, 3)->default(0);
            $t->text('reason')->nullable();
            $t->unique(['unload_reconciliation_id', 'product_id']);
        });
        Schema::table('sales', fn (Blueprint $t) => $t->foreignId('trip_id')->nullable()->constrained()->restrictOnDelete());
    }

    public function down(): void
    {
        Schema::table('sales', fn (Blueprint $t) => $t->dropConstrainedForeignId('trip_id'));
        foreach (['unload_lines', 'unload_reconciliations', 'manifest_lines', 'trip_staff', 'trips'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
