<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bank_accounts', function (Blueprint $t) {
            $t->id();
            $t->string('bank_name');
            $t->string('account_number')->unique();
            $t->string('branch');
            $t->enum('account_type', ['current', 'collection_escrow'])->default('current');
            $t->decimal('current_balance', 18, 2)->default(0);
            $t->timestamps();
        });

        Schema::create('bank_transactions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('bank_account_id')->constrained()->cascadeOnDelete();
            $t->string('type', 30); // deposit, withdrawal, transfer, collection, expense
            $t->decimal('amount', 18, 2);
            $t->string('reference')->nullable();
            $t->text('description')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_transactions');
        Schema::dropIfExists('bank_accounts');
    }
};

