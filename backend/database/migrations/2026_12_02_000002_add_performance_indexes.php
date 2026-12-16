<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Composite indexes for high-volume dashboard, reporting, returns, cash & fleet queries.
     *
     * @var array<string, array<int, array{0: array<int, string>, 1: string}>>
     */
    private array $indexes = [
        'sales' => [
            [['status', 'created_at'], 'sales_status_created_idx'],
        ],
        'installment_payments' => [
            [['created_at', 'id'], 'payments_created_id_idx'],
        ],
        'installment_schedules' => [
            [['due_date', 'installment_account_id'], 'schedules_due_account_idx'],
        ],
        'expenses' => [
            [['branch_id', 'status', 'expense_date'], 'expenses_branch_status_date_idx'],
        ],
        'cash_transfers' => [
            [['branch_id', 'status', 'created_at'], 'cash_transfers_branch_status_idx'],
        ],
        'bank_transactions' => [
            [['bank_account_id', 'created_at'], 'bank_tx_account_created_idx'],
        ],
        'sale_returns' => [
            [['branch_id', 'status', 'created_at'], 'sale_returns_branch_status_idx'],
        ],
        'warranty_claims' => [
            [['warranty_id', 'status'], 'warranty_claims_warranty_status_idx'],
        ],
        'stock_balances' => [
            [['inventory_location_id', 'quantity'], 'stock_balances_loc_qty_idx'],
        ],
    ];

    public function up(): void
    {
        foreach ($this->indexes as $table => $entries) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            $existingNames = $this->getExistingIndexNames($table);
            foreach ($entries as [$columns, $name]) {
                if (in_array($name, $existingNames, true)) {
                    continue;
                }
                Schema::table($table, function (Blueprint $blueprint) use ($columns, $name) {
                    $blueprint->index($columns, $name);
                });
            }
        }
    }

    public function down(): void
    {
        foreach ($this->indexes as $table => $entries) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            $existingNames = $this->getExistingIndexNames($table);
            foreach ($entries as [$columns, $name]) {
                if (! in_array($name, $existingNames, true)) {
                    continue;
                }
                Schema::table($table, function (Blueprint $blueprint) use ($name) {
                    $blueprint->dropIndex($name);
                });
            }
        }
    }

    /**
     * @return array<int, string>
     */
    private function getExistingIndexNames(string $table): array
    {
        try {
            return array_values(array_filter(array_map(
                static fn ($index) => $index['name'] ?? null,
                Schema::getIndexes($table)
            )));
        } catch (\Throwable) {
            return [];
        }
    }
};
