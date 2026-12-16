<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('staff')) {
            return;
        }

        Schema::table('staff', function (Blueprint $table) {
            if (! Schema::hasColumn('staff', 'email')) {
                $table->string('email', 255)->nullable()->after('phone');
            }
            if (! Schema::hasColumn('staff', 'monthly_sales_target')) {
                $table->decimal('monthly_sales_target', 18, 2)->default(0)->after('email');
            }
            if (! Schema::hasColumn('staff', 'identity_number')) {
                $table->string('identity_number', 40)->nullable()->after('monthly_sales_target');
            }
            if (! Schema::hasColumn('staff', 'joined_date')) {
                $table->date('joined_date')->nullable()->after('identity_number');
            }
            if (! Schema::hasColumn('staff', 'address')) {
                $table->text('address')->nullable()->after('joined_date');
            }
            if (! Schema::hasColumn('staff', 'notes')) {
                $table->text('notes')->nullable()->after('address');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('staff')) {
            return;
        }

        Schema::table('staff', function (Blueprint $table) {
            $columns = array_values(array_filter(
                ['email', 'monthly_sales_target', 'identity_number', 'joined_date', 'address', 'notes'],
                fn (string $column) => Schema::hasColumn('staff', $column)
            ));

            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });
    }
};
