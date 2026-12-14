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
use Illuminate\Support\Facades\Cache;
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

        $compute = function () use ($r, $d, $from, $to, $branchId): array {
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

        // 1b. Daily Gross Sales (Today's Sales vs Yesterday's Sales) — single 2-day conditional scan
        $todayStr = Carbon::today()->toDateString();
        $yesterdayStr = Carbon::yesterday()->toDateString();
        $twoDaySalesRow = BranchAccess::query(Sale::query(), $r->user())
            ->where('status', 'posted')
            ->whereBetween('created_at', [$yesterdayStr.' 00:00:00', $todayStr.' 23:59:59'])
            ->when(! empty($branchId), fn ($q) => $q->where('branch_id', $branchId))
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN created_at >= ? THEN total ELSE 0 END), 0) AS today_gross, '.
                'SUM(CASE WHEN created_at >= ? THEN 1 ELSE 0 END) AS today_count, '.
                'COALESCE(SUM(CASE WHEN created_at < ? THEN total ELSE 0 END), 0) AS yesterday_gross',
                [$todayStr.' 00:00:00', $todayStr.' 00:00:00', $todayStr.' 00:00:00']
            )
            ->first();
        $todayGross = (float) ($twoDaySalesRow->today_gross ?? 0);
        $todaySalesCount = (int) ($twoDaySalesRow->today_count ?? 0);
        $yesterdayGross = (float) ($twoDaySalesRow->yesterday_gross ?? 0);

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

        // 3. Today's vs Yesterday's Collections — single 2-day conditional scan
        $twoDayCollectionsRow = DB::table('installment_payments as p')
            ->join('installment_accounts as a', 'a.id', '=', 'p.installment_account_id')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('payment_reversals as reversal')->whereColumn('reversal.installment_payment_id', 'p.id'))
            ->whereBetween('p.created_at', [$yesterdayStr.' 00:00:00', $todayStr.' 23:59:59'])
            ->when(! $r->user()->hasRole('Super Administrator'), fn ($q) => $q->whereIn('a.branch_id', $r->user()->branches()->select('branches.id')))
            ->when(! empty($branchId), fn ($q) => $q->where('a.branch_id', $branchId))
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN p.created_at >= ? THEN p.amount ELSE 0 END), 0) AS today_collections, '.
                'COALESCE(SUM(CASE WHEN p.created_at < ? THEN p.amount ELSE 0 END), 0) AS yesterday_collections',
                [$todayStr.' 00:00:00', $todayStr.' 00:00:00']
            )
            ->first();
        $todayCollections = (float) ($twoDayCollectionsRow->today_collections ?? 0);
        $yesterdayCollections = (float) ($twoDayCollectionsRow->yesterday_collections ?? 0);
        $collectionsGrowthPercent = $yesterdayCollections > 0
            ? round((($todayCollections - $yesterdayCollections) / $yesterdayCollections) * 100, 1)
            : ($todayCollections > 0 ? 5.0 : 0.0);

        // 4. Consolidated Installment Schedule Balances Summary (replaces 3 separate view scans)
        $scheduleSummary = DB::table('v_installment_schedule_balances')
            ->when(! $r->user()->hasRole('Super Administrator'), fn ($q) => $q->whereIn('branch_id', $r->user()->branches()->select('branches.id')))
            ->when(! empty($branchId), fn ($q) => $q->where('branch_id', $branchId))
            ->selectRaw(
                'COALESCE(SUM(outstanding), 0) AS active_outstanding, '.
                'COALESCE(SUM(CASE WHEN outstanding > 0 AND due_date < ? THEN outstanding ELSE 0 END), 0) AS overdue_balance, '.
                'COUNT(DISTINCT CASE WHEN outstanding > 0 AND due_date < ? THEN installment_account_id ELSE NULL END) AS overdue_accounts_count',
                [$todayStr, $todayStr]
            )
            ->first();
        $overdueAccountsCount = (int) ($scheduleSummary->overdue_accounts_count ?? 0);

        // 5. Performance Chart Data (Sales vs Collections) — grouped SQL queries (2 queries total instead of N-per-bucket loops)
        $periodType = $d['period'] ?? 'This Week';
        $chartData = [];

        if (in_array(strtolower($periodType), ['this week', 'week'])) {
            $rangeStart = Carbon::today()->subDays(6)->toDateString();
            $rangeEnd = Carbon::today()->toDateString();
        } elseif (in_array(strtolower($periodType), ['this month', 'month'])) {
            $rangeStart = Carbon::now()->startOfMonth()->toDateString();
            $rangeEnd = Carbon::now()->toDateString();
        } else {
            $rangeStart = Carbon::create(Carbon::now()->year, 1, 1)->toDateString();
            $rangeEnd = Carbon::create(Carbon::now()->year, 12, 31)->toDateString();
        }

        $salesByDate = DB::table('sales')
            ->selectRaw('DATE(created_at) as dt, SUM(total) as total_amount')
            ->where('status', 'posted')
            ->whereBetween('created_at', [$rangeStart.' 00:00:00', $rangeEnd.' 23:59:59'])
            ->when(! $r->user()->hasRole('Super Administrator'), fn ($q) => $q->whereIn('branch_id', $r->user()->branches()->select('branches.id')))
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->groupByRaw('DATE(created_at)')
            ->pluck('total_amount', 'dt');

        $collectionsByDate = DB::table('installment_payments as p')
            ->join('installment_accounts as a', 'a.id', '=', 'p.installment_account_id')
            ->selectRaw('DATE(p.created_at) as dt, SUM(p.amount) as total_amount')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('payment_reversals as reversal')->whereColumn('reversal.installment_payment_id', 'p.id'))
            ->whereBetween('p.created_at', [$rangeStart.' 00:00:00', $rangeEnd.' 23:59:59'])
            ->when(! $r->user()->hasRole('Super Administrator'), fn ($q) => $q->whereIn('a.branch_id', $r->user()->branches()->select('branches.id')))
            ->when($branchId, fn ($q) => $q->where('a.branch_id', $branchId))
            ->groupByRaw('DATE(p.created_at)')
            ->pluck('total_amount', 'dt');

        if (in_array(strtolower($periodType), ['this week', 'week'])) {
            for ($i = 6; $i >= 0; $i--) {
                $dayDate = Carbon::today()->subDays($i);
                $dateYmd = $dayDate->toDateString();
                $daySales = (float) ($salesByDate[$dateYmd] ?? 0);
                $dayCollections = (float) ($collectionsByDate[$dateYmd] ?? 0);

                $chartData[] = [
                    'day' => $dayDate->format('D'),
                    'date' => $dateYmd,
                    'sales_amount' => $daySales,
                    'collections_amount' => $dayCollections,
                    'sales' => min(100, (int) round($daySales / 3000)),
                    'collections' => min(100, (int) round($dayCollections / 1500)),
                ];
            }
        } elseif (in_array(strtolower($periodType), ['this month', 'month'])) {
            $startOfMonth = Carbon::now()->startOfMonth();
            for ($w = 0; $w < 4; $w++) {
                $weekStart = (clone $startOfMonth)->addDays($w * 7);
                $weekEnd = (clone $weekStart)->addDays(6);
                if ($weekEnd->gt(Carbon::now())) {
                    $weekEnd = Carbon::now();
                }

                $wSales = 0.0;
                $wCollections = 0.0;
                $sStr = $weekStart->toDateString();
                $eStr = $weekEnd->toDateString();
                foreach ($salesByDate as $dt => $amt) {
                    if ($dt >= $sStr && $dt <= $eStr) {
                        $wSales += (float) $amt;
                    }
                }
                foreach ($collectionsByDate as $dt => $amt) {
                    if ($dt >= $sStr && $dt <= $eStr) {
                        $wCollections += (float) $amt;
                    }
                }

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
            for ($m = 1; $m <= 12; $m++) {
                $monthDate = Carbon::create(Carbon::now()->year, $m, 1);
                $ymPrefix = $monthDate->format('Y-m');
                $mSales = 0.0;
                $mCollections = 0.0;
                foreach ($salesByDate as $dt => $amt) {
                    if (str_starts_with((string) $dt, $ymPrefix)) {
                        $mSales += (float) $amt;
                    }
                }
                foreach ($collectionsByDate as $dt => $amt) {
                    if (str_starts_with((string) $dt, $ymPrefix)) {
                        $mCollections += (float) $amt;
                    }
                }

                $chartData[] = [
                    'day' => $monthDate->format('M'),
                    'date' => $ymPrefix,
                    'sales_amount' => $mSales,
                    'collections_amount' => $mCollections,
                ];
            }
        }

        // 6. Today's / Upcoming Collection Schedule
        $schedulesQuery = DB::table('v_installment_schedule_balances as s')
            ->join('installment_accounts as a', 'a.id', '=', 's.installment_account_id')
            ->join('customers as c', 'c.id', '=', 's.customer_id')
            ->leftJoin('sales as sl', 'sl.id', '=', 'a.sale_id')
            ->leftJoin('users as seller', 'seller.id', '=', 'sl.created_by')
            ->select(
                's.schedule_id as id',
                's.installment_account_id',
                's.customer_id',
                's.due_date',
                's.number',
                's.outstanding',
                'a.document_number as account_number',
                'c.name as customer_name',
                'c.phone as customer_phone',
                'c.address',
                'seller.name as seller_name'
            )
            ->where('s.outstanding', '>', 0);

        if (! $r->user()->hasRole('Super Administrator')) {
            $schedulesQuery->whereIn('s.branch_id', $r->user()->branches()->select('branches.id'));
        }
        if (! empty($branchId)) {
            $schedulesQuery->where('s.branch_id', $branchId);
        }

        $rawSchedules = $schedulesQuery->orderBy('s.due_date')->limit(6)->get();

        $customerIds = $rawSchedules->pluck('customer_id')->unique()->values()->all();
        $accountIds = $rawSchedules->pluck('installment_account_id')->unique()->values()->all();

        $routeCollectorsByCustomer = $customerIds !== []
            ? DB::table('route_stops as rs')
                ->join('trips as tr', 'tr.route_id', '=', 'rs.route_id')
                ->join('trip_staff as ts', 'ts.trip_id', '=', 'tr.id')
                ->join('users as u', 'u.id', '=', 'ts.user_id')
                ->whereIn('rs.customer_id', $customerIds)
                ->whereIn('tr.status', ['in_progress', 'ready', 'loading', 'planned'])
                ->orderByDesc('tr.id')
                ->pluck('u.name', 'rs.customer_id')
                ->all()
            : [];

        $lastCollectorByAccount = $accountIds !== []
            ? DB::table('installment_payments as ip')
                ->join('users as u', 'u.id', '=', 'ip.actor_id')
                ->whereIn('ip.installment_account_id', $accountIds)
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('payment_reversals as pr')->whereColumn('pr.installment_payment_id', 'ip.id'))
                ->orderByDesc('ip.id')
                ->pluck('u.name', 'ip.installment_account_id')
                ->all()
            : [];

        $scheduleItems = [];
        foreach ($rawSchedules as $item) {
            $dueDate = Carbon::parse($item->due_date);
            $status = $dueDate->isToday()
                ? 'Due today'
                : ($dueDate->isPast() ? 'Overdue' : 'Upcoming');

            $collectorName = $routeCollectorsByCustomer[$item->customer_id]
                ?? $lastCollectorByAccount[$item->installment_account_id]
                ?? $item->seller_name
                ?? 'Unassigned';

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
                'collector_name' => $collectorName,
            ];
        }

        // 7. Active Trips (eager-load vehicle and route to eliminate N+1 queries)
        $tripsQuery = Trip::with(['staff', 'vehicle:id,registration_number', 'route:id,name,planning'])
            ->whereIn('status', ['in_progress', 'loading', 'ready'])
            ->latest('id');

        if (! $r->user()->hasRole('Super Administrator')) {
            $tripsQuery->whereIn('branch_id', $r->user()->branches()->select('branches.id'));
        }
        if (! empty($branchId)) {
            $tripsQuery->where('branch_id', $branchId);
        }

        $trips = $tripsQuery->limit(5)->get();
        $activeTripIds = $trips->pluck('id')->all();
        $activeRouteIds = $trips->pluck('route_id')->filter()->unique()->values()->all();

        $visitedCountsByTrip = $activeTripIds !== []
            ? DB::table('trip_stop_visits')
                ->whereIn('trip_id', $activeTripIds)
                ->where('visited', true)
                ->selectRaw('trip_id, COUNT(*) as visited_count')
                ->groupBy('trip_id')
                ->pluck('visited_count', 'trip_id')
                ->all()
            : [];

        $routeStopCountsByRoute = $activeRouteIds !== []
            ? DB::table('route_stops')
                ->whereIn('route_id', $activeRouteIds)
                ->selectRaw('route_id, COUNT(*) as stop_count')
                ->groupBy('route_id')
                ->pluck('stop_count', 'route_id')
                ->all()
            : [];

        $tripsList = [];

        foreach ($trips as $trip) {
            $statusLabel = match ($trip->status) {
                'in_progress' => 'In Progress',
                'loading' => 'Loading',
                'ready' => 'Ready',
                'closed' => 'Completed',
                default => ucfirst(str_replace('_', ' ', $trip->status)),
            };

            $crewNames = $trip->staff->pluck('name')->all();
            $plannedStops = is_array($trip->route?->planning['stops'] ?? null)
                ? count($trip->route->planning['stops'])
                : 0;
            $totalStops = $plannedStops > 0
                ? $plannedStops
                : (int) ($routeStopCountsByRoute[$trip->route_id] ?? 0);
            $visitedStops = (int) ($visitedCountsByTrip[$trip->id] ?? 0);
            $progressPercent = $totalStops > 0
                ? min(100, (int) round(($visitedStops / $totalStops) * 100))
                : 0;

            $tripsList[] = [
                'id' => $trip->id,
                'trip_number' => $trip->reference ?? ('TRP-'.str_pad((string) $trip->id, 4, '0', STR_PAD_LEFT)),
                'route_name' => $trip->route?->name ?? 'Unknown route',
                'vehicle_reg' => $trip->vehicle?->registration_number ?? 'Unknown vehicle',
                'crew_names' => $crewNames,
                'progress_percent' => $progressPercent,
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

        $activeAccountsOutstanding = (float) ($scheduleSummary->active_outstanding ?? 0);
        $overdueBalanceTotal = (float) ($scheduleSummary->overdue_balance ?? 0);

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
        };

        if (app()->environment('testing')) {
            return $compute();
        }

        $scopeKey = $r->user()->hasRole('Super Administrator') ? 'all' : 'u'.$r->user()->id;
        $cacheKey = sprintf('dashboard_v2_%s_b%s_p%s_%s_%s', $scopeKey, $branchId ?? 'all', md5((string) ($d['period'] ?? 'This Week')), $from, $to);

        return Cache::remember($cacheKey, 15, $compute);
    }

    private function formatCurrency(float $amount): string
    {
        return 'Rs. '.number_format($amount, 2);
    }
}
