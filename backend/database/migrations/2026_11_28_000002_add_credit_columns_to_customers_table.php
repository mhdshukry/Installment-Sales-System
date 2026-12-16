<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $t) {
            if (! Schema::hasColumn('customers', 'credit_limit')) {
                $t->decimal('credit_limit', 18, 2)->nullable()->default(0)->after('guarantor_address');
            }
            if (! Schema::hasColumn('customers', 'credit_score')) {
                $t->integer('credit_score')->nullable()->default(700)->after('credit_limit');
            }
        });
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $t) {
            $cols = array_filter(['credit_limit', 'credit_score'], fn ($c) => Schema::hasColumn('customers', $c));
            if ($cols !== []) {
                $t->dropColumn($cols);
            }
        });
    }
};
