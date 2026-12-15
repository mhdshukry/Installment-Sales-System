<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('staff_wallet_requests', function (Blueprint $table) {
            $table->enum('status', ['pending', 'approved', 'rejected'])->default('pending')->change();
        });
    }

    public function down(): void
    {
        if (\Illuminate\Support\Facades\DB::table('staff_wallet_requests')->where('status', 'rejected')->exists()) {
            throw new RuntimeException('Cannot remove rejected status while rejected requests exist.');
        }
        Schema::table('staff_wallet_requests', function (Blueprint $table) {
            $table->enum('status', ['pending', 'approved'])->default('pending')->change();
        });
    }
};
