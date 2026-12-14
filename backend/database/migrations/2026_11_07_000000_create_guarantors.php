<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('guarantors', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->string('name');
            $table->string('identity_number', 40);
            $table->string('phone', 30);
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->unique(['branch_id', 'identity_number']);
            $table->index(['branch_id', 'name']);
            $table->index(['branch_id', 'phone']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('guarantors');
    }
};
