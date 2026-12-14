<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('staff_wallet_requests', function (Blueprint $t) {
            $t->id();
            $t->foreignId('staff_id')->constrained('staff')->restrictOnDelete();
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $t->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->enum('type', ['salary', 'advance', 'reimbursement', 'repayment', 'commission']);
            $t->decimal('amount', 18, 2);
            $t->text('reason');
            $t->enum('status', ['pending', 'approved'])->default('pending');
            $t->timestamps();
        });
        Schema::create('staff_wallet_entries', function (Blueprint $t) {
            $t->id();
            $t->foreignId('staff_wallet_request_id')->unique()->constrained()->restrictOnDelete();
            $t->foreignId('staff_id')->constrained('staff')->restrictOnDelete();
            $t->decimal('credit', 18, 2)->default(0);
            $t->decimal('debit', 18, 2)->default(0);
            $t->timestamp('created_at')->useCurrent();
        });
        DB::statement('CREATE OR REPLACE VIEW v_staff_wallet_balances AS SELECT s.id AS staff_id,s.branch_id,COALESCE(SUM(e.credit-e.debit),0) AS balance FROM staff s LEFT JOIN staff_wallet_entries e ON e.staff_id=s.id GROUP BY s.id,s.branch_id');
        foreach (['UPDATE', 'DELETE'] as $action) {
            $name = 'guard_staff_wallet_entries_'.strtolower($action);
            if (in_array(DB::getDriverName(), ['mysql', 'mariadb'])) {
                DB::unprepared("CREATE TRIGGER $name BEFORE $action ON staff_wallet_entries FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Append-only staff wallet ledger'");
            } elseif (DB::getDriverName() === 'sqlite') {
                DB::unprepared("CREATE TRIGGER $name BEFORE $action ON staff_wallet_entries BEGIN SELECT RAISE(ABORT, 'Append-only staff wallet ledger'); END");
            }
        }
    }

    public function down(): void
    {
        DB::statement('DROP VIEW IF EXISTS v_staff_wallet_balances');
        foreach (['update', 'delete'] as $action) {
            DB::unprepared('DROP TRIGGER IF EXISTS guard_staff_wallet_entries_'.$action);
        }
        Schema::dropIfExists('staff_wallet_entries');
        Schema::dropIfExists('staff_wallet_requests');
    }
};
