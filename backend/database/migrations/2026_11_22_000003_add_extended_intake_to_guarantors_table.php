<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('guarantors', function (Blueprint $table) {
            $table->string('address', 500)->nullable()->after('phone');
            $table->string('employer_name', 255)->nullable()->after('address');
            $table->string('occupation', 255)->nullable()->after('employer_name');
            $table->decimal('monthly_income', 12, 2)->nullable()->after('occupation');
            $table->string('relationship', 100)->nullable()->after('monthly_income');
            $table->text('notes')->nullable()->after('relationship');
        });
    }

    public function down(): void
    {
        Schema::table('guarantors', function (Blueprint $table) {
            $table->dropColumn(['address', 'employer_name', 'occupation', 'monthly_income', 'relationship', 'notes']);
        });
    }
};
