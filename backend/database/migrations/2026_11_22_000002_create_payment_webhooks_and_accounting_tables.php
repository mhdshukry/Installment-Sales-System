<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_webhook_logs', function (Blueprint $table) {
            $table->id();
            $table->string('gateway', 50)->default('payhere'); // payhere, commercial_bank, generic_ipg
            $table->string('webhook_id', 100)->nullable()->index();
            $table->string('order_id', 100)->index();
            $table->string('payment_reference', 100)->nullable();
            $table->decimal('amount', 18, 2);
            $table->string('currency', 10)->default('LKR');
            $table->string('status', 30)->default('processed'); // processed, duplicate, failed, invalid_signature
            $table->boolean('signature_valid')->default(true);
            $table->foreignId('installment_account_id')->nullable()->constrained('installment_accounts')->nullOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->json('payload')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('processed_at')->useCurrent();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_webhook_logs');
    }
};
