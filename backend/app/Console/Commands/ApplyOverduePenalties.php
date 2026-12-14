<?php

namespace App\Console\Commands;

use App\Models\InstallmentAccount;
use App\Models\User;
use App\Services\AuditService;
use App\Services\InstallmentService;
use App\Support\Decimal;
use App\Support\SystemPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ApplyOverduePenalties extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'collections:apply-penalties
                            {--dry-run : Simulate overdue penalty calculations without inserting adjustments}
                            {--branch= : Filter by specific branch ID}
                            {--as-of= : Reference date (YYYY-MM-DD) for grace period and penalty evaluation}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Apply automated late-payment penalties to overdue installment schedules using Interest & Penalty Policy settings';

    /**
     * Execute the console command.
     */
    public function handle(InstallmentService $installmentService, AuditService $auditService): int
    {
        $isDryRun = (bool) $this->option('dry-run');
        $branchFilter = $this->option('branch');
        $asOfOption = $this->option('as-of');

        if ($asOfOption) {
            $parsed = CarbonImmutable::createFromFormat('!Y-m-d', (string) $asOfOption);
            if (! $parsed || $parsed->format('Y-m-d') !== (string) $asOfOption) {
                $this->error('Invalid --as-of date format. Expected YYYY-MM-DD.');

                return Command::INVALID;
            }
            $asOfDate = $parsed->toDateString();
        } else {
            $asOfDate = now()->toDateString();
        }

        $actorId = DB::table('model_has_roles')
            ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->join('users', 'users.id', '=', 'model_has_roles.model_id')
            ->where('model_has_roles.model_type', User::class)
            ->whereIn('roles.name', ['Super Administrator', 'Company Administrator'])
            ->value('users.id')
            ?? DB::table('users')->orderBy('id')->value('id');

        if (! $actorId) {
            $this->error('No administrative user found for automated penalty attribution.');

            return Command::FAILURE;
        }

        $this->info("Scanning overdue installment schedules for late penalties [As Of: {$asOfDate}]...");
        if ($isDryRun) {
            $this->warn('Running in DRY-RUN mode: No penalty records will be persisted.');
        }

        $mode = SystemPolicy::get('penalty_mode', 'percentage');
        if (! in_array($mode, ['percentage', 'fixed', 'daily'], true)) {
            $mode = 'percentage';
        }

        $query = DB::table('v_installment_schedule_balances as s')
            ->join('installment_accounts as a', 'a.id', '=', 's.installment_account_id')
            ->where('a.status', 'active')
            ->where('s.outstanding', '>', 0)
            ->whereDate('s.due_date', '<', $asOfDate)
            ->select('s.*', 'a.document_number as agreement_no')
            ->orderBy('s.installment_account_id')
            ->orderBy('s.number');

        if ($branchFilter) {
            $query->where('s.branch_id', (int) $branchFilter);
        }

        $schedules = $query->get();
        if ($schedules->isEmpty()) {
            $this->info('No overdue unpaid installment schedules found.');

            return Command::SUCCESS;
        }

        $appliedCount = 0;
        $totalAccrued = 0.0;
        $rows = [];

        foreach ($schedules as $row) {
            $overdueBase = round(
                max(
                    0.0,
                    ((float) $row->principal - (float) $row->principal_paid)
                    + ((float) $row->interest - (float) $row->interest_paid)
                ),
                2
            );

            if ($overdueBase <= 0.0) {
                continue;
            }

            $grace = SystemPolicy::effectiveGraceElapsed((string) $row->due_date, $asOfDate);
            if ($grace['chargeable_days'] <= 0) {
                continue;
            }

            $targetPenalty = SystemPolicy::computeLatePenalty($overdueBase, (string) $row->due_date, $asOfDate);
            if ($targetPenalty <= 0.0) {
                continue;
            }

            $alreadyPenalized = (float) DB::table('schedule_adjustments as sa')
                ->join('installment_adjustments as ia', 'ia.id', '=', 'sa.installment_adjustment_id')
                ->where('sa.installment_schedule_id', $row->schedule_id)
                ->where('ia.type', 'penalty')
                ->whereIn('ia.status', ['approved', 'pending'])
                ->sum('sa.fee_debit');

            $delta = round($targetPenalty - $alreadyPenalized, 2);
            if ($delta < 0.01) {
                continue;
            }

            $deltaScaled = Decimal::scaled(number_format($delta, 2, '.', ''));
            if ($deltaScaled <= 0) {
                continue;
            }

            $amountStr = Decimal::format($deltaScaled);

            if (! $isDryRun) {
                DB::transaction(function () use (
                    $row,
                    $actorId,
                    $amountStr,
                    $targetPenalty,
                    $alreadyPenalized,
                    $grace,
                    $mode,
                    $asOfDate,
                    $installmentService,
                    $auditService
                ) {
                    $account = InstallmentAccount::whereKey($row->installment_account_id)
                        ->lockForUpdate()
                        ->first();
                    if (! $account || $account->status !== 'active') {
                        return;
                    }

                    // Re-check inside lock to remain strictly idempotent across concurrent runs
                    $lockedAlreadyPenalized = (float) DB::table('schedule_adjustments as sa')
                        ->join('installment_adjustments as ia', 'ia.id', '=', 'sa.installment_adjustment_id')
                        ->where('sa.installment_schedule_id', $row->schedule_id)
                        ->where('ia.type', 'penalty')
                        ->whereIn('ia.status', ['approved', 'pending'])
                        ->sum('sa.fee_debit');

                    $recomputedDelta = round($targetPenalty - $lockedAlreadyPenalized, 2);
                    if ($recomputedDelta < 0.01) {
                        return;
                    }

                    $finalAmountStr = Decimal::format(Decimal::scaled(number_format($recomputedDelta, 2, '.', '')));

                    $lines = DB::table('v_installment_schedule_balances')
                        ->where('installment_account_id', $account->id)
                        ->orderBy('number')
                        ->get()
                        ->all();

                    $basisHash = hash('sha256', json_encode([
                        'balance' => $installmentService->balance($account->id),
                        'lines' => $lines,
                    ], JSON_THROW_ON_ERROR));

                    $payload = [
                        'schedule_id' => (int) $row->schedule_id,
                        'amount' => $finalAmountStr,
                        'auto' => true,
                        'mode' => $mode,
                        'as_of' => $asOfDate,
                        'due_date' => (string) $row->due_date,
                        'days_overdue' => $grace['days_overdue'],
                        'chargeable_days' => $grace['chargeable_days'],
                        'target_penalty' => number_format($targetPenalty, 2, '.', ''),
                        'previously_penalized' => number_format($lockedAlreadyPenalized, 2, '.', ''),
                    ];

                    $now = now();
                    $adjId = DB::table('installment_adjustments')->insertGetId([
                        'installment_account_id' => $account->id,
                        'created_by' => $actorId,
                        'approved_by' => $actorId,
                        'type' => 'penalty',
                        'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
                        'basis_hash' => $basisHash,
                        'status' => 'approved',
                        'reason' => "Automated late penalty ({$mode}, {$grace['chargeable_days']} chargeable days overdue as of {$asOfDate})",
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);

                    DB::table('schedule_adjustments')->insert([
                        'installment_adjustment_id' => $adjId,
                        'installment_schedule_id' => $row->schedule_id,
                        'fee_debit' => $finalAmountStr,
                    ]);

                    DB::table('receivable_ledger')->insert([
                        'installment_account_id' => $account->id,
                        'installment_adjustment_id' => $adjId,
                        'debit' => $finalAmountStr,
                        'credit' => '0.00',
                        'type' => 'penalty',
                        'created_at' => $now,
                    ]);

                    $auditService->record(
                        $actorId,
                        (int) $account->branch_id,
                        'installments.penalty.auto_apply',
                        'installment_adjustment',
                        $adjId,
                        [
                            'account_id' => $account->id,
                            'schedule_id' => (int) $row->schedule_id,
                            'amount' => $finalAmountStr,
                            'as_of' => $asOfDate,
                            'mode' => $mode,
                        ]
                    );
                });
            }

            $appliedCount++;
            $totalAccrued += (float) $amountStr;
            $rows[] = [
                $row->agreement_no,
                "#{$row->number}",
                $row->due_date,
                $grace['chargeable_days'],
                "Rs. {$amountStr}",
            ];
        }

        if ($appliedCount > 0) {
            $this->table(['Agreement', 'Inst #', 'Due Date', 'Chargeable Days', 'Accrued Penalty'], $rows);
        }

        $actionVerb = $isDryRun ? 'Simulated' : 'Applied';
        $this->info("{$actionVerb} {$appliedCount} late penalty charge(s) totaling Rs. ".number_format($totalAccrued, 2).'.');

        return Command::SUCCESS;
    }
}
