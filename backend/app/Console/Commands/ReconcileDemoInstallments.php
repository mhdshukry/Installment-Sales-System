<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ReconcileDemoInstallments extends Command
{
    protected $signature = 'installments:reconcile-demo-rounding {--apply : Apply verified demo rounding corrections}';
    protected $description = 'Reconcile small demo contract rounding differences without rewriting payment history';

    public function handle(): int
    {
        DB::transaction(function () {
            foreach (DB::table('installment_accounts')->lockForUpdate()->get() as $account) {
                $terms = json_decode($account->terms, true);
                // This legacy demo seeder used version=1 and rounded every installment equally.
                if (($terms['version'] ?? null) !== 1) continue;
                $schedule = DB::table('installment_schedules')->where('installment_account_id', $account->id)
                    ->selectRaw('SUM(principal) AS principal, SUM(interest) AS interest')->first();
                $principalDelta = bcsub((string) $schedule->principal, (string) $account->principal, 2);
                $interestDelta = bcsub((string) $schedule->interest, (string) $account->interest, 2);
                $delta = bcadd($principalDelta, $interestDelta, 2);
                $ledger = DB::table('receivable_ledger')->where('installment_account_id', $account->id)->sum(DB::raw('debit-credit'));
                $outstanding = DB::table('v_installment_schedule_balances')->where('installment_account_id', $account->id)->sum('outstanding');
                if (bccomp($delta, '0', 2) === 0) continue;
                // Never conceal missing payments or unrelated adjustment discrepancies.
                if (abs((float) $principalDelta) > .10 || abs((float) $interestDelta) > .10
                    || bccomp(bcsub((string) $outstanding, (string) $ledger, 2), $delta, 2) !== 0) {
                    $this->warn("Account {$account->id}: requires separate investigation");
                    continue;
                }
                $this->line("Account {$account->id}: contract rounding {$delta}");
                if (! $this->option('apply')) continue;
                DB::table('receivable_ledger')->insert([
                    'installment_account_id' => $account->id, 'type' => 'rounding_adjustment',
                    'debit' => (float) $delta > 0 ? $delta : '0.00',
                    'credit' => (float) $delta < 0 ? bcsub('0', $delta, 2) : '0.00', 'created_at' => now(),
                ]);
                DB::table('installment_accounts')->where('id', $account->id)->update([
                    'principal' => $schedule->principal, 'interest' => $schedule->interest, 'updated_at' => now(),
                ]);
            }
        });
        return self::SUCCESS;
    }
}
