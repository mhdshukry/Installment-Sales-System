<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('vehicle_maintenance_logs')) {
            Schema::create('vehicle_maintenance_logs', function (Blueprint $t) {
                $t->id();
                $t->foreignId('vehicle_id')->constrained('vehicles')->cascadeOnDelete();
                $t->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
                $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $t->date('service_date');
                $t->unsignedBigInteger('odometer_km')->default(0);
                $t->string('service_type', 100);
                $t->string('workshop_name', 255);
                $t->string('technician_name', 255)->nullable();
                $t->decimal('cost_lkr', 18, 2)->default(0);
                $t->string('invoice_ref', 100)->nullable();
                $t->text('notes')->nullable();
                $t->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('vehicle_maintenance_logs');
    }
};

