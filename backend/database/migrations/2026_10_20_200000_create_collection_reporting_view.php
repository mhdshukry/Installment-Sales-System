<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // v_installment_schedule_balances view is now created in 2026_10_20_220000_optimize_reporting_and_access
        // with the complete schema including schedule_adjustments, fee_allocations, and payment_reversals.
        // This migration is kept for historical reference but does not create the view.
    }

    public function down(): void
    {
        DB::statement('DROP VIEW IF EXISTS v_installment_schedule_balances');
    }
};
