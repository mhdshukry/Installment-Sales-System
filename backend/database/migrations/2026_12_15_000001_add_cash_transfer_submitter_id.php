<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        if (!Schema::hasColumn('cash_transfers', 'submitted_by_id')) {
            Schema::table('cash_transfers', fn (Blueprint $table) => $table->foreignId('submitted_by_id')->nullable()->constrained('users')->nullOnDelete());
        }
    }
    public function down(): void {
        Schema::table('cash_transfers', fn (Blueprint $table) => $table->dropConstrainedForeignId('submitted_by_id'));
    }
};
