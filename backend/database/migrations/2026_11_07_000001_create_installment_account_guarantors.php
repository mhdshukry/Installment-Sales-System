<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('installment_account_guarantor', function (Blueprint $table) {
            $table->foreignId('installment_account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('guarantor_id')->constrained()->restrictOnDelete();
            $table->primary(['installment_account_id', 'guarantor_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('installment_account_guarantor');
    }
};
