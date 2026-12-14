<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchases', function (Blueprint $t) {
            $t->boolean('is_draft')->default(false);
            $t->unsignedInteger('revision')->default(1);
            $t->text('notes')->nullable();
            $t->date('expected_on')->nullable();
        });
        foreach (['update', 'delete'] as $action) {
            DB::unprepared("DROP TRIGGER IF EXISTS guard_purchase_items_{$action}");
            if (in_array(DB::getDriverName(), ['mysql', 'mariadb'])) {
                DB::unprepared("CREATE TRIGGER guard_purchase_items_{$action} BEFORE $action ON purchase_items FOR EACH ROW BEGIN IF (SELECT status FROM purchases WHERE id = OLD.purchase_id) <> 'pending' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Received purchase items cannot be changed'; END IF; END");
            } elseif (DB::getDriverName() === 'sqlite') {
                DB::unprepared("CREATE TRIGGER guard_purchase_items_{$action} BEFORE $action ON purchase_items WHEN (SELECT status FROM purchases WHERE id = OLD.purchase_id) <> 'pending' BEGIN SELECT RAISE(ABORT, 'Received purchase items cannot be changed'); END");
            }
        }
    }

    public function down(): void
    {
        foreach (['update', 'delete'] as $action) {
            DB::unprepared("DROP TRIGGER IF EXISTS guard_purchase_items_{$action}");
            if (in_array(DB::getDriverName(), ['mysql', 'mariadb'])) {
                DB::unprepared("CREATE TRIGGER guard_purchase_items_{$action} BEFORE $action ON purchase_items FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Finalized ERP record'");
            } elseif (DB::getDriverName() === 'sqlite') {
                DB::unprepared("CREATE TRIGGER guard_purchase_items_{$action} BEFORE $action ON purchase_items BEGIN SELECT RAISE(ABORT, 'Finalized ERP record'); END");
            }
        }
        Schema::table('purchases', fn (Blueprint $t) => $t->dropColumn(['is_draft', 'revision', 'notes', 'expected_on']));
    }
};
