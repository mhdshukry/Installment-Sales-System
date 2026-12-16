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
        $defaults = \App\Http\Controllers\Api\SystemSettingsController::getDefaults();
        $storedSettings = DB::table('system_settings')->pluck('value', 'key')->all();
        $settings = array_merge($defaults, $storedSettings);

        $graceDays = max(1, (int) ($settings['grace_period_days'] ?? 7));
        $escalateDays = max($graceDays * 2, 14);
        $smsOnArrears = ($settings['sms_on_arrears'] ?? '1') === '1';
        $supportPhone = (string) ($settings['support_phone'] ?? 'Hotline');
        $overdueTemplate = DB::table('sms_templates')->where('code', 'overdue')->where('active', 1)->value('body');

        $today = Carbon::today()->toDateString();
        $in3Days = Carbon::today()->addDays(3)->toDateString();
        $overdueGrace = Carbon::today()->subDays($graceDays)->toDateString();
        $overdueEscalation = Carbon::today()->subDays($escalateDays)->toDateString();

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

        // 3. Arrears after configured Grace Period Days
        $overdue7 = $smsOnArrears ? (clone $baseQuery)
            ->whereDate('s.due_date', '=', $overdueGrace)
            ->select('s.*', 'c.name as customer_name', 'c.phone as customer_phone', 'a.document_number as agreement_no')
            ->get() : collect();

        // 4. Critical Arrears Escalation (Guarantor Alert)
        $overdue14 = $smsOnArrears ? (clone $baseQuery)
            ->whereDate('s.due_date', '=', $overdueEscalation)
            ->select('s.*', 'c.name as customer_name', 'c.phone as customer_phone', 'a.document_number as agreement_no')
            ->get() : collect();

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
                        'name' => $row->customer_name,
                        'customer_name' => $row->customer_name,
                        'account' => $row->agreement_no,
                        'agreement_no' => $row->agreement_no,
                        'schedule_no' => $row->number,
                        'amount' => number_format((float) $row->outstanding, 2),
                        'amount_due' => number_format((float) $row->outstanding, 2),
                        'due_date' => $row->due_date,
                        'support_phone' => $supportPhone,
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
                        'name' => $row->customer_name,
                        'customer_name' => $row->customer_name,
                        'account' => $row->agreement_no,
                        'agreement_no' => $row->agreement_no,
                        'schedule_no' => $row->number,
                        'amount' => number_format((float) $row->outstanding, 2),
                        'amount_due' => number_format((float) $row->outstanding, 2),
                        'due_date' => $row->due_date,
                        'support_phone' => $supportPhone,
                    ]
                );
            }
            $enqueuedDueToday++;
        }

        // Process Tier 3: Overdue Arrears Notice using saved 'overdue' template if available
        foreach ($overdue7 as $row) {
            $eventKey = "sms-overdue-grace-sched-{$row->schedule_id}-{$today}";
            if (!$isDryRun) {
                $renderedMessage = $overdueTemplate
                    ? strtr($overdueTemplate, [
                        '{{name}}' => (string) $row->customer_name,
                        '{{amount}}' => number_format((float) $row->outstanding, 2),
                        '{{account}}' => (string) $row->agreement_no,
                        '{{support_phone}}' => $supportPhone,
                    ])
                    : null;
                $smsService->enqueue(
                    $eventKey,
                    (int) $row->branch_id,
                    (int) $row->customer_id,
                    'overdue',
                    array_filter([
                        'phone' => $row->customer_phone,
                        'name' => $row->customer_name,
                        'customer_name' => $row->customer_name,
                        'account' => $row->agreement_no,
                        'agreement_no' => $row->agreement_no,
                        'schedule_no' => $row->number,
                        'overdue_days' => $graceDays,
                        'amount' => number_format((float) $row->outstanding, 2),
                        'amount_due' => number_format((float) $row->outstanding, 2),
                        'due_date' => $row->due_date,
                        'support_phone' => $supportPhone,
                        'message' => $renderedMessage,
                    ], fn ($v) => $v !== null)
                );
            }
            $enqueuedOverdue7++;
        }

        // Process Tier 4: Critical Escalation (Guarantor Alert)
        foreach ($overdue14 as $row) {
            $eventKey = "sms-overdue-esc-sched-{$row->schedule_id}-{$today}";
            if (!$isDryRun) {
                $smsService->enqueue(
                    $eventKey,
                    (int) $row->branch_id,
                    (int) $row->customer_id,
                    'overdue',
                    [
                        'phone' => $row->customer_phone,
                        'name' => $row->customer_name,
                        'customer_name' => $row->customer_name,
                        'account' => $row->agreement_no,
                        'agreement_no' => $row->agreement_no,
                        'schedule_no' => $row->number,
                        'overdue_days' => $escalateDays,
                        'amount' => number_format((float) $row->outstanding, 2),
                        'amount_due' => number_format((float) $row->outstanding, 2),
                        'due_date' => $row->due_date,
                        'support_phone' => $supportPhone,
                        'escalated_guarantor_alert' => true,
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
                ["Tier 3: {$graceDays}-Day Overdue Arrears Notice", $overdueGrace, $overdue7->count(), $enqueuedOverdue7],
                ["Tier 4: {$escalateDays}-Day Overdue & Guarantor Escalation", $overdueEscalation, $overdue14->count(), $enqueuedOverdue14],
            ]
        );

        $totalDispatched = $enqueuedUpcoming + $enqueuedDueToday + $enqueuedOverdue7 + $enqueuedOverdue14;
        $this->info("Completed automated collection notifications. Total records processed: {$totalDispatched}.");

        return Command::SUCCESS;
    }
}
