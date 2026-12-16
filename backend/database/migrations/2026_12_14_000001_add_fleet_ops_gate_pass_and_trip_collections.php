<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('trips')) {
            Schema::table('trips', function (Blueprint $t) {
                if (! Schema::hasColumn('trips', 'gate_pass')) {
                    $t->json('gate_pass')->nullable();
                }
                if (! Schema::hasColumn('trips', 'unloading_meta')) {
                    $t->json('unloading_meta')->nullable();
                }
            });
        }

        if (Schema::hasTable('installment_payments')) {
            Schema::table('installment_payments', function (Blueprint $t) {
                if (! Schema::hasColumn('installment_payments', 'trip_id')) {
                    $t->foreignId('trip_id')->nullable()->after('installment_account_id')->constrained('trips')->nullOnDelete();
                }
                if (! Schema::hasColumn('installment_payments', 'notes')) {
                    $t->text('notes')->nullable()->after('external_reference');
                }
            });
        }

        if (Schema::hasTable('route_stops')) {
            Schema::table('route_stops', function (Blueprint $t) {
                if (! Schema::hasColumn('route_stops', 'stop_id')) {
                    $t->string('stop_id', 64)->nullable()->after('route_id');
                }
            });
        }

        if (Schema::hasTable('cash_transfers')) {
            Schema::table('cash_transfers', function (Blueprint $t) {
                if (! Schema::hasColumn('cash_transfers', 'idempotency_key')) {
                    $t->string('idempotency_key', 64)->nullable()->unique()->after('reference_number');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('cash_transfers') && Schema::hasColumn('cash_transfers', 'idempotency_key')) {
            Schema::table('cash_transfers', function (Blueprint $t) {
                $t->dropUnique(['idempotency_key']);
                $t->dropColumn('idempotency_key');
            });
        }

        if (Schema::hasTable('route_stops') && Schema::hasColumn('route_stops', 'stop_id')) {
            Schema::table('route_stops', function (Blueprint $t) {
                $t->dropColumn('stop_id');
            });
        }

        if (Schema::hasTable('installment_payments')) {
            Schema::table('installment_payments', function (Blueprint $t) {
                if (Schema::hasColumn('installment_payments', 'trip_id')) {
                    $t->dropConstrainedForeignId('trip_id');
                }
                if (Schema::hasColumn('installment_payments', 'notes')) {
                    $t->dropColumn('notes');
                }
            });
        }

        if (Schema::hasTable('trips')) {
            Schema::table('trips', function (Blueprint $t) {
                if (Schema::hasColumn('trips', 'gate_pass')) {
                    $t->dropColumn('gate_pass');
                }
                if (Schema::hasColumn('trips', 'unloading_meta')) {
                    $t->dropColumn('unloading_meta');
                }
            });
        }
    }
};
