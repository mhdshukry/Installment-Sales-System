<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void { Schema::table('pre_orders', fn (Blueprint $table) => $table->timestamp('stock_arrived_at')->nullable()); }
    public function down(): void { Schema::table('pre_orders', fn (Blueprint $table) => $table->dropColumn('stock_arrived_at')); }
};
