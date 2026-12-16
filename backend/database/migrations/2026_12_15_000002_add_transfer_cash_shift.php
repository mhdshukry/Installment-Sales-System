<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void { Schema::table('cash_transfers', fn (Blueprint $table) => $table->foreignId('cash_shift_id')->nullable()->constrained('cash_shifts')->restrictOnDelete()); }
    public function down(): void { Schema::table('cash_transfers', fn (Blueprint $table) => $table->dropConstrainedForeignId('cash_shift_id')); }
};
