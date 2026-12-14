<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private array $immutable = ['stock_movements', 'audit_events', 'receivable_ledger', 'installment_payments', 'payment_allocations', 'payment_reversals', 'installment_scheme_versions'];

    public function up(): void
    {
        DB::statement('CREATE OR REPLACE VIEW v_stock_availability AS SELECT l.branch_id, b.inventory_location_id, b.product_id, b.quantity, b.reserved, b.quarantined, (b.quantity-b.reserved-b.quarantined) AS available, b.average_cost, (b.quantity*b.average_cost) AS stock_value FROM stock_balances b JOIN inventory_locations l ON l.id=b.inventory_location_id');
        // v_receivable_balances is now created in 2026_10_20_220000_optimize_reporting_and_access
        DB::statement("CREATE OR REPLACE VIEW v_daily_sales AS SELECT branch_id, DATE(created_at) AS business_date, COUNT(*) AS sale_count, SUM(total) AS sales_total FROM sales WHERE status='posted' GROUP BY branch_id,DATE(created_at)");
        DB::statement('CREATE OR REPLACE VIEW v_stock_ledger_reconciliation AS SELECT l.branch_id, b.inventory_location_id, b.product_id, b.quantity AS recorded_quantity, COALESCE(SUM(m.quantity),0) AS ledger_quantity, b.quantity-COALESCE(SUM(m.quantity),0) AS variance FROM stock_balances b JOIN inventory_locations l ON l.id=b.inventory_location_id LEFT JOIN stock_movements m ON m.inventory_location_id=b.inventory_location_id AND m.product_id=b.product_id GROUP BY l.branch_id,b.inventory_location_id,b.product_id,b.quantity');
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'])) {
            DB::unprepared('DROP FUNCTION IF EXISTS fn_available_stock');
            DB::unprepared('DROP PROCEDURE IF EXISTS sp_reconcile_branch_stock');
            DB::unprepared('CREATE FUNCTION fn_available_stock(p_location BIGINT UNSIGNED, p_product BIGINT UNSIGNED) RETURNS DECIMAL(18,3) READS SQL DATA SQL SECURITY INVOKER RETURN COALESCE((SELECT quantity-reserved-quarantined FROM stock_balances WHERE inventory_location_id=p_location AND product_id=p_product),0)');
            DB::unprepared('CREATE PROCEDURE sp_reconcile_branch_stock(IN p_branch BIGINT UNSIGNED) SQL SECURITY INVOKER READS SQL DATA SELECT * FROM v_stock_ledger_reconciliation WHERE branch_id=p_branch ORDER BY inventory_location_id,product_id');
            foreach ($this->immutable as $table) {
                foreach (['UPDATE', 'DELETE'] as $action) {
                    DB::unprepared("CREATE TRIGGER guard_{$table}_".strtolower($action)." BEFORE $action ON $table FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Append-only ERP ledger: use an authorized compensating transaction'");
                }
            }
        } elseif (DB::getDriverName() === 'sqlite') {
            foreach ($this->immutable as $table) {
                foreach (['UPDATE', 'DELETE'] as $action) {
                    DB::unprepared("CREATE TRIGGER guard_{$table}_".strtolower($action)." BEFORE $action ON $table BEGIN SELECT RAISE(ABORT, 'Append-only ERP ledger'); END");
                }
            }
        }
    }

    public function down(): void
    {
        foreach (['v_stock_availability', 'v_daily_sales', 'v_stock_ledger_reconciliation'] as $view) {
            DB::statement('DROP VIEW IF EXISTS '.$view);
        }
        foreach ($this->immutable as $table) {
            foreach (['update', 'delete'] as $action) {
                DB::unprepared("DROP TRIGGER IF EXISTS guard_{$table}_{$action}");
            }
        }
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'])) {
            DB::unprepared('DROP PROCEDURE IF EXISTS sp_reconcile_branch_stock');
            DB::unprepared('DROP FUNCTION IF EXISTS fn_available_stock');
        }
    }
};
