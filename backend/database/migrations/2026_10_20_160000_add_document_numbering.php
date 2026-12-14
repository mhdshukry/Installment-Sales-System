<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private array $tables = ['sales', 'installment_accounts', 'installment_payments', 'purchases', 'quotations', 'pre_orders'];

    public function up(): void
    {
        Schema::create('document_sequences', function (Blueprint $t) {
            $t->id();
            $t->foreignId('branch_id')->constrained()->restrictOnDelete();
            $t->string('kind', 10);
            $t->unsignedSmallInteger('year');
            $t->unsignedBigInteger('value')->default(0);
            $t->unique(['branch_id', 'kind', 'year']);
        });
        foreach ($this->tables as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->string('document_number', 50)->nullable()->unique());
        }
    }

    public function down(): void
    {
        foreach ($this->tables as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn('document_number'));
        }
        Schema::dropIfExists('document_sequences');
    }
};
