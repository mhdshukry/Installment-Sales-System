<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('bank_accounts', 'last_reconciled_balance')) {
            Schema::table('bank_accounts', function (Blueprint $table) {
                $table->decimal('last_reconciled_balance', 18, 2)->nullable()->after('current_balance');
                $table->timestamp('last_reconciled_at')->nullable()->after('last_reconciled_balance');
                $table->string('last_reconciliation_reference', 100)->nullable()->after('last_reconciled_at');
            });
        }

        if (! Schema::hasColumn('bank_transactions', 'reconciled_at')) {
            Schema::table('bank_transactions', function (Blueprint $table) {
                $table->timestamp('reconciled_at')->nullable()->after('description');
                $table->unsignedBigInteger('reconciliation_id')->nullable()->after('reconciled_at');
            });
        }

        if (! Schema::hasTable('bank_reconciliations')) {
            Schema::create('bank_reconciliations', function (Blueprint $table) {
                $table->id();
                $table->foreignId('bank_account_id')->constrained('bank_accounts')->cascadeOnDelete();
                $table->unsignedBigInteger('branch_id')->index();
                $table->unsignedBigInteger('reconciled_by');
                $table->string('reference', 100);
                $table->date('statement_date');
                $table->decimal('book_balance', 18, 2);
                $table->decimal('statement_balance', 18, 2);
                $table->decimal('cleared_book_balance', 18, 2);
                $table->decimal('variance', 18, 2)->default(0);
                $table->string('adjustment_type', 30)->nullable();
                $table->decimal('adjustment_amount', 18, 2)->default(0);
                $table->text('matched_transaction_ids')->nullable();
                $table->text('statement_lines')->nullable();
                $table->text('notes')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_reconciliations');

        if (Schema::hasColumn('bank_transactions', 'reconciled_at')) {
            Schema::table('bank_transactions', function (Blueprint $table) {
                $table->dropColumn(['reconciled_at', 'reconciliation_id']);
            });
        }

        if (Schema::hasColumn('bank_accounts', 'last_reconciled_balance')) {
            Schema::table('bank_accounts', function (Blueprint $table) {
                $table->dropColumn([
                    'last_reconciled_balance',
                    'last_reconciled_at',
                    'last_reconciliation_reference',
                ]);
            });
        }
    }
};
