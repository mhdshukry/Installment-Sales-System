<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('categories')) {
            Schema::table('categories', function (Blueprint $table) {
                if (! Schema::hasColumn('categories', 'description')) {
                    $table->text('description')->nullable()->after('code');
                }
                if (! Schema::hasColumn('categories', 'active')) {
                    $table->boolean('active')->default(true)->after('description');
                }
            });
        }

        if (Schema::hasTable('brands')) {
            Schema::table('brands', function (Blueprint $table) {
                if (! Schema::hasColumn('brands', 'website')) {
                    $table->string('website', 255)->nullable()->after('country');
                }
                if (! Schema::hasColumn('brands', 'support_contact')) {
                    $table->string('support_contact', 120)->nullable()->after('website');
                }
                if (! Schema::hasColumn('brands', 'description')) {
                    $table->text('description')->nullable()->after('support_contact');
                }
                if (! Schema::hasColumn('brands', 'active')) {
                    $table->boolean('active')->default(true)->after('description');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('categories')) {
            Schema::table('categories', function (Blueprint $table) {
                $cols = array_values(array_filter(
                    ['description', 'active'],
                    fn (string $col) => Schema::hasColumn('categories', $col)
                ));
                if ($cols !== []) {
                    $table->dropColumn($cols);
                }
            });
        }

        if (Schema::hasTable('brands')) {
            Schema::table('brands', function (Blueprint $table) {
                $cols = array_values(array_filter(
                    ['website', 'support_contact', 'description', 'active'],
                    fn (string $col) => Schema::hasColumn('brands', $col)
                ));
                if ($cols !== []) {
                    $table->dropColumn($cols);
                }
            });
        }
    }
};
