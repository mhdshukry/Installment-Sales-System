<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('cash_transfers')) {
            $columns = ['id', 'transfer_number', 'type', 'branch_id', 'source_type', 'source_name', 'trip_id', 'trip_number',
                'destination_type', 'destination_bank_id', 'destination_name', 'amount', 'reference_number', 'slip_url', 'slip_name',
                'slip_size', 'denominations', 'notes', 'status', 'submitted_by', 'approved_by', 'approved_at', 'rejection_reason', 'created_at', 'updated_at'];
            if (! Schema::hasColumns('cash_transfers', $columns)) {
                throw new RuntimeException('Existing cash_transfers table is missing required columns; reconcile it before migrating.');
            }
            return;
        }
        Schema::create('cash_transfers', function (Blueprint $t) {
            $t->id();
            $t->string('transfer_number')->unique();
            $t->string('type', 40); // cashier_banking, cashier_branch_transfer, rep_trip_cashier_handover, rep_trip_bank_deposit
            $t->unsignedBigInteger('branch_id')->nullable();
            $t->string('source_type', 30); // showroom_till, sales_rep_trip
            $t->string('source_name', 255);
            $t->unsignedBigInteger('trip_id')->nullable();
            $t->string('trip_number', 50)->nullable();
            $t->string('destination_type', 30); // bank_account, branch_vault, showroom_cashier
            $t->unsignedBigInteger('destination_bank_id')->nullable();
            $t->string('destination_name', 255);
            $t->decimal('amount', 18, 2);
            $t->string('reference_number', 100);
            $t->longText('slip_url')->nullable();
            $t->string('slip_name', 255)->nullable();
            $t->string('slip_size', 50)->nullable();
            $t->json('denominations')->nullable();
            $t->text('notes')->nullable();
            $t->enum('status', ['pending_approval', 'approved', 'rejected'])->default('pending_approval');
            $t->string('submitted_by', 255)->nullable();
            $t->string('approved_by', 255)->nullable();
            $t->timestamp('approved_at')->nullable();
            $t->text('rejection_reason')->nullable();
            $t->timestamps();

            $t->index(['type', 'status']);
            $t->index(['trip_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cash_transfers');
    }
};

