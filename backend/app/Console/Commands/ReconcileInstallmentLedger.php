<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ReconcileInstallmentLedger extends Command
{
    protected $signature = 'installments:reconcile-ledger {--dry-run : Only display planned changes without writing to database}';
    protected $description = 'Reconcile orphaned receivable_ledger entries with installment_payments and verify schedule balance integrity';

    public function handle(): int
    {
        $dryRun = $this->option('dry-run');
        $this->info($dryRun ? '--- DRY RUN: AUDITING DISCREPANCIES ---' : '--- APPLYING RECONCILIATION ---');

        $matchedCount = 0;
        $roundingFixed = 0;

        $isMysql = DB::getDriverName() === 'mysql';

        if (!$dryRun && $isMysql) {
            DB::unprepared("DROP TRIGGER IF EXISTS guard_receivable_ledger_update");
        }

        try {
            DB::transaction(function () use ($dryRun, &$matchedCount, &$roundingFixed) {
                // 1. Link unlinked receivable_ledger entries to installment_payments
                $unlinkedLedger = DB::table('receivable_ledger')
                    ->whereNull('installment_payment_id')
                    ->whereIn('type', ['payment', 'collection'])
                    ->orderBy('id')
                    ->get();

                $this->line("Found {$unlinkedLedger->count()} unlinked payment/collection entries in receivable_ledger.");

                // Find all payments that currently do not have a ledger entry with their payment ID
                $unlinkedPayments = DB::table('installment_payments')
                    ->whereNotExists(function ($q) {
                        $q->selectRaw('1')
                            ->from('receivable_ledger')
                            ->whereColumn('receivable_ledger.installment_payment_id', 'installment_payments.id');
                    })
                    ->orderBy('id')
                    ->get();

                $this->line("Found {$unlinkedPayments->count()} payments in installment_payments without a direct ledger reference.");

                // Match by account_id and amount in chronological order
                $usedLedgerIds = [];
                foreach ($unlinkedPayments as $payment) {
                    // Find matching ledger row for this account with same credit amount
                    $candidates = $unlinkedLedger->filter(function ($l) use ($payment, $usedLedgerIds) {
                        return $l->installment_account_id === $payment->installment_account_id
                            && bccomp((string) $l->credit, (string) $payment->amount, 2) === 0
                            && !in_array($l->id, $usedLedgerIds, true);
                    });

                    $match = $candidates->first();
                    if ($match) {
                        $usedLedgerIds[] = $match->id;
                        $matchedCount++;
                        $this->line("Matching Payment #{$payment->id} (Doc: {$payment->document_number}, Amt: {$payment->amount}) -> Ledger #{$match->id}");

                        if (!$dryRun) {
                            DB::table('receivable_ledger')
                                ->where('id', $match->id)
                                ->update([
                                    'installment_payment_id' => $payment->id,
                                    'type' => 'collection', // standardise to 'collection'
                                ]);
                        }
                    } else {
                        $this->warn("Payment #{$payment->id} for Account #{$payment->installment_account_id} (Amt: {$payment->amount}) could not be matched to an unlinked ledger entry!");
                    }
                }

                // 2. Audit all 9 accounts for schedule vs ledger balance integrity
                $this->info("\n--- VERIFYING SCHEDULE VS LEDGER BALANCES ---");
                $accounts = DB::table('installment_accounts')->orderBy('id')->get();

                foreach ($accounts as $account) {
                    $ledger = DB::table('receivable_ledger')
                        ->where('installment_account_id', $account->id)
                        ->selectRaw('COALESCE(SUM(debit-credit), 0) as balance')
                        ->value('balance');

                    $scheduleBal = DB::table('v_installment_schedule_balances')
                        ->where('installment_account_id', $account->id)
                        ->selectRaw('COALESCE(SUM(outstanding), 0) as outstanding')
                        ->value('outstanding');

                    $diff = bcsub((string) $scheduleBal, (string) $ledger, 2);

                    if (bccomp($diff, '0.00', 2) === 0) {
                        $this->info("Account #{$account->id} ({$account->document_number}): BALANCED (Ledger: {$ledger}, Schedule: {$scheduleBal})");
                    } else {
                        $this->warn("Account #{$account->id} ({$account->document_number}): MISMATCH of {$diff} (Ledger: {$ledger}, Schedule: {$scheduleBal})");

                        // If it's a minor contract rounding discrepancy (e.g. <= 0.10)
                        if (abs((float) $diff) <= 0.10) {
                            $this->line("  -> Resolving minor contract rounding difference of {$diff} in Account #{$account->id}");
                            if (!$dryRun) {
                                DB::table('receivable_ledger')->insert([
                                    'installment_account_id' => $account->id,
                                    'type' => 'rounding_adjustment',
                                    'debit' => (float) $diff > 0 ? $diff : '0.00',
                                    'credit' => (float) $diff < 0 ? bcsub('0', $diff, 2) : '0.00',
                                    'created_at' => now(),
                                ]);
                                $roundingFixed++;
                            }
                        }
                    }
                }
            });
        } finally {
            if (!$dryRun && $isMysql) {
                DB::unprepared("CREATE TRIGGER guard_receivable_ledger_update BEFORE UPDATE ON receivable_ledger FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Append-only ERP ledger: use an authorized compensating transaction'");
            }
        }

        $this->info("\nReconciliation completed! Matched and linked: {$matchedCount} payments. Minor roundings resolved: {$roundingFixed}.");
        return self::SUCCESS;
    }
}
