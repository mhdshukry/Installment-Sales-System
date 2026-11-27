<?php

namespace App\Console\Commands;

use App\Models\Customer;
use App\Models\InstallmentAccount;
use App\Services\SmsOutboxService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class SendDueReminders extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'collections:notify-due 
                            {--dry-run : Simulate and display notification batches without inserting records}
                            {--branch= : Filter by specific branch ID}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Scan installment schedules and dispatch automated SMS collection reminders & arrears alerts';

    /**
     * Execute the console command.
     */
    public function handle(SmsOutboxService $smsService): int
    {
        $today = Carbon::today()->toDateString();
        $in3Days = Carbon::today()->addDays(3)->toDateString();
        $overdue7Days = Carbon::today()->subDays(7)->toDateString();
        $overdue14Days = Carbon::today()->subDays(14)->toDateString();

        $isDryRun = (bool) $this->option('dry-run');
        $branchFilter = $this->option('branch');

        $this->info("Scanning installment schedules for collection reminders [Base Date: {$today}]...");

        if ($isDryRun) {
            $this->warn('Running in DRY-RUN mode: No messages will be inserted into sms_outbox.');
        }

        // Base query for unpaid schedules from the active database view
        $baseQuery = DB::table('v_installment_schedule_balances as s')
            ->join('installment_accounts as a', 'a.id', '=', 's.installment_account_id')
            ->join('customers as c', 'c.id', '=', 's.customer_id')
            ->where('s.outstanding', '>', 0)
            ->where('a.status', 'active');

        if ($branchFilter) {
            $baseQuery->where('s.branch_id', $branchFilter);
        }

        // 1. Upcoming in 3 Days
        $upcoming = (clone $baseQuery)
            ->whereDate('s.due_date', '=', $in3Days)
            ->select('s.*', 'c.name as customer_name', 'c.phone as customer_phone', 'a.document_number as agreement_no')
            ->get();

        // 2. Due Today
        $dueToday = (clone $baseQuery)
            ->whereDate('s.due_date', '=', $today)
            ->select('s.*', 'c.name as customer_name', 'c.phone as customer_phone', 'a.document_number as agreement_no')
            ->get();

        // 3. Arrears: 7 Days Overdue
        $overdue7 = (clone $baseQuery)
            ->whereDate('s.due_date', '=', $overdue7Days)
            ->select('s.*', 'c.name as customer_name', 'c.phone as customer_phone', 'a.document_number as agreement_no')
            ->get();

        // 4. Critical Arrears: 14 Days Overdue (Guarantor Alert)
        $overdue14 = (clone $baseQuery)
            ->whereDate('s.due_date', '=', $overdue14Days)
            ->select('s.*', 'c.name as customer_name', 'c.phone as customer_phone', 'a.document_number as agreement_no')
            ->get();

        $enqueuedUpcoming = 0;
        $enqueuedDueToday = 0;
        $enqueuedOverdue7 = 0;
        $enqueuedOverdue14 = 0;

        // Process Tier 1: 3-Day Upcoming
        foreach ($upcoming as $row) {
            $eventKey = "sms-upcoming-sched-{$row->schedule_id}-{$today}";
            if (!$isDryRun) {
                $smsService->enqueue(
                    $eventKey,
                    (int) $row->branch_id,
                    (int) $row->customer_id,
                    'installment_upcoming_reminder',
                    [
                        'customer_name' => $row->customer_name,
                        'agreement_no' => $row->agreement_no,
                        'schedule_no' => $row->number,
                        'amount_due' => (float) $row->outstanding,
                        'due_date' => $row->due_date,
                    ]
                );
            }
            $enqueuedUpcoming++;
        }

        // Process Tier 2: Due Today
        foreach ($dueToday as $row) {
            $eventKey = "sms-duetoday-sched-{$row->schedule_id}-{$today}";
            if (!$isDryRun) {
                $smsService->enqueue(
                    $eventKey,
                    (int) $row->branch_id,
                    (int) $row->customer_id,
                    'installment_due_today',
                    [
                        'customer_name' => $row->customer_name,
                        'agreement_no' => $row->agreement_no,
                        'schedule_no' => $row->number,
                        'amount_due' => (float) $row->outstanding,
                        'due_date' => $row->due_date,
                    ]
                );
            }
            $enqueuedDueToday++;
        }

        // Process Tier 3: 7-Day Overdue Arrears Notice
        foreach ($overdue7 as $row) {
            $eventKey = "sms-overdue7-sched-{$row->schedule_id}-{$today}";
            if (!$isDryRun) {
                $smsService->enqueue(
                    $eventKey,
                    (int) $row->branch_id,
                    (int) $row->customer_id,
                    'installment_overdue_notice',
                    [
                        'customer_name' => $row->customer_name,
                        'agreement_no' => $row->agreement_no,
                        'schedule_no' => $row->number,
                        'overdue_days' => 7,
                        'amount_due' => (float) $row->outstanding,
                        'due_date' => $row->due_date,
                    ]
                );
            }
            $enqueuedOverdue7++;
        }

        // Process Tier 4: 14-Day Critical Overdue (Also Alert Registered Guarantors)
        foreach ($overdue14 as $row) {
            $eventKey = "sms-overdue14-sched-{$row->schedule_id}-{$today}";
            if (!$isDryRun) {
                $smsService->enqueue(
                    $eventKey,
                    (int) $row->branch_id,
                    (int) $row->customer_id,
                    'installment_overdue_guarantor_alert',
                    [
                        'customer_name' => $row->customer_name,
                        'agreement_no' => $row->agreement_no,
                        'schedule_no' => $row->number,
                        'overdue_days' => 14,
                        'amount_due' => (float) $row->outstanding,
                        'due_date' => $row->due_date,
                    ]
                );
            }
            $enqueuedOverdue14++;
        }

        // Display results table
        $this->newLine();
        $this->table(
            ['Notification Tier', 'Target Due Date', 'Eligible Schedules', 'Dispatched / Enqueued'],
            [
                ['Tier 1: 3-Day Upcoming Reminder', $in3Days, $upcoming->count(), $enqueuedUpcoming],
                ['Tier 2: Due Today Notice', $today, $dueToday->count(), $enqueuedDueToday],
                ['Tier 3: 7-Day Overdue Arrears Notice', $overdue7Days, $overdue7->count(), $enqueuedOverdue7],
                ['Tier 4: 14-Day Overdue & Guarantor Escalation', $overdue14Days, $overdue14->count(), $enqueuedOverdue14],
            ]
        );

        $totalDispatched = $enqueuedUpcoming + $enqueuedDueToday + $enqueuedOverdue7 + $enqueuedOverdue14;
        $this->info("Completed automated collection notifications. Total records processed: {$totalDispatched}.");

        return Command::SUCCESS;
    }
}
