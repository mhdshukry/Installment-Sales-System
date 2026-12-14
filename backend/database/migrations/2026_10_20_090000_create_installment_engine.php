<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('installment_schemes', function (Blueprint $t) {
            $t->id();
            $t->string('name')->unique();
            $t->boolean('active')->default(true);
            $t->timestamps();
        });
        Schema::create('installment_scheme_versions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('installment_scheme_id')->constrained()->restrictOnDelete();
            $t->unsignedInteger('version');
            $t->enum('interest_method', ['zero', 'flat', 'reducing_equal_principal']);
            $t->decimal('period_interest_rate', 8, 4)->default(0);
            $t->unsignedSmallInteger('installments');
            $t->enum('frequency', ['daily', 'weekly', 'fortnightly', 'monthly']);
            $t->decimal('minimum_deposit_percent', 7, 4)->default(0);
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $t->timestamp('created_at')->useCurrent();
            $t->unique(['installment_scheme_id', 'version']);
        });
        Schema::create('installment_accounts', function (Blueprint $t) {
            $t->id();
            $t->uuid('reference')->unique();
            $t->foreignId('sale_id')->unique()->constrained()->restrictOnDelete();
            $t->foreignId('branch_id')->constrained()->restrictOnDelete();
            $t->foreignId('customer_id')->constrained()->restrictOnDelete();
            $t->foreignId('installment_scheme_version_id')->constrained()->restrictOnDelete();
            $t->json('terms');
            $t->decimal('principal', 18, 2);
            $t->decimal('interest', 18, 2);
            $t->decimal('deposit', 18, 2);
            $t->enum('status', ['active', 'settled'])->default('active');
            $t->timestamps();
        });
        Schema::create('installment_schedules', function (Blueprint $t) {
            $t->id();
            $t->foreignId('installment_account_id')->constrained()->restrictOnDelete();
            $t->unsignedSmallInteger('number');
            $t->date('due_date')->index();
            $t->decimal('principal', 18, 2);
            $t->decimal('interest', 18, 2);
            $t->unique(['installment_account_id', 'number']);
        });
        Schema::create('installment_payments', function (Blueprint $t) {
            $t->id();
            $t->uuid('receipt')->unique();
            $t->foreignId('installment_account_id')->constrained()->restrictOnDelete();
            $t->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $t->decimal('amount', 18, 2);
            $t->string('method', 30);
            $t->string('external_reference')->nullable();
            $t->timestamp('created_at')->useCurrent();
        });
        Schema::create('payment_reversals', function (Blueprint $t) {
            $t->id();
            $t->foreignId('installment_payment_id')->unique()->constrained()->restrictOnDelete();
            $t->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $t->text('reason');
            $t->timestamp('created_at')->useCurrent();
        });
        Schema::create('payment_allocations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('installment_payment_id')->constrained()->restrictOnDelete();
            $t->foreignId('installment_schedule_id')->constrained()->restrictOnDelete();
            $t->decimal('principal', 18, 2);
            $t->decimal('interest', 18, 2);
            $t->unique(['installment_payment_id', 'installment_schedule_id'], 'allocation_payment_schedule_unique');
        });
        Schema::create('receivable_ledger', function (Blueprint $t) {
            $t->id();
            $t->foreignId('installment_account_id')->constrained()->restrictOnDelete();
            $t->foreignId('installment_payment_id')->nullable()->constrained()->restrictOnDelete();
            $t->foreignId('payment_reversal_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $t->decimal('debit', 18, 2)->default(0);
            $t->decimal('credit', 18, 2)->default(0);
            $t->string('type', 30);
            $t->timestamp('created_at')->useCurrent();
        });
        Schema::create('sms_outbox', function (Blueprint $t) {
            $t->id();
            $t->string('event_key')->unique();
            $t->foreignId('branch_id')->constrained()->restrictOnDelete();
            $t->foreignId('customer_id')->constrained()->restrictOnDelete();
            $t->string('template');
            $t->json('payload');
            $t->enum('status', ['pending', 'disabled', 'sent', 'failed'])->default('disabled');
            $t->unsignedInteger('attempts')->default(0);
            $t->timestamp('sent_at')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['sms_outbox', 'receivable_ledger', 'payment_allocations', 'payment_reversals', 'installment_payments', 'installment_schedules', 'installment_accounts', 'installment_scheme_versions', 'installment_schemes'] as $name) {
            Schema::dropIfExists($name);
        }
    }
};
