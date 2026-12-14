<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private array $tables = ['sale_items', 'sale_payments', 'installment_schedules', 'purchase_items', 'refunds', 'pre_order_deposits', 'pre_order_refunds', 'warranty_events', 'asset_events'];

    public function up(): void
    {
        foreach ($this->tables as $table) {
            foreach (['UPDATE', 'DELETE'] as $action) {
                $name = 'guard_'.$table.'_'.strtolower($action);
                if (in_array(DB::getDriverName(), ['mysql', 'mariadb'])) {
                    DB::unprepared("CREATE TRIGGER $name BEFORE $action ON $table FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Finalized ERP record: use an authorized compensating transaction'");
                } elseif (DB::getDriverName() === 'sqlite') {
                    DB::unprepared("CREATE TRIGGER $name BEFORE $action ON $table BEGIN SELECT RAISE(ABORT, 'Finalized ERP record'); END");
                }
            }
        }
    }

    public function down(): void
    {
        foreach ($this->tables as $table) {
            foreach (['update', 'delete'] as $action) {
                DB::unprepared("DROP TRIGGER IF EXISTS guard_{$table}_{$action}");
            }
        }
    }
};
