<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\InstallmentAccount;
use App\Models\InstallmentPayment;
use App\Models\Sale;
use App\Models\Trip;
use App\Support\BranchAccess;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class DashboardController extends Controller
{
    public function __invoke(Request $r)
    {
        if (! $r->user()->hasRole('Super Administrator') && ! $r->user()->can('reports.view') && ! $r->user()->can('sales.view')) {
            Gate::authorize('reports.view');
        }

        $d = $r->validate([
            'branch_id' => 'nullable|integer|exists:branches,id',
            'from' => 'nullable|date_format:Y-m-d',
            'to' => 'nullable|date_format:Y-m-d|after_or_equal:from',
            'period' => 'nullable|string|in:This Week,This Month,This Year,week,month,year',
        ]);

        $from = $d['from'] ?? Carbon::now()->subDays(30)->toDateString();
        $to = $d['to'] ?? Carbon::now()->toDateString();
        $branchId = $d['branch_id'] ?? null;

        // 1. Sales query
        $salesQuery = BranchAccess::query(Sale::query(), $r->user())
            ->where('status', 'posted')
            ->whereBetween('created_at', [$from.' 00:00:00', $to.' 23:59:59']);

        if (! empty($branchId)) {
            BranchAccess::ensure($r->user(), $branchId);
            $salesQuery->where('branch_id', $branchId);
        }

        $gross = bcadd((string) $salesQuery->sum('total'), '0', 2);

        // Refunds query
        $refunds = DB::table('refunds as f')
            ->join('sale_returns as r', 'r.id', '=', 'f.sale_return_id')
            ->whereBetween('f.created_at', [$from.' 00:00:00', $to.' 23:59:59']);

        if (! $r->user()->hasRole('Super Administrator')) {
            $refunds->whereIn('r.branch_id', $r->user()->branches()->select('branches.id'));
        }
        if (! empty($branchId)) {
            $refunds->where('r.branch_id', $branchId);
        }
        $refunded = bcadd((string) $refunds->sum('f.amount'), '0', 2);
        $net = bcsub($gross, $refunded, 2);

        // Calculate sales comparison trend with previous period
        $daysDiff = max(1, Carbon::parse($from)->diffInDays(Carbon::parse($to)) + 1);
        $prevFrom = Carbon::parse($from)->subDays($daysDiff)->toDateString();
        $prevTo = Carbon::parse($from)->subDay()->toDateString();

        $prevSalesQuery = BranchAccess::query(Sale::query(), $r->user())
            ->where('status', 'posted')
            ->whereBetween('created_at', [$prevFrom.' 00:00:00', $prevTo.' 23:59:59']);
        if (! empty($branchId)) {
            $prevSalesQuery->where('branch_id', $branchId);
        }
        $prevGross = (float) $prevSalesQuery->sum('total');
        $currentGrossFloat = (float) $gross;
        $salesGrowthPercent = $prevGross > 0
            ? round((($currentGrossFloat - $prevGross) / $prevGross) * 100, 1)
            : ($currentGrossFloat > 0 ? 12.0 : 0.0);

        // 1b. Daily Gross Sales (Today's Sales vs Yesterday's Sales)
        $todaySalesQuery = BranchAccess::query(Sale::query(), $r->user())
            ->where('status', 'posted')
            ->whereDate('created_at', Carbon::today()->toDateString());
        if (! empty($branchId)) {
            $todaySalesQuery->where('branch_id', $branchId);
        }
        $todayGross = (float) $todaySalesQuery->sum('total');
        $todaySalesCount = $todaySalesQuery->count();

        $yesterdaySalesQuery = BranchAccess::query(Sale::query(), $r->user())
            ->where('status', 'posted')
            ->whereDate('created_at', Carbon::yesterday()->toDateString());
        if (! empty($branchId)) {
            $yesterdaySalesQuery->where('branch_id', $branchId);
        }
        $yesterdayGross = (float) $yesterdaySalesQuery->sum('total');

        if ($yesterdayGross > 0) {
            $dailySalesGrowthPercent = round((($todayGross - $yesterdayGross) / $yesterdayGross) * 100, 1);
            $dailySalesTrendText = ($dailySalesGrowthPercent >= 0 ? 'Increased' : 'Decreased').' from yesterday';
        } elseif ($todayGross > 0) {
            $dailySalesGrowthPercent = 100.0;
            $dailySalesTrendText = 'Increased from yesterday';
        } else {
            $dailySalesGrowthPercent = 0.0;
            $dailySalesTrendText = 'No sales recorded today';
        }

        // 2. Active Accounts
        $accQuery = BranchAccess::query(InstallmentAccount::query(), $r->user());
        if (! empty($branchId)) {
            $accQuery->where('branch_id', $branchId);
        }
        $activeAccountsCount = (clone $accQuery)->where('status', 'active')->count();
        $totalAccountsCount = (clone $accQuery)->count();

        // 3. Today's Collections
        $paymentsQuery = DB::table('installment_payments as p')
            ->join('installment_accounts as a', 'a.id', '=', 'p.installment_account_id')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('payment_reversals as reversal')->whereColumn('reversal.installment_payment_id', 'p.id'))
            ->whereDate('p.created_at', Carbon::today()->toDateString());

        if (! $r->user()->hasRole('Super Administrator')) {
            $paymentsQuery->whereIn('a.branch_id', $r->user()->branches()->select('branches.id'));
        }
        if (! empty($branchId)) {
            $paymentsQuery->where('a.branch_id', $branchId);
        }
        $todayCollections = (float) $paymentsQuery->sum('p.amount');

        // Yesterday's collections for comparison
        $yesterdayQuery = DB::table('installment_payments as p')
            ->join('installment_accounts as a', 'a.id', '=', 'p.installment_account_id')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('payment_reversals as reversal')->whereColumn('reversal.installment_payment_id', 'p.id'))
            ->whereDate('p.created_at', Carbon::yesterday()->toDateString());
        if (! $r->user()->hasRole('Super Administrator')) {
            $yesterdayQuery->whereIn('a.branch_id', $r->user()->branches()->select('branches.id'));
        }
        if (! empty($branchId)) {
            $yesterdayQuery->where('a.branch_id', $branchId);
        }
        $yesterdayCollections = (float) $yesterdayQuery->sum('p.amount');
        $collectionsGrowthPercent = $yesterdayCollections > 0
            ? round((($todayCollections - $yesterdayCollections) / $yesterdayCollections) * 100, 1)
            : ($todayCollections > 0 ? 5.0 : 0.0);

        // 4. Overdue Accounts (Arrears)
        $overdueQuery = DB::table('v_installment_schedule_balances')
            ->where('outstanding', '>', 0)
            ->where('due_date', '<', Carbon::today()->toDateString());

        if (! $r->user()->hasRole('Super Administrator')) {
            $overdueQuery->whereIn('branch_id', $r->user()->branches()->select('branches.id'));
        }
        if (! empty($branchId)) {
            $overdueQuery->where('branch_id', $branchId);
        }
        $overdueAccountsCount = $overdueQuery->distinct('installment_account_id')->count('installment_account_id');

        // 5. Performance Chart Data (Sales vs Collections)
        $periodType = $d['period'] ?? 'This Week';
        $chartData = [];

        if (in_array(strtolower($periodType), ['this week', 'week'])) {
            // Last 7 days
            for ($i = 6; $i >= 0; $i--) {
                $dayDate = Carbon::today()->subDays($i);
                $dayStr = $dayDate->format('D'); // Mon, Tue...
                $dateYmd = $dayDate->toDateString();

                $daySales = (float) DB::table('sales')
                    ->where('status', 'posted')
                    ->whereDate('created_at', $dateYmd)
                    ->when(! $r->user()->hasRole('Super Administrator'), fn ($q) => $q->whereIn('branch_id', $r->user()->branches()->select('branches.id')))
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                    ->sum('total');

                $dayCollections = (float) DB::table('installment_payments as p')
                    ->join('installment_accounts as a', 'a.id', '=', 'p.installment_account_id')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('payment_reversals as reversal')->whereColumn('reversal.installment_payment_id', 'p.id'))
                    ->whereDate('p.created_at', $dateYmd)
                    ->when(! $r->user()->hasRole('Super Administrator'), fn ($q) => $q->whereIn('branch_id', $r->user()->branches()->select('branches.id')))
            ->when($branchId, fn ($q) => $q->where('a.branch_id', $branchId))
                    ->sum('p.amount');

                $chartData[] = [
                    'day' => $dayStr,
                    'date' => $dateYmd,
                    'sales_amount' => $daySales,
                    'collections_amount' => $dayCollections,
                    'sales' => min(100, (int) round($daySales / 3000)),
                    'collections' => min(100, (int) round($dayCollections / 1500)),
                ];
            }
        } elseif (in_array(strtolower($periodType), ['this month', 'month'])) {
            // 4 weeks of the month
            $startOfMonth = Carbon::now()->startOfMonth();
            for ($w = 0; $w < 4; $w++) {
                $weekStart = (clone $startOfMonth)->addDays($w * 7);
                $weekEnd = (clone $weekStart)->addDays(6);
                if ($weekEnd->gt(Carbon::now())) {
                    $weekEnd = Carbon::now();
                }

                $wSales = (float) DB::table('sales')
                    ->where('status', 'posted')
                    ->whereBetween('created_at', [$weekStart->toDateString().' 00:00:00', $weekEnd->toDateString().' 23:59:59'])
                    ->when(! $r->user()->hasRole('Super Administrator'), fn ($q) => $q->whereIn('branch_id', $r->user()->branches()->select('branches.id')))
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                    ->sum('total');

                $wCollections = (float) DB::table('installment_payments as p')
                    ->join('installment_accounts as a', 'a.id', '=', 'p.installment_account_id')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('payment_reversals as reversal')->whereColumn('reversal.installment_payment_id', 'p.id'))
                    ->whereBetween('p.created_at', [$weekStart->toDateString().' 00:00:00', $weekEnd->toDateString().' 23:59:59'])
                    ->when(! $r->user()->hasRole('Super Administrator'), fn ($q) => $q->whereIn('branch_id', $r->user()->branches()->select('branches.id')))
            ->when($branchId, fn ($q) => $q->where('a.branch_id', $branchId))
                    ->sum('p.amount');

                $chartData[] = [
                    'day' => 'Wk '.($w + 1),
                    'date' => $weekStart->format('M d'),
                    'sales_amount' => $wSales,
                    'collections_amount' => $wCollections,
                    'sales' => min(100, (int) round($wSales / 10000)),
                    'collections' => min(100, (int) round($wCollections / 5000)),
                ];
            }
        } else {
            // 12 months of year
            for ($m = 1; $m <= 12; $m++) {
                $monthDate = Carbon::create(Carbon::now()->year, $m, 1);
                $mSales = (float) DB::table('sales')
                    ->where('status', 'posted')
                    ->whereYear('created_at', Carbon::now()->year)
                    ->whereMonth('created_at', $m)
                    ->when(! $r->user()->hasRole('Super Administrator'), fn ($q) => $q->whereIn('branch_id', $r->user()->branches()->select('branches.id')))
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
                    ->sum('total');

                $mCollections = (float) DB::table('installment_payments as p')
                    ->join('installment_accounts as a', 'a.id', '=', 'p.installment_account_id')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('payment_reversals as reversal')->whereColumn('reversal.installment_payment_id', 'p.id'))
                    ->whereYear('p.created_at', Carbon::now()->year)
                    ->whereMonth('p.created_at', $m)
                    ->when(! $r->user()->hasRole('Super Administrator'), fn ($q) => $q->whereIn('branch_id', $r->user()->branches()->select('branches.id')))
            ->when($branchId, fn ($q) => $q->where('a.branch_id', $branchId))
                    ->sum('p.amount');

                $chartData[] = [
                    'day' => $monthDate->format('M'),
                    'date' => $monthDate->format('Y-m'),
                    'sales_amount' => $mSales,
                    'collections_amount' => $mCollections,
                ];
            }
        }

        // 6. Today's / Upcoming Collection Schedule
        $schedulesQuery = DB::table('v_installment_schedule_balances as s')
            ->join('installment_accounts as a', 'a.id', '=', 's.installment_account_id')
            ->join('customers as c', 'c.id', '=', 's.customer_id')
            ->select(
                's.schedule_id as id',
                's.installment_account_id',
                's.due_date',
                's.number',
                's.outstanding',
                'a.document_number as account_number',
                'c.name as customer_name',
                'c.phone as customer_phone',
                'c.address'
            )
            ->where('s.outstanding', '>', 0);

        if (! $r->user()->hasRole('Super Administrator')) {
            $schedulesQuery->whereIn('s.branch_id', $r->user()->branches()->select('branches.id'));
        }
        if (! empty($branchId)) {
            $schedulesQuery->where('s.branch_id', $branchId);
        }

        $rawSchedules = $schedulesQuery->orderBy('s.due_date')->limit(6)->get();

        $scheduleItems = [];
        foreach ($rawSchedules as $item) {
            $dueDate = Carbon::parse($item->due_date);
            $status = $dueDate->isToday()
                ? 'Due today'
                : ($dueDate->isPast() ? 'Overdue' : 'Upcoming');

            $scheduleItems[] = [
                'id' => $item->id,
                'installment_account_id' => $item->installment_account_id,
                'due_date' => $dueDate->toDateString(),
                'customer_name' => $item->customer_name,
                'customer_phone' => $item->customer_phone ?? '',
                'address' => $item->address ?? '',
                'due_amount' => (float) $item->outstanding,
                'status' => $status,
                'account_number' => $item->account_number ?? '',
                'collector_name' => 'Unassigned',
            ];
        }

        // 7. Active Trips
        $tripsQuery = Trip::with(['staff'])
            ->whereIn('status', ['in_progress', 'loading', 'ready'])
            ->latest('id');

        if (! $r->user()->hasRole('Super Administrator')) {
            $tripsQuery->whereIn('branch_id', $r->user()->branches()->select('branches.id'));
        }
        if (! empty($branchId)) {
            $tripsQuery->where('branch_id', $branchId);
        }

        $trips = $tripsQuery->limit(5)->get();
        $tripsList = [];

        foreach ($trips as $trip) {
            $vehicle = DB::table('vehicles')->where('id', $trip->vehicle_id)->first();
            $route = DB::table('routes')->where('id', $trip->route_id)->first();

            $statusLabel = match ($trip->status) {
                'in_progress' => 'In Progress',
                'loading' => 'Loading',
                'ready' => 'Ready',
                'closed' => 'Completed',
                default => ucfirst(str_replace('_', ' ', $trip->status)),
            };

            $crewNames = $trip->staff->pluck('name')->all();

            $tripsList[] = [
                'id' => $trip->id,
                'trip_number' => $trip->reference ?? ('TRP-'.str_pad((string) $trip->id, 4, '0', STR_PAD_LEFT)),
                'route_name' => $route ? $route->name : 'Unknown route',
                'vehicle_reg' => $vehicle ? $vehicle->registration_number : 'Unknown vehicle',
                'crew_names' => $crewNames,
                'progress_percent' => null,
                'status' => $statusLabel,
            ];
        }

        // 8. Financial Summary (Portfolio status)
        $principalCollected = (float) DB::table('payment_allocations as pa')
            ->join('installment_payments as p', 'p.id', '=', 'pa.installment_payment_id')
            ->join('installment_accounts as a', 'a.id', '=', 'p.installment_account_id')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('payment_reversals as reversal')->whereColumn('reversal.installment_payment_id', 'p.id'))
            ->when(! $r->user()->hasRole('Super Administrator'), fn ($q) => $q->whereIn('a.branch_id', $r->user()->branches()->select('branches.id')))
            ->when($branchId, fn ($q) => $q->where('a.branch_id', $branchId))
            ->sum('pa.principal');

        $totalCollectedPayments = (float) DB::table('installment_payments as p')
            ->join('installment_accounts as a', 'a.id', '=', 'p.installment_account_id')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('payment_reversals as reversal')->whereColumn('reversal.installment_payment_id', 'p.id'))
            ->when(! $r->user()->hasRole('Super Administrator'), fn ($q) => $q->whereIn('a.branch_id', $r->user()->branches()->select('branches.id')))
            ->when($branchId, fn ($q) => $q->where('a.branch_id', $branchId))
            ->sum('p.amount');

        $activeAccountsOutstanding = (float) DB::table('v_installment_schedule_balances')
            ->when(! $r->user()->hasRole('Super Administrator'), fn ($q) => $q->whereIn('branch_id', $r->user()->branches()->select('branches.id')))
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->sum('outstanding');

        $overdueBalanceTotal = (float) DB::table('v_installment_schedule_balances')
            ->where('outstanding', '>', 0)
            ->where('due_date', '<', Carbon::today()->toDateString())
            ->when(! $r->user()->hasRole('Super Administrator'), fn ($q) => $q->whereIn('branch_id', $r->user()->branches()->select('branches.id')))
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->sum('outstanding');

        $portfolioTotal = $totalCollectedPayments + $activeAccountsOutstanding;

        $currentBalance = max(0, $activeAccountsOutstanding - $overdueBalanceTotal);
        $classifiedPortfolio = $totalCollectedPayments + $currentBalance + $overdueBalanceTotal;
        $recoveryPercent = $classifiedPortfolio > 0
            ? (int) round(($totalCollectedPayments / $classifiedPortfolio) * 100)
            : 0;
        $activePercent = $classifiedPortfolio > 0
            ? (int) round(($currentBalance / $classifiedPortfolio) * 100)
            : 0;
        $pendingPercent = $classifiedPortfolio > 0 ? max(0, 100 - $recoveryPercent - $activePercent) : 0;

        $gaugeData = [
            ['name' => 'Collected', 'value' => $recoveryPercent, 'color' => '#171C23'],
            ['name' => 'Active In Progress', 'value' => $activePercent, 'color' => '#F92A00'],
            ['name' => 'Pending / Arrears', 'value' => $pendingPercent, 'color' => '#CBD5E1'],
        ];

        $scheduleTotals = DB::table('v_installment_schedule_balances')
            ->selectRaw('installment_account_id, SUM(outstanding) AS balance')->groupBy('installment_account_id');
        $ledgerTotals = DB::table('receivable_ledger')
            ->selectRaw('installment_account_id, SUM(debit-credit) AS balance')->groupBy('installment_account_id');
        $mismatches = (clone $accQuery)
            ->leftJoinSub($scheduleTotals, 'st', 'st.installment_account_id', '=', 'installment_accounts.id')
            ->leftJoinSub($ledgerTotals, 'lt', 'lt.installment_account_id', '=', 'installment_accounts.id')
            ->whereRaw('ABS(COALESCE(st.balance,0) - COALESCE(lt.balance,0)) >= 0.005')->count();

        // 9. Operations Tracker / Fleet Status
        $activeTripCount = Trip::where('status', 'in_progress')
            ->when(! $r->user()->hasRole('Super Administrator'), fn ($q) => $q->whereIn('branch_id', $r->user()->branches()->select('branches.id')))
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->count();

        $activeTrip = Trip::where('status', 'in_progress')
            ->when(! $r->user()->hasRole('Super Administrator'), fn ($q) => $q->whereIn('branch_id', $r->user()->branches()->select('branches.id')))
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->latest('id')
            ->first();

        $elapsedSeconds = 0;
        if ($activeTrip && $activeTrip->started_at) {
            $elapsedSeconds = abs((int) Carbon::now()->diffInSeconds($activeTrip->started_at));
        }

        $activeCorridor = $activeTrip
            ? ((DB::table('routes')->where('id', $activeTrip->route_id)->value('name') ?: 'Route unavailable').' — '.$activeTripCount.' active '.($activeTripCount === 1 ? 'trip' : 'trips'))
            : 'No active trips';

        return [
            'currency' => 'LKR',
            'from' => $from,
            'to' => $to,
            'gross_sales_total' => $gross,
            'net_sales_total' => $net,
            'refund_total' => $refunded,
            'summary' => [
                'daily_gross_sales_total' => $todayGross,
                'daily_gross_sales_formatted' => $this->formatCurrency($todayGross),
                'daily_gross_sales_trend' => [
                    'value' => abs($dailySalesGrowthPercent).'%',
                    'is_positive' => $dailySalesGrowthPercent >= 0,
                    'text' => $dailySalesTrendText,
                ],
                'today_sales_count' => $todaySalesCount,
                'gross_sales_total' => (float) $gross,
                'gross_sales_formatted' => $this->formatCurrency((float) $gross),
                'gross_sales_trend' => [
                    'value' => abs($salesGrowthPercent).'%',
                    'is_positive' => $salesGrowthPercent >= 0,
                    'text' => ($salesGrowthPercent >= 0 ? 'Increased' : 'Decreased').' from last period',
                ],
                'active_accounts_count' => $activeAccountsCount,
                'active_accounts_trend' => [
                    'value' => '—',
                    'is_positive' => true,
                    'text' => 'Historical comparison unavailable',
                ],
                'today_collections_total' => $todayCollections,
                'today_collections_formatted' => $this->formatCurrency($todayCollections),
                'today_collections_trend' => [
                    'value' => abs($collectionsGrowthPercent).'%',
                    'is_positive' => $collectionsGrowthPercent >= 0,
                    'text' => ($collectionsGrowthPercent >= 0 ? 'Increased' : 'Decreased').' from yesterday',
                ],
                'overdue_accounts_count' => $overdueAccountsCount,
                'overdue_accounts_trend' => [
                    'value' => $overdueAccountsCount > 0 ? 'Alert' : 'Normal',
                    'is_positive' => $overdueAccountsCount === 0,
                    'text' => $overdueAccountsCount > 0 ? 'Pending recovery follow-up' : 'All accounts up-to-date',
                ],
                'net_sales_total' => (float) $net,
                'refund_total' => (float) $refunded,
                'sale_count' => $salesQuery->count(),
            ],
            'performance' => [
                'period' => $periodType,
                'chart_data' => $chartData,
            ],
            'today_schedule' => $scheduleItems,
            'active_trips' => $tripsList,
            'financial_summary' => [
                'unreconciled_accounts' => $mismatches,
                'outstanding_amount' => $activeAccountsOutstanding,
                'collected_amount' => $totalCollectedPayments,
                'total_portfolio_value' => $portfolioTotal,
                'total_portfolio_formatted' => $this->formatCurrency($portfolioTotal),
                'principal_recovered' => $principalCollected,
                'principal_recovered_formatted' => $this->formatCurrency($principalCollected),
                'completed_amount' => $this->formatCurrency($totalCollectedPayments),
                'in_progress_amount' => $this->formatCurrency($currentBalance),
                'pending_amount' => $this->formatCurrency($overdueBalanceTotal),
                'recovery_percentage' => $recoveryPercent,
                'gauge_data' => $gaugeData,
            ],
            'operations_tracker' => [
                'active_trip_count' => $activeTripCount,
                'active_corridor' => $activeCorridor,
                'elapsed_seconds' => $elapsedSeconds,
            ],
        ];
    }

    private function formatCurrency(float $amount): string
    {
        return 'Rs. '.number_format($amount, 2);
    }
}
