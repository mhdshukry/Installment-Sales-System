<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $t) {
            $t->date('date_of_birth')->nullable();
            $t->boolean('birthday_sms_consent')->default(false);
            $t->string('employer')->nullable();
            $t->decimal('monthly_income', 12, 2)->nullable();
            $t->string('guarantor_name')->nullable();
            $t->string('guarantor_nic', 40)->nullable();
            $t->string('guarantor_phone', 30)->nullable();
            $t->string('guarantor_relation')->nullable();
        });
        DB::table('sms_templates')->insertOrIgnore([
            'code' => 'birthday', 'body' => 'Happy Birthday, {{name}}! Wishing you a wonderful year ahead.',
            'active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('sms_templates')->where('code', 'birthday')->delete();
        Schema::table('customers', fn (Blueprint $t) => $t->dropColumn([
            'date_of_birth', 'birthday_sms_consent', 'employer', 'monthly_income',
            'guarantor_name', 'guarantor_nic', 'guarantor_phone', 'guarantor_relation',
        ]));
    }
};
