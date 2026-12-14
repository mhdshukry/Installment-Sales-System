<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $assignments = [];
        if (DB::table('branches')->count() > 1) {
            $path = storage_path('app/finance-branch-assignments.json');
            if (is_file($path)) {
                $assignments = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
            }
            foreach (['bank_accounts', 'service_records'] as $table) {
                if (! Schema::hasTable($table)) continue;
                $unassigned = DB::table($table);
                if (Schema::hasColumn($table, 'branch_id')) $unassigned->whereNull('branch_id');
                foreach ($unassigned->pluck('id') as $id) {
                    $branch = $assignments[$table][(string) $id] ?? null;
                    if (! is_int($branch) || ! DB::table('branches')->where('id', $branch)->exists()) {
                        throw new RuntimeException("A valid branch assignment is required for {$table} record {$id}.");
                    }
                }
            }
        }
        if (Schema::hasTable('bank_accounts') && ! Schema::hasColumn('bank_accounts', 'branch_id')) {
            Schema::table('bank_accounts', function (Blueprint $table) {
                $table->foreignId('branch_id')->nullable()->after('id')->constrained('branches')->nullOnDelete();
            });
        }

        if (Schema::hasTable('service_records') && ! Schema::hasColumn('service_records', 'branch_id')) {
            Schema::table('service_records', function (Blueprint $table) {
                $table->foreignId('branch_id')->nullable()->after('id')->constrained('branches')->nullOnDelete();
            });
        }

        if ($assignments) {
            DB::transaction(function () use ($assignments) {
                foreach (['bank_accounts', 'service_records'] as $table) {
                    foreach (($assignments[$table] ?? []) as $id => $branch) {
                        DB::table($table)->where('id', $id)->whereNull('branch_id')->update(['branch_id' => $branch]);
                    }
                }
            });
        } elseif (DB::table('branches')->count() === 1 && ($defaultBranch = DB::table('branches')->value('id'))) {
            DB::table('bank_accounts')->whereNull('branch_id')->update(['branch_id' => $defaultBranch]);
            DB::table('service_records')->whereNull('branch_id')->update(['branch_id' => $defaultBranch]);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            return;
        }
        if (Schema::hasTable('service_records') && Schema::hasColumn('service_records', 'branch_id')) {
            Schema::table('service_records', function (Blueprint $table) {
                $table->dropForeign(['branch_id']);
                $table->dropColumn('branch_id');
            });
        }
        if (Schema::hasTable('bank_accounts') && Schema::hasColumn('bank_accounts', 'branch_id')) {
            Schema::table('bank_accounts', function (Blueprint $table) {
                $table->dropForeign(['branch_id']);
                $table->dropColumn('branch_id');
            });
        }
    }
};
