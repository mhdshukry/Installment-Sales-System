<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('branches')) {
            return;
        }

        Schema::table('branches', function (Blueprint $table) {
            if (! Schema::hasColumn('branches', 'branch_type')) {
                $table->string('branch_type', 40)->default('showroom')->after('name');
            }
            if (! Schema::hasColumn('branches', 'email')) {
                $table->string('email', 255)->nullable()->after('phone');
            }
            if (! Schema::hasColumn('branches', 'manager_name')) {
                $table->string('manager_name', 255)->nullable()->after('email');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('branches')) {
            return;
        }

        Schema::table('branches', function (Blueprint $table) {
            $columns = array_values(array_filter(
                ['branch_type', 'email', 'manager_name'],
                fn (string $column) => Schema::hasColumn('branches', $column)
            ));

            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });
    }
};
