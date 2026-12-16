<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DeliveryRoute;
use App\Services\AuditService;
use App\Support\BranchAccess;
use App\Support\RouteCityMatcher;
use App\Support\SystemPolicy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class ReportController extends Controller
{
    private function reportFilters(Request $r): array
    {
        Gate::authorize('reports.view');
        $data = $r->validate([
            'branch_id' => 'nullable|integer|exists:branches,id',
            'from' => 'nullable|date_format:Y-m-d',
            'to' => 'nullable|date_format:Y-m-d|after_or_equal:from',
            'sales_method' => 'nullable|string',
            'period' => 'nullable|string|max:40',
        ]);
        if (($data['period'] ?? null) === 'fiscal_ytd' && empty($data['from'])) {
            $data['from'] = SystemPolicy::fiscalYearStartDate($data['to'] ?? null);
        }
        if (! empty($data['branch_id'])) {
            BranchAccess::ensure($r->user(), (int) $data['branch_id']);
        }

        return $data;
    }

    private function canViewCost(Request $r): bool
    {
        $user = $r->user();

        return $user && (
            $user->hasRole('Super Administrator')
            || $user->can('products.view_cost')
            || $user->can('inventory.view_cost')
        );
    }

    private function applySalesMethodFilter($query, ?string $method, string $salesTableAlias = 's')
    {
        if (empty($method) || $method === 'all') {
            return $query;
        }

        return match ($method) {
            'direct_branch' => $query
                ->whereNull("{$salesTableAlias}.trip_id")
                ->whereNotExists(function ($q) use ($salesTableAlias) {
                    $q->select(DB::raw(1))->from('installment_accounts as ia')->whereColumn('ia.sale_id', "{$salesTableAlias}.id");
                })
                ->whereNotExists(function ($q) use ($salesTableAlias) {
                    $q->select(DB::raw(1))->from('sale_payments as sp_inst')
                        ->whereColumn('sp_inst.sale_id', "{$salesTableAlias}.id")
                        ->where('sp_inst.method', 'installment');
                }),

            'installment_branch' => $query
                ->whereNull("{$salesTableAlias}.trip_id")
                ->where(function ($q) use ($salesTableAlias) {
                    $q->whereExists(function ($sub) use ($salesTableAlias) {
                        $sub->select(DB::raw(1))->from('installment_accounts as ia')->whereColumn('ia.sale_id', "{$salesTableAlias}.id");
                    })->orWhereExists(function ($sub) use ($salesTableAlias) {
                        $sub->select(DB::raw(1))->from('sale_payments as sp_inst')
                            ->whereColumn('sp_inst.sale_id', "{$salesTableAlias}.id")
                            ->where('sp_inst.method', 'installment');
                    });
                }),

            'direct_vehicle' => $query
                ->whereNotNull("{$salesTableAlias}.trip_id")
                ->whereNotExists(function ($q) use ($salesTableAlias) {
                    $q->select(DB::raw(1))->from('installment_accounts as ia')->whereColumn('ia.sale_id', "{$salesTableAlias}.id");
                })
                ->whereNotExists(function ($q) use ($salesTableAlias) {
                    $q->select(DB::raw(1))->from('sale_payments as sp_inst')
                        ->whereColumn('sp_inst.sale_id', "{$salesTableAlias}.id")
                        ->where('sp_inst.method', 'installment');
                }),

            'installment_vehicle' => $query
                ->whereNotNull("{$salesTableAlias}.trip_id")
                ->where(function ($q) use ($salesTableAlias) {
                    $q->whereExists(function ($sub) use ($salesTableAlias) {
                        $sub->select(DB::raw(1))->from('installment_accounts as ia')->whereColumn('ia.sale_id', "{$salesTableAlias}.id");
                    })->orWhereExists(function ($sub) use ($salesTableAlias) {
                        $sub->select(DB::raw(1))->from('sale_payments as sp_inst')
                            ->whereColumn('sp_inst.sale_id', "{$salesTableAlias}.id")
                            ->where('sp_inst.method', 'installment');
                    });
                }),

            'branch' => $query->whereNull("{$salesTableAlias}.trip_id"),

            'vehicle' => $query->whereNotNull("{$salesTableAlias}.trip_id"),

            'direct' => $query
                ->whereNotExists(function ($q) use ($salesTableAlias) {
                    $q->select(DB::raw(1))->from('installment_accounts as ia')->whereColumn('ia.sale_id', "{$salesTableAlias}.id");
                })
                ->whereNotExists(function ($q) use ($salesTableAlias) {
                    $q->select(DB::raw(1))->from('sale_payments as sp_inst')
                        ->whereColumn('sp_inst.sale_id', "{$salesTableAlias}.id")
                        ->where('sp_inst.method', 'installment');
                }),

            'installment' => $query->where(function ($q) use ($salesTableAlias) {
                $q->whereExists(function ($sub) use ($salesTableAlias) {
                    $sub->select(DB::raw(1))->from('installment_accounts as ia')->whereColumn('ia.sale_id', "{$salesTableAlias}.id");
                })->orWhereExists(function ($sub) use ($salesTableAlias) {
                    $sub->select(DB::raw(1))->from('sale_payments as sp_inst')
                        ->whereColumn('sp_inst.sale_id', "{$salesTableAlias}.id")
                        ->where('sp_inst.method', 'installment');
                });
            }),

            default => $query,
        };
    }

    private function branchScope(Request $r, $query, string $column = 'branch_id')
    {
        if (! $r->user()->hasRole('Super Administrator')) {
            $query->whereIn($column, $r->user()->branches()->select('branches.id'));
        }
        return $query;
    }

    public function dailySummary(Request $r)
    {
        $data = $this->reportFilters($r);

        $branchQuery = DB::table('branches as b');
        if (! $r->user()->hasRole('Super Administrator')) {
            $branchQuery->whereIn('b.id', $r->user()->branches()->select('branches.id'));
        }
        if (! empty($data['branch_id'])) {
            $branchQuery->where('b.id', $data['branch_id']);
        }
        $branchMap = $branchQuery->pluck('name', 'id');
        $branchIds = $branchMap->keys()->all();

        if (empty($branchIds)) {
            return response()->json(['data' => []]);
        }

        // 1. Sales totals
        $salesQuery = DB::table('sales as s')
            ->where('s.status', 'posted')
            ->whereIn('s.branch_id', $branchIds)
            ->when($data['from'] ?? null, fn ($q, $date) => $q->whereDate('s.created_at', '>=', $date))
            ->when($data['to'] ?? null, fn ($q, $date) => $q->whereDate('s.created_at', '<=', $date));
        $salesQuery = $this->applySalesMethodFilter($salesQuery, $data['sales_method'] ?? null, 's');
        $sales = $salesQuery->select('s.branch_id', DB::raw('DATE(s.created_at) as date'), DB::raw('COUNT(s.id) as invoices'), DB::raw('SUM(s.total) as net_sales_value'))
            ->groupBy('s.branch_id', DB::raw('DATE(s.created_at)'))
            ->get()
            ->keyBy(fn ($r) => "{$r->branch_id}_{$r->date}");

        // 2. Sales payments by method
        $paymentsQuery = DB::table('sale_payments as p')
            ->join('sales as s', 's.id', '=', 'p.sale_id')
            ->where('s.status', 'posted')
            ->whereIn('s.branch_id', $branchIds)
            ->when($data['from'] ?? null, fn ($q, $date) => $q->whereDate('s.created_at', '>=', $date))
            ->when($data['to'] ?? null, fn ($q, $date) => $q->whereDate('s.created_at', '<=', $date));
        $paymentsQuery = $this->applySalesMethodFilter($paymentsQuery, $data['sales_method'] ?? null, 's');
        $payments = $paymentsQuery->select(
                's.branch_id',
                DB::raw('DATE(s.created_at) as date'),
                DB::raw("COALESCE(SUM(CASE WHEN p.method = 'cash' THEN p.amount ELSE 0 END), 0) as cash_sales"),
                DB::raw("COALESCE(SUM(CASE WHEN p.method = 'installment' THEN p.amount ELSE 0 END), 0) as installment_financed")
            )
            ->groupBy('s.branch_id', DB::raw('DATE(s.created_at)'))
            ->get()
            ->keyBy(fn ($r) => "{$r->branch_id}_{$r->date}");

        // 2b. Down payments / deposits on installment agreements
        $deposits = collect();
        $collectionsMethod = $data['sales_method'] ?? null;
        if (! in_array($collectionsMethod, ['direct_branch', 'direct_vehicle', 'direct'])) {
            $depQuery = DB::table('installment_accounts as a')
                ->leftJoin('sales as s', 's.id', '=', 'a.sale_id')
                ->whereIn('a.branch_id', $branchIds)
                ->when($data['from'] ?? null, fn ($q, $date) => $q->whereDate('a.created_at', '>=', $date))
                ->when($data['to'] ?? null, fn ($q, $date) => $q->whereDate('a.created_at', '<=', $date));
            $depQuery = $this->applySalesMethodFilter($depQuery, $collectionsMethod, 's');
            $deposits = $depQuery->select(
                    'a.branch_id',
                    DB::raw('DATE(a.created_at) as date'),
                    DB::raw('COALESCE(SUM(a.deposit), 0) as deposits')
                )
                ->groupBy('a.branch_id', DB::raw('DATE(a.created_at)'))
                ->get()
                ->keyBy(fn ($r) => "{$r->branch_id}_{$r->date}");
        }

        // 3. Installment collections recovered
        if (in_array($collectionsMethod, ['direct_branch', 'direct_vehicle', 'direct'])) {
            $collections = collect();
        } else {
            $collectionsQuery = DB::table('installment_payments as p')
                ->join('installment_accounts as a', 'a.id', '=', 'p.installment_account_id')
                ->whereIn('a.branch_id', $branchIds)
                ->when($data['from'] ?? null, fn ($q, $date) => $q->whereDate('p.created_at', '>=', $date))
                ->when($data['to'] ?? null, fn ($q, $date) => $q->whereDate('p.created_at', '<=', $date));

            if ($collectionsMethod === 'installment_branch' || $collectionsMethod === 'branch') {
                $collectionsQuery->whereExists(fn ($q) => $q->select(DB::raw(1))->from('sales as s_col')->whereColumn('s_col.id', 'a.sale_id')->whereNull('s_col.trip_id'));
            } elseif ($collectionsMethod === 'installment_vehicle' || $collectionsMethod === 'vehicle') {
                $collectionsQuery->whereExists(fn ($q) => $q->select(DB::raw(1))->from('sales as s_col')->whereColumn('s_col.id', 'a.sale_id')->whereNotNull('s_col.trip_id'));
            }

            $collections = $collectionsQuery->select(
                    'a.branch_id',
                    DB::raw('DATE(p.created_at) as date'),
                    DB::raw('COALESCE(SUM(p.amount), 0) as total_collections')
                )
                ->groupBy('a.branch_id', DB::raw('DATE(p.created_at)'))
                ->get()
                ->keyBy(fn ($r) => "{$r->branch_id}_{$r->date}");
        }

        // 4. Cash shift drawer balances
        $shifts = DB::table('cash_shifts as cs')
            ->whereIn('cs.branch_id', $branchIds)
            ->when($data['from'] ?? null, fn ($q, $date) => $q->whereDate('cs.opened_at', '>=', $date))
            ->when($data['to'] ?? null, fn ($q, $date) => $q->whereDate('cs.opened_at', '<=', $date))
            ->select(
                'cs.branch_id',
                DB::raw('DATE(cs.opened_at) as date'),
                DB::raw("COALESCE(SUM(CASE WHEN cs.status = 'closed' THEN cs.actual_cash ELSE cs.expected_cash END), 0) as closing_cash"),
                DB::raw('COALESCE(SUM(cs.variance), 0) as variance'),
                DB::raw('COUNT(cs.id) as shift_count')
            )
            ->groupBy('cs.branch_id', DB::raw('DATE(cs.opened_at)'))
            ->get()
            ->keyBy(fn ($r) => "{$r->branch_id}_{$r->date}");

        $allKeys = collect()
            ->concat($sales->keys())
            ->concat($deposits->keys())
            ->concat($collections->keys())
            ->concat($shifts->keys())
            ->unique();

        $rows = $allKeys->map(function ($key) use ($branchMap, $sales, $payments, $deposits, $collections, $shifts) {
            [$branchId, $date] = explode('_', $key);
            $branchId = (int) $branchId;
            $saleRow = $sales->get($key);
            $payRow = $payments->get($key);
            $depRow = $deposits->get($key);
            $colRow = $collections->get($key);
            $shiftRow = $shifts->get($key);

            $cashSales = (float) ($payRow->cash_sales ?? 0);
            $depAmount = (float) ($depRow->deposits ?? 0);
            $colAmount = (float) ($colRow->total_collections ?? 0);
            $hasShift = $shiftRow && $shiftRow->shift_count > 0;

            return [
                'branch_id' => $branchId,
                'branch' => $branchMap[$branchId] ?? 'Unknown',
                'date' => $date,
                'invoices' => (int) ($saleRow->invoices ?? 0),
                'cash_sales' => $cashSales,
                'installment_financed' => (float) ($payRow->installment_financed ?? 0),
                'deposits' => $depAmount,
                'collections' => $colAmount,
                'cash_closing' => $hasShift ? (float) $shiftRow->closing_cash : ($cashSales + $colAmount),
                'variance' => $hasShift ? (float) $shiftRow->variance : 0.0,
                'net_sales_value' => (float) ($saleRow->net_sales_value ?? 0),
            ];
        })->sortByDesc('date')->values();

        return response()->json(['data' => $rows]);
    }

    public function cashBalance(Request $r)
    {
        $data = $this->reportFilters($r);
        $query = $this->branchScope($r, DB::table('cash_shifts as s')
            ->leftJoin('branches as b', 'b.id', '=', 's.branch_id')
            ->leftJoin('users as u', 'u.id', '=', 's.opened_by')
            ->when($data['branch_id'] ?? null, fn ($q, $id) => $q->where('s.branch_id', $id))
            ->when($data['from'] ?? null, fn ($q, $date) => $q->whereDate('s.opened_at', '>=', $date))
            ->when($data['to'] ?? null, fn ($q, $date) => $q->whereDate('s.opened_at', '<=', $date))
            ->select('s.*', 'b.name as branch', 'u.name as operator_name')
            ->orderByDesc('s.opened_at'), 's.branch_id');

        $shifts = $query->get();

        // Summarize card and bank_transfer sale payments matching each shift window where available
        $rows = $shifts->map(function ($row) {
            $cardSales = 0.0;
            $bankOnline = 0.0;
            if (! empty($row->opened_at)) {
                $payQuery = DB::table('sale_payments as sp')
                    ->join('sales as sa', 'sa.id', '=', 'sp.sale_id')
                    ->where('sa.status', 'posted')
                    ->where('sa.branch_id', $row->branch_id)
                    ->where('sa.created_by', $row->opened_by)
                    ->where('sa.created_at', '>=', $row->opened_at);
                if (! empty($row->closed_at)) {
                    $payQuery->where('sa.created_at', '<=', $row->closed_at);
                }
                $payTotals = $payQuery->select(
                    DB::raw("COALESCE(SUM(CASE WHEN sp.method = 'card' THEN sp.amount ELSE 0 END), 0) as card_sales"),
                    DB::raw("COALESCE(SUM(CASE WHEN sp.method = 'bank_transfer' THEN sp.amount ELSE 0 END), 0) as bank_online")
                )->first();
                $cardSales = (float) ($payTotals->card_sales ?? 0);
                $bankOnline = (float) ($payTotals->bank_online ?? 0);
            }

            $openingFloat = (float) $row->opening_float;
            $cashSales = (float) $row->cash_sales;
            $instDeposits = (float) $row->installment_deposits;
            $expectedCash = (float) $row->expected_cash;
            $actualCash = (float) ($row->actual_cash ?? 0);
            $variance = (float) ($row->variance ?? 0);

            return [
                'id' => $row->id,
                'shift_no' => $row->shift_number,
                'date' => substr((string) $row->opened_at, 0, 10),
                'branch' => $row->branch,
                'terminal' => $row->terminal,
                'operator' => $row->operator_name ?: 'Cashier',
                'opening_float' => $openingFloat,
                'opening_cash' => $openingFloat,
                'cash_sales' => $cashSales,
                'card_sales' => $cardSales,
                'bank_online' => $bankOnline,
                'installment_deposits' => $instDeposits,
                'cash_receipts' => $cashSales + $instDeposits,
                'expected_cash' => $expectedCash,
                'expected_closing_cash' => $expectedCash,
                'actual_cash' => $actualCash,
                'actual_closing_cash' => $actualCash,
                'variance' => $variance,
                'status' => $row->status,
            ];
        });

        return response()->json(['data' => $rows->values()]);
    }

    public function detailedSales(Request $r)
    {
        $data = $this->reportFilters($r);
        $perPage = $r->integer('per_page', 50);

        $query = DB::table('sale_items as si')
            ->join('sales as s', 's.id', '=', 'si.sale_id')
            ->join('products as p', 'p.id', '=', 'si.product_id')
            ->leftJoin('categories as cat', 'cat.id', '=', 'p.category_id')
            ->leftJoin('customers as c', 'c.id', '=', 's.customer_id')
            ->leftJoin('branches as b', 'b.id', '=', 's.branch_id')
            ->leftJoin('users as u', 'u.id', '=', 's.created_by')
            ->where('s.status', 'posted');

        $query = $this->branchScope($r, $query, 's.branch_id');
        $query = $this->applySalesMethodFilter($query, $r->input('sales_method'), 's');

        if (! empty($data['branch_id'])) {
            $query->where('s.branch_id', $data['branch_id']);
        }
        if (! empty($data['from'])) {
            $query->whereDate('s.created_at', '>=', $data['from']);
        }
        if (! empty($data['to'])) {
            $query->whereDate('s.created_at', '<=', $data['to']);
        }
        if ($r->filled('search')) {
            $s = '%'.$r->search.'%';
            $query->where(function ($q) use ($s) {
                $q->where('p.name', 'like', $s)
                  ->orWhere('p.sku', 'like', $s)
                  ->orWhere('c.name', 'like', $s)
                  ->orWhere('s.reference', 'like', $s);
            });
        }
        if ($r->filled('category_id')) {
            $query->where('p.category_id', $r->category_id);
        }

        $items = $query->select(
            'si.id',
            's.id as sale_id',
            's.trip_id',
            DB::raw('COALESCE(s.document_number, s.reference) as invoice_no'),
            's.created_at',
            'b.name as branch',
            'c.name as customer_name',
            'c.phone as customer_phone',
            'p.sku',
            'p.name as product_name',
            'cat.name as category',
            'si.quantity as qty',
            DB::raw('COALESCE(NULLIF(si.unit_cost, 0), p.cost_price) as unit_cost'),
            'si.unit_price',
            'si.discount as line_discount',
            'si.line_total',
            'u.name as operator'
        )->orderByDesc('s.created_at')->orderByDesc('si.id')->paginate($perPage);

        // Fetch payment methods and installment accounts for these sales
        $saleIds = collect($items->items())->pluck('sale_id')->unique()->all();
        $payments = DB::table('sale_payments')
            ->whereIn('sale_id', $saleIds)
            ->get()
            ->groupBy('sale_id');

        $installmentSaleIds = ! empty($saleIds)
            ? DB::table('installment_accounts')->whereIn('sale_id', $saleIds)->pluck('sale_id')->all()
            : [];

        $canViewCost = $this->canViewCost($r);
        $mapped = collect($items->items())->map(function ($item) use ($payments, $installmentSaleIds, $canViewCost) {
            $salePays = $payments->get($item->sale_id, collect());
            $primaryMethod = $salePays->first()?->method ?? 'Cash';
            $isInstallment = in_array($item->sale_id, $installmentSaleIds) || $primaryMethod === 'installment';

            $methodFormatted = match ($primaryMethod) {
                'cash' => 'Cash',
                'card' => 'Card',
                'bank_transfer' => 'Bank Transfer',
                'installment' => 'Installment',
                default => ucfirst($primaryMethod)
            };

            $isVehicle = ! empty($item->trip_id);
            $salesMethodKey = $isVehicle
                ? ($isInstallment ? 'installment_vehicle' : 'direct_vehicle')
                : ($isInstallment ? 'installment_branch' : 'direct_branch');
            $salesMethodLabel = $isVehicle
                ? ($isInstallment ? 'Installment Sale (Vehicle)' : 'Direct Sale (Vehicle)')
                : ($isInstallment ? 'Installment Sale (Branch)' : 'Direct Sale (Branch)');

            $qty = (float) $item->qty;
            $unitPrice = (float) $item->unit_price;
            $unitCost = (float) $item->unit_cost;
            $lineTotal = (float) $item->line_total;
            $explicitDiscount = (float) ($item->line_discount ?? 0);
            $impliedDiscount = max(0.0, ($unitPrice * $qty) - $lineTotal);
            $lineDiscount = $explicitDiscount > 0 ? $explicitDiscount : $impliedDiscount;
            $grossProfit = $lineTotal - ($unitCost * $qty);
            $margin = $lineTotal > 0 ? round(($grossProfit / $lineTotal) * 100, 1) : 0;

            return [
                'id' => (string) $item->id,
                'trip_id' => $item->trip_id,
                'date' => substr($item->created_at, 0, 10),
                'time' => substr($item->created_at, 11, 5),
                'invoice_no' => $item->invoice_no,
                'customer_name' => $item->customer_name ?: 'Walk-in Customer',
                'customer_phone' => $item->customer_phone ?: '—',
                'channel' => $isVehicle ? 'Vehicle Van POS' : 'Showroom POS',
                'sales_method' => $salesMethodKey,
                'sales_method_label' => $salesMethodLabel,
                'branch' => $item->branch ?: 'Main Hub',
                'sku' => $item->sku,
                'product_name' => $item->product_name,
                'category' => $item->category ?: 'General Goods',
                'qty' => $qty,
                'unit_cost' => $canViewCost ? $unitCost : null,
                'unit_price' => $unitPrice,
                'discount' => round($lineDiscount, 2),
                'line_total' => $lineTotal,
                'gross_profit' => $canViewCost ? $grossProfit : null,
                'margin_percent' => $canViewCost ? $margin : null,
                'payment_method' => $methodFormatted,
                'operator' => $item->operator ?: 'Cashier',
            ];
        });

        return response()->json([
            'data' => $mapped,
            'total' => $items->total(),
            'current_page' => $items->currentPage(),
            'last_page' => $items->lastPage(),
        ]);
    }

    public function profitLoss(Request $r)
    {
        $data = $this->reportFilters($r);

        $branchIds = $this->branchScope($r, DB::table('branches'), 'id')
            ->when($data['branch_id'] ?? null, fn ($q, $id) => $q->where('id', $id))
            ->pluck('id');

        // 1. Operating Revenue (include cash, card, and bank_transfer direct POS / down payments)
        $paymentsQuery = DB::table('sale_payments as p')
            ->join('sales as s', 's.id', '=', 'p.sale_id')
            ->where('s.status', 'posted')
            ->whereIn('s.branch_id', $branchIds)
            ->when($data['from'] ?? null, fn ($q, $d) => $q->whereDate('p.created_at', '>=', $d))
            ->when($data['to'] ?? null, fn ($q, $d) => $q->whereDate('p.created_at', '<=', $d));
        $paymentsQuery = $this->applySalesMethodFilter($paymentsQuery, $data['sales_method'] ?? null, 's');
        $paymentBreakdown = $paymentsQuery
            ->select('p.method', DB::raw('SUM(p.amount) as total_amount'))
            ->groupBy('p.method')
            ->pluck('total_amount', 'p.method');

        $cashSales = (float) ($paymentBreakdown['cash'] ?? 0);
        $cardSales = (float) ($paymentBreakdown['card'] ?? 0);
        $bankSales = (float) $paymentBreakdown->except(['cash', 'card'])->sum();
        $directPosRevenue = $cashSales + $cardSales + $bankSales;

        $instQuery = DB::table('installment_accounts as a')
            ->leftJoin('sales as s', 's.id', '=', 'a.sale_id')
            ->whereIn('a.branch_id', $branchIds)
            ->when($data['from'] ?? null, fn ($q, $d) => $q->whereDate('a.created_at', '>=', $d))
            ->when($data['to'] ?? null, fn ($q, $d) => $q->whereDate('a.created_at', '<=', $d));
        $instQuery = $this->applySalesMethodFilter($instQuery, $data['sales_method'] ?? null, 's');
        $installmentFinanced = (float) $instQuery->sum('a.principal');

        $interestEarned = (float) DB::table('installment_schedules as sch')
            ->join('installment_accounts as a', 'a.id', '=', 'sch.installment_account_id')
            ->whereIn('a.branch_id', $branchIds)
            ->when($data['from'] ?? null, fn ($q, $d) => $q->whereDate('sch.due_date', '>=', $d))
            ->when($data['to'] ?? null, fn ($q, $d) => $q->whereDate('sch.due_date', '<=', $d))
            ->sum('sch.interest');

        $serviceRevenue = (float) DB::table('service_records')
            ->whereIn('branch_id', $branchIds)
            ->where('status', 'completed')
            ->when($data['from'] ?? null, fn ($q, $d) => $q->whereDate('created_at', '>=', $d))
            ->when($data['to'] ?? null, fn ($q, $d) => $q->whereDate('created_at', '<=', $d))
            ->sum('net_total_cost');

        $feesCollected = 0.0;

        $totalRevenue = $directPosRevenue + $installmentFinanced + $interestEarned + $serviceRevenue + $feesCollected;

        // 2. Cost of Goods Sold (historical sale_items.unit_cost with fallback to product cost_price)
        $cogsQuery = DB::table('sale_items as si')
            ->join('sales as s', 's.id', '=', 'si.sale_id')
            ->join('products as p', 'p.id', '=', 'si.product_id')
            ->where('s.status', 'posted')
            ->whereIn('s.branch_id', $branchIds)
            ->when($data['from'] ?? null, fn ($q, $d) => $q->whereDate('s.created_at', '>=', $d))
            ->when($data['to'] ?? null, fn ($q, $d) => $q->whereDate('s.created_at', '<=', $d));
        $cogsQuery = $this->applySalesMethodFilter($cogsQuery, $data['sales_method'] ?? null, 's');
        $cogs = (float) $cogsQuery->sum(DB::raw('si.quantity * COALESCE(NULLIF(si.unit_cost, 0), p.cost_price)'));

        $grossProfit = $totalRevenue - $cogs;
        $grossMarginPercent = $totalRevenue > 0 ? round(($grossProfit / $totalRevenue) * 100, 2) : 0;

        // 3. Operating Expenses (OPEX)
        $expenses = DB::table('expenses as e')
            ->leftJoin('expense_categories as ec', 'ec.id', '=', 'e.expense_category_id')
            ->where('e.status', 'approved')
            ->whereIn('e.branch_id', $branchIds)
            ->when($data['from'] ?? null, fn ($q, $d) => $q->whereDate('e.expense_date', '>=', $d))
            ->when($data['to'] ?? null, fn ($q, $d) => $q->whereDate('e.expense_date', '<=', $d))
            ->select('ec.name as category_name', DB::raw('SUM(e.amount) as total_amount'))
            ->groupBy('ec.name')
            ->get();

        $totalExpenses = (float) $expenses->sum('total_amount');
        $netProfit = $grossProfit - $totalExpenses;
        $netMarginPercent = $totalRevenue > 0 ? round(($netProfit / $totalRevenue) * 100, 2) : 0;

        $payload = [
            'turnover' => $totalRevenue,
            'total_revenue' => $totalRevenue,
            'cash_sales' => $directPosRevenue,
            'cash_only_sales' => $cashSales,
            'card_sales' => $cardSales,
            'bank_transfer_sales' => $bankSales,
            'installment_financed' => $installmentFinanced,
            'interest_earned' => $interestEarned,
            'service_revenue' => $serviceRevenue,
            'fees_collected' => $feesCollected,
            'cogs' => $cogs,
            'gross_profit' => $grossProfit,
            'gross_margin_percent' => $grossMarginPercent,
            'expenses' => $expenses,
            'total_expenses' => $totalExpenses,
            'net_profit' => $netProfit,
            'net_margin_percent' => $netMarginPercent,
            'fiscal_year_start' => SystemPolicy::get('fiscal_year_start', '01-01'),
            'fiscal_ytd_start' => SystemPolicy::fiscalYearStartDate($data['to'] ?? null),
        ];

        return response()->json([
            'data' => $payload,
            ...$payload,
        ]);
    }

    public function productPerformance(Request $r)
    {
        $data = $this->reportFilters($r);

        $branchIds = $this->branchScope($r, DB::table('branches'), 'id')
            ->when($data['branch_id'] ?? null, fn ($q, $id) => $q->where('id', $id))
            ->pluck('id');

        $query = DB::table('products as p')
            ->leftJoin('categories as cat', 'cat.id', '=', 'p.category_id')
            ->leftJoin('brands as b', 'b.id', '=', 'p.brand_id')
            ->select(
                'p.id',
                'p.sku',
                'p.name',
                'cat.name as category',
                'b.name as brand',
                'p.cost_price as unit_cost',
                'p.cash_price as unit_price'
            );

        if ($r->filled('category_id')) {
            $query->where('p.category_id', $r->category_id);
        }
        if ($r->filled('search')) {
            $s = '%'.$r->search.'%';
            $query->where(function ($q) use ($s) {
                $q->where('p.name', 'like', $s)
                  ->orWhere('p.sku', 'like', $s);
            });
        }

        $products = $query->get();
        $productIds = $products->pluck('id');

        // Sales totals & historical COGS per product
        $salesStatsQuery = DB::table('sale_items as si')
            ->join('sales as s', 's.id', '=', 'si.sale_id')
            ->join('products as prod', 'prod.id', '=', 'si.product_id')
            ->where('s.status', 'posted')
            ->whereIn('s.branch_id', $branchIds)
            ->whereIn('si.product_id', $productIds)
            ->when($data['from'] ?? null, fn ($q, $d) => $q->whereDate('s.created_at', '>=', $d))
            ->when($data['to'] ?? null, fn ($q, $d) => $q->whereDate('s.created_at', '<=', $d));
        $salesStatsQuery = $this->applySalesMethodFilter($salesStatsQuery, $data['sales_method'] ?? null, 's');
        $salesStats = $salesStatsQuery->select(
                'si.product_id',
                DB::raw('COALESCE(SUM(si.quantity), 0) as units_sold'),
                DB::raw('COALESCE(SUM(si.line_total), 0) as total_revenue'),
                DB::raw('COALESCE(SUM(si.quantity * COALESCE(NULLIF(si.unit_cost, 0), prod.cost_price)), 0) as total_cost')
            )
            ->groupBy('si.product_id')
            ->get()
            ->keyBy('product_id');

        // Current stock on hand across authorized branches
        $stockStats = DB::table('stock_balances as sb')
            ->join('inventory_locations as il', 'il.id', '=', 'sb.inventory_location_id')
            ->whereIn('il.branch_id', $branchIds)
            ->whereIn('sb.product_id', $productIds)
            ->select('sb.product_id', DB::raw('COALESCE(SUM(sb.quantity), 0) as stock_qty'))
            ->groupBy('sb.product_id')
            ->get()
            ->keyBy('product_id');

        $canViewCost = $this->canViewCost($r);
        $rows = $products->map(function ($p) use ($salesStats, $stockStats, $canViewCost) {
            $sale = $salesStats->get($p->id);
            $stock = $stockStats->get($p->id);

            $unitsSold = (float) ($sale->units_sold ?? 0);
            $totalRev = (float) ($sale->total_revenue ?? 0);
            $totalCost = (float) ($sale->total_cost ?? 0);
            $unitCost = $unitsSold > 0 ? round($totalCost / $unitsSold, 2) : (float) $p->unit_cost;
            $unitPrice = (float) $p->unit_price;
            $grossProfit = $totalRev - $totalCost;
            $margin = $totalRev > 0 ? round(($grossProfit / $totalRev) * 100, 1) : 0;

            return [
                'id' => $p->id,
                'sku' => $p->sku,
                'name' => $p->name,
                'category' => $p->category ?: 'General Goods',
                'brand' => $p->brand ?: 'Standard',
                'stock' => (float) ($stock->stock_qty ?? 0),
                'units_sold' => $unitsSold,
                'unit_cost' => $canViewCost ? $unitCost : null,
                'unit_price' => $unitPrice,
                'total_revenue' => $totalRev,
                'total_cost' => $canViewCost ? $totalCost : null,
                'gross_profit' => $canViewCost ? $grossProfit : null,
                'margin_percent' => $canViewCost ? $margin : null,
                'tier' => $canViewCost ? ($margin > 25 ? 'High Margin (A)' : ($margin > 15 ? 'Standard (B)' : 'Volume Driver (C)')) : null,
            ];
        });

        return response()->json(['data' => $rows->values()]);
    }

    public function vehicleLoadingUnloading(Request $r)
    {
        Gate::authorize('reports.view');
        $canViewCost = $this->canViewCost($r);
        $data = $r->validate([
            'branch_id' => 'nullable|integer|exists:branches,id',
            'date' => 'nullable|date_format:Y-m-d',
            'from' => 'nullable|date_format:Y-m-d',
            'to' => 'nullable|date_format:Y-m-d|after_or_equal:from',
            'trip_id' => 'nullable|integer|exists:trips,id',
            'vehicle_id' => 'nullable|integer|exists:vehicles,id',
            'sales_method' => 'nullable|string',
        ]);
        if (! empty($data['branch_id'])) {
            BranchAccess::ensure($r->user(), (int) $data['branch_id']);
        }

        $fromDate = $data['from'] ?? $data['date'] ?? now()->toDateString();
        $toDate = $data['to'] ?? $data['date'] ?? now()->toDateString();

        $branchIds = $this->branchScope($r, DB::table('branches'), 'id')
            ->when($data['branch_id'] ?? null, fn ($q, $id) => $q->where('id', $id))
            ->pluck('id');

        // 1. Fetch matching trips
        $tripQuery = DB::table('trips as t')
            ->leftJoin('vehicles as v', 'v.id', '=', 't.vehicle_id')
            ->leftJoin('branches as b', 'b.id', '=', 't.branch_id')
            ->leftJoin('warehouses as w', 'w.id', '=', 't.warehouse_id')
            ->leftJoin('routes as rt', 'rt.id', '=', 't.route_id')
            ->leftJoin('users as u_driver', 'u_driver.id', '=', 't.created_by')
            ->leftJoin('users as u_loaded', 'u_loaded.id', '=', 't.loaded_by')
            ->leftJoin('users as u_appr', 'u_appr.id', '=', 't.approved_by')
            ->whereIn('t.branch_id', $branchIds)
            ->whereDate('t.scheduled_date', '>=', $fromDate)
            ->whereDate('t.scheduled_date', '<=', $toDate)
            ->when($data['trip_id'] ?? null, fn ($q, $tid) => $q->where('t.id', $tid))
            ->when($data['vehicle_id'] ?? null, fn ($q, $vid) => $q->where('t.vehicle_id', $vid))
            ->select(
                't.id',
                't.reference',
                't.status',
                't.scheduled_date',
                't.opening_mileage',
                't.closing_mileage',
                't.started_at',
                't.ended_at',
                't.branch_id',
                'b.name as branch_name',
                't.vehicle_id',
                'v.registration_number as plate_number',
                'v.model as vehicle_model',
                't.warehouse_id',
                'w.name as warehouse_name',
                't.route_id',
                'rt.name as route_name',
                'u_driver.name as driver_name',
                'u_loaded.name as loaded_by_name',
                'u_appr.name as approved_by_name'
            );

        $trips = $tripQuery->get()->map(function ($t) {
            $odoStart = (int) ($t->opening_mileage ?? 0);
            $odoEnd = (int) ($t->closing_mileage ?? 0);
            $dist = ($odoEnd > $odoStart) ? ($odoEnd - $odoStart) : 0;
            return [
                'id' => (int) $t->id,
                'reference' => $t->reference,
                'status' => $t->status,
                'scheduled_date' => $t->scheduled_date,
                'branch_id' => $t->branch_id,
                'branch_name' => $t->branch_name,
                'vehicle_id' => $t->vehicle_id,
                'plate_number' => $t->plate_number ?: 'N/A',
                'vehicle_model' => $t->vehicle_model ?: 'Lorry Van',
                'warehouse_name' => $t->warehouse_name ?: 'Main Warehouse',
                'route_name' => $t->route_name ?: 'Corridor Route',
                'driver_name' => $t->driver_name ?: 'Driver Rep',
                'loaded_by_name' => $t->loaded_by_name ?: 'Warehouse Dock Master',
                'approved_by_name' => $t->approved_by_name ?: 'Supervisor Approved',
                'opening_mileage' => $odoStart,
                'closing_mileage' => $odoEnd,
                'distance_km' => $dist,
                'started_at' => $t->started_at,
                'ended_at' => $t->ended_at,
            ];
        });

        $tripIds = $trips->pluck('id')->all();

        // 2. Loading Manifest items
        $loadingItems = collect();
        if (!empty($tripIds)) {
            $loadingItems = DB::table('manifest_lines as ml')
                ->join('products as p', 'p.id', '=', 'ml.product_id')
                ->leftJoin('categories as cat', 'cat.id', '=', 'p.category_id')
                ->leftJoin('trips as t', 't.id', '=', 'ml.trip_id')
                ->leftJoin('vehicles as v', 'v.id', '=', 't.vehicle_id')
                ->whereIn('ml.trip_id', $tripIds)
                ->select(
                    'ml.id',
                    'ml.trip_id',
                    't.reference as trip_reference',
                    'v.registration_number as plate_number',
                    'p.id as product_id',
                    'p.name as product_name',
                    'p.sku',
                    'cat.name as category',
                    'ml.quantity as loaded_qty',
                    'p.cost_price as unit_cost',
                    'p.cash_price as unit_price',
                    'ml.tracking'
                )
                ->get()
                ->map(function ($row) use ($canViewCost) {
                    $qty = (float) $row->loaded_qty;
                    $cost = (float) $row->unit_cost;
                    $price = (float) $row->unit_price;
                    return [
                        'id' => $row->id,
                        'trip_id' => $row->trip_id,
                        'trip_reference' => $row->trip_reference,
                        'plate_number' => $row->plate_number,
                        'product_id' => $row->product_id,
                        'product_name' => $row->product_name,
                        'sku' => $row->sku,
                        'category' => $row->category ?: 'General Goods',
                        'loaded_qty' => $qty,
                        'unit_cost' => $canViewCost ? $cost : null,
                        'unit_price' => $price,
                        'total_cost' => $canViewCost ? ($qty * $cost) : null,
                        'total_value' => $qty * $price,
                        'tracking' => $row->tracking ? json_decode($row->tracking, true) : null,
                    ];
                });
        }

        // 3. Sales & En-route item details
        $salesItems = collect();
        if (!empty($tripIds)) {
            $salesQuery = DB::table('sales as s')
                ->join('sale_items as si', 'si.sale_id', '=', 's.id')
                ->join('products as p', 'p.id', '=', 'si.product_id')
                ->leftJoin('categories as cat', 'cat.id', '=', 'p.category_id')
                ->leftJoin('customers as c', 'c.id', '=', 's.customer_id')
                ->leftJoin('users as u', 'u.id', '=', 's.created_by')
                ->leftJoin('trips as t', 't.id', '=', 's.trip_id')
                ->leftJoin('vehicles as v', 'v.id', '=', 't.vehicle_id')
                ->whereIn('s.trip_id', $tripIds)
                ->where('s.status', 'posted');

            $salesQuery = $this->applySalesMethodFilter($salesQuery, $data['sales_method'] ?? null, 's');

            $salesItems = $salesQuery->select(
                    'si.id',
                    's.id as sale_id',
                    's.trip_id',
                    DB::raw('COALESCE(s.document_number, s.reference) as invoice_no'),
                    's.created_at',
                    'v.registration_number as plate_number',
                    'c.name as customer_name',
                    'c.phone as customer_phone',
                    'p.id as product_id',
                    'p.name as product_name',
                    'p.sku',
                    'cat.name as category',
                    'si.quantity as qty',
                    'si.unit_price',
                    'si.unit_cost',
                    'si.line_total',
                    'si.discount',
                    'u.name as cashier_name'
                )
                ->orderByDesc('s.created_at')
                ->get();
        }

        // Fetch payment methods for these sales
        $saleIds = $salesItems->pluck('sale_id')->unique()->all();
        $payments = !empty($saleIds)
            ? DB::table('sale_payments')->whereIn('sale_id', $saleIds)->get()->groupBy('sale_id')
            : collect();

        $mappedSales = $salesItems->map(function ($si) use ($payments) {
            $salePays = $payments->get($si->sale_id, collect());
            $primaryMethod = $salePays->first()?->method ?? 'cash';
            $methodFormatted = match ($primaryMethod) {
                'cash' => 'Cash',
                'card' => 'Card',
                'bank_transfer' => 'Bank Transfer',
                'installment' => 'Installment Plan',
                default => ucfirst($primaryMethod)
            };

            $qty = (float) $si->qty;
            $unitPrice = (float) $si->unit_price;
            $unitCost = (float) ($si->unit_cost ?? 0);
            $lineTotal = (float) $si->line_total;
            $grossProfit = $lineTotal - ($unitCost * $qty);
            $margin = $lineTotal > 0 ? round(($grossProfit / $lineTotal) * 100, 1) : 0;

            return [
                'id' => $si->id,
                'sale_id' => $si->sale_id,
                'trip_id' => $si->trip_id,
                'invoice_no' => $si->invoice_no,
                'date' => substr($si->created_at, 0, 10),
                'time' => substr($si->created_at, 11, 5),
                'plate_number' => $si->plate_number,
                'customer_name' => $si->customer_name ?: 'Walk-in Customer',
                'customer_phone' => $si->customer_phone ?: '—',
                'product_id' => $si->product_id,
                'product_name' => $si->product_name,
                'sku' => $si->sku,
                'category' => $si->category ?: 'General Goods',
                'qty' => $qty,
                'unit_price' => $unitPrice,
                'unit_cost' => $unitCost,
                'line_total' => $lineTotal,
                'gross_profit' => $grossProfit,
                'margin_percent' => $margin,
                'payment_method' => $methodFormatted,
                'cashier_name' => $si->cashier_name ?: 'Field Cashier',
            ];
        });

        // 4. Unloading items
        $unloadingItems = collect();
        if (!empty($tripIds)) {
            $unloadingItems = DB::table('unload_lines as ul')
                ->join('unload_reconciliations as ur', 'ur.id', '=', 'ul.unload_reconciliation_id')
                ->join('products as p', 'p.id', '=', 'ul.product_id')
                ->leftJoin('categories as cat', 'cat.id', '=', 'p.category_id')
                ->leftJoin('trips as t', 't.id', '=', 'ur.trip_id')
                ->leftJoin('vehicles as v', 'v.id', '=', 't.vehicle_id')
                ->whereIn('ur.trip_id', $tripIds)
                ->select(
                    'ul.id',
                    'ur.id as reconciliation_id',
                    'ur.trip_id',
                    'ur.status as reconciliation_status',
                    'v.registration_number as plate_number',
                    'p.id as product_id',
                    'p.name as product_name',
                    'p.sku',
                    'cat.name as category',
                    'ul.expected',
                    'ul.counted',
                    'ul.damaged',
                    'ul.reason',
                    'ul.tracking',
                    'p.cost_price as unit_cost',
                    'p.cash_price as unit_price'
                )
                ->get()
                ->map(function ($row) use ($canViewCost) {
                    $exp = (float) $row->expected;
                    $cnt = (float) $row->counted;
                    $dmg = (float) $row->damaged;
                    $diff = $cnt - $exp;
                    return [
                        'id' => $row->id,
                        'reconciliation_id' => $row->reconciliation_id,
                        'trip_id' => $row->trip_id,
                        'reconciliation_status' => $row->reconciliation_status,
                        'plate_number' => $row->plate_number,
                        'product_id' => $row->product_id,
                        'product_name' => $row->product_name,
                        'sku' => $row->sku,
                        'category' => $row->category ?: 'General Goods',
                        'expected_qty' => $exp,
                        'counted_qty' => $cnt,
                        'damaged_qty' => $dmg,
                        'variance_qty' => $diff,
                        'unit_cost' => $canViewCost ? (float) $row->unit_cost : null,
                        'reason' => $row->reason ?: '—',
                        'status' => $diff === 0.0 && $dmg === 0.0 ? 'Matched Clean' : ($dmg > 0 ? 'Damaged Reported' : ($diff < 0 ? 'Shortage / Missing' : 'Excess Count')),
                    ];
                });
        }

        // 5. Trip Discrepancies (Damage & Missing)
        $discrepancies = collect();
        if (!empty($tripIds)) {
            $discrepancies = DB::table('trip_discrepancies as td')
                ->leftJoin('unload_lines as ul', 'ul.id', '=', 'td.unload_line_id')
                ->leftJoin('products as p', 'p.id', '=', 'ul.product_id')
                ->leftJoin('categories as cat', 'cat.id', '=', 'p.category_id')
                ->leftJoin('trips as t', 't.id', '=', 'td.trip_id')
                ->leftJoin('vehicles as v', 'v.id', '=', 't.vehicle_id')
                ->leftJoin('users as u_inv', 'u_inv.id', '=', 'td.investigated_by')
                ->leftJoin('users as u_appr', 'u_appr.id', '=', 'td.approved_by')
                ->whereIn('td.trip_id', $tripIds)
                ->select(
                    'td.id',
                    'td.trip_id',
                    'v.registration_number as plate_number',
                    'p.id as product_id',
                    'p.name as product_name',
                    'p.sku',
                    'cat.name as category',
                    'td.missing',
                    'td.excess',
                    'td.damaged',
                    'td.reason',
                    'td.investigation',
                    'td.status',
                    'p.cost_price as unit_cost',
                    'u_inv.name as investigator_name',
                    'u_appr.name as approver_name'
                )
                ->get()
                ->map(function ($row) use ($canViewCost) {
                    $missing = (float) $row->missing;
                    $damaged = (float) $row->damaged;
                    $cost = (float) ($row->unit_cost ?? 0);
                    $totalLoss = ($missing + $damaged) * $cost;
                    return [
                        'id' => $row->id,
                        'trip_id' => $row->trip_id,
                        'plate_number' => $row->plate_number,
                        'product_id' => $row->product_id,
                        'product_name' => $row->product_name ?: 'Transit Item',
                        'sku' => $row->sku ?: 'SKU-UNKNOWN',
                        'category' => $row->category ?: 'General Goods',
                        'missing_qty' => $missing,
                        'excess_qty' => (float) $row->excess,
                        'damaged_qty' => $damaged,
                        'unit_cost' => $canViewCost ? $cost : null,
                        'total_loss_value' => $canViewCost ? $totalLoss : null,
                        'reason' => $row->reason ?: 'Transit variance',
                        'investigation' => $row->investigation ?: 'Pending supervisor audit',
                        'status' => $row->status,
                        'investigator_name' => $row->investigator_name ?: 'Auditor',
                        'approver_name' => $row->approver_name ?: 'Pending Approval',
                    ];
                });
        }

        // Summary calculations
        $totalLoadedUnits = $loadingItems->sum('loaded_qty');
        $totalLoadedValue = $loadingItems->sum('total_value');
        $totalSoldUnits = $mappedSales->sum('qty');
        $totalSalesValue = $mappedSales->sum('line_total');
        $totalUnloadedUnits = $unloadingItems->sum('counted_qty');
        $totalDamagedUnits = $discrepancies->sum('damaged_qty') + $unloadingItems->sum('damaged_qty');
        $totalMissingUnits = $discrepancies->sum('missing_qty');
        $totalLossValue = $canViewCost ? $discrepancies->sum('total_loss_value') : null;
        $totalCashCollected = $mappedSales->where('payment_method', 'Cash')->sum('line_total');

        return response()->json([
            'status' => 'success',
            'filters' => [
                'from' => $fromDate,
                'to' => $toDate,
                'trip_id' => $data['trip_id'] ?? null,
                'branch_id' => $data['branch_id'] ?? null,
            ],
            'summary' => [
                'total_trips' => $trips->count(),
                'total_loaded_units' => $totalLoadedUnits,
                'total_loaded_value' => $totalLoadedValue,
                'total_sold_units' => $totalSoldUnits,
                'total_sales_value' => $totalSalesValue,
                'total_unloaded_units' => $totalUnloadedUnits,
                'total_missing_units' => $totalMissingUnits,
                'total_damaged_units' => $totalDamagedUnits,
                'total_discrepancy_loss' => $totalLossValue,
                'total_cash_collected' => $totalCashCollected,
                'total_distance_km' => $trips->sum('distance_km'),
            ],
            'trips' => $trips->values(),
            'loading_report' => $loadingItems->values(),
            'sales_report' => $mappedSales->values(),
            'unloading_report' => $unloadingItems->values(),
            'discrepancies_report' => $discrepancies->values(),
        ]);
    }

    public function vehicleSales(Request $r)
    {
        Gate::authorize('reports.view');
        $canViewCost = $this->canViewCost($r);
        $data = $r->validate([
            'branch_id' => 'nullable|integer|exists:branches,id',
            'vehicle_id' => 'nullable|integer|exists:vehicles,id',
            'from' => 'nullable|date_format:Y-m-d',
            'to' => 'nullable|date_format:Y-m-d|after_or_equal:from',
            'sales_method' => 'nullable|string|in:all,direct,installment,direct_vehicle,installment_vehicle,vehicle',
            'search' => 'nullable|string|max:120',
            'per_page' => 'sometimes|integer|min:1|max:500',
        ]);
        if (! empty($data['branch_id'])) {
            BranchAccess::ensure($r->user(), (int) $data['branch_id']);
        }

        $perPage = (int) ($data['per_page'] ?? 100);
        $salesMethod = $data['sales_method'] ?? 'all';
        $normalizedMethod = match ($salesMethod) {
            'direct', 'direct_vehicle' => 'direct',
            'installment', 'installment_vehicle' => 'installment',
            default => 'all',
        };

        $baseQuery = DB::table('sales as s')
            ->leftJoin('inventory_locations as il', 'il.id', '=', 's.inventory_location_id')
            ->leftJoin('trips as t', 't.id', '=', 's.trip_id')
            ->leftJoin('vehicles as v', function ($join) {
                $join->on('v.id', '=', DB::raw('COALESCE(t.vehicle_id, il.vehicle_id)'));
            })
            ->leftJoin('routes as rt', 'rt.id', '=', 't.route_id')
            ->leftJoin('branches as b', 'b.id', '=', 's.branch_id')
            ->leftJoin('customers as c', 'c.id', '=', 's.customer_id')
            ->leftJoin('users as u', 'u.id', '=', 's.created_by')
            ->where('s.status', 'posted')
            ->where(function ($q) {
                $q->whereNotNull('s.trip_id')
                    ->orWhere('il.type', 'vehicle');
            });

        $this->branchScope($r, $baseQuery, 's.branch_id');

        if (! empty($data['branch_id'])) {
            $baseQuery->where('s.branch_id', (int) $data['branch_id']);
        }
        if (! empty($data['vehicle_id'])) {
            $vehicleId = (int) $data['vehicle_id'];
            $baseQuery->where(function ($q) use ($vehicleId) {
                $q->where('t.vehicle_id', $vehicleId)
                    ->orWhere('il.vehicle_id', $vehicleId);
            });
        }
        if (! empty($data['from'])) {
            $baseQuery->whereDate('s.created_at', '>=', $data['from']);
        }
        if (! empty($data['to'])) {
            $baseQuery->whereDate('s.created_at', '<=', $data['to']);
        }
        if ($normalizedMethod === 'direct') {
            $this->applySalesMethodFilter($baseQuery, 'direct', 's');
        } elseif ($normalizedMethod === 'installment') {
            $this->applySalesMethodFilter($baseQuery, 'installment', 's');
        }

        if (! empty($data['search'])) {
            $term = '%'.trim($data['search']).'%';
            $baseQuery->where(function ($q) use ($term) {
                $q->where('s.reference', 'like', $term)
                    ->orWhere('s.document_number', 'like', $term)
                    ->orWhere('c.name', 'like', $term)
                    ->orWhere('c.phone', 'like', $term)
                    ->orWhere('v.registration_number', 'like', $term)
                    ->orWhere('v.model', 'like', $term)
                    ->orWhere('rt.name', 'like', $term)
                    ->orWhere('t.reference', 'like', $term)
                    ->orWhere('u.name', 'like', $term)
                    ->orWhereExists(function ($sub) use ($term) {
                        $sub->select(DB::raw(1))
                            ->from('sale_items as si_s')
                            ->join('products as p_s', 'p_s.id', '=', 'si_s.product_id')
                            ->whereColumn('si_s.sale_id', 's.id')
                            ->where(function ($pq) use ($term) {
                                $pq->where('p_s.name', 'like', $term)
                                    ->orWhere('p_s.sku', 'like', $term);
                            });
                    });
            });
        }

        $matchingSales = (clone $baseQuery)
            ->select(
                's.id',
                DB::raw('COALESCE(s.document_number, s.reference) as invoice_no'),
                's.created_at',
                's.tax_total',
                's.total',
                's.branch_id',
                'b.name as branch_name',
                's.trip_id',
                't.reference as trip_reference',
                'rt.name as route_name',
                DB::raw('COALESCE(t.vehicle_id, il.vehicle_id) as resolved_vehicle_id'),
                'v.registration_number as plate_number',
                'v.make as vehicle_make',
                'v.model as vehicle_model',
                'c.name as customer_name',
                'c.phone as customer_phone',
                'u.name as operator'
            )
            ->orderByDesc('s.created_at')
            ->orderByDesc('s.id')
            ->get();

        $allSaleIds = $matchingSales->pluck('id')->all();

        $itemsBySale = ! empty($allSaleIds)
            ? DB::table('sale_items as si')
                ->join('products as p', 'p.id', '=', 'si.product_id')
                ->whereIn('si.sale_id', $allSaleIds)
                ->select(
                    'si.sale_id',
                    'p.id as product_id',
                    'p.sku',
                    'p.name as product_name',
                    'si.quantity',
                    'si.unit_price',
                    'si.line_total',
                    DB::raw('COALESCE(NULLIF(si.unit_cost, 0), p.cost_price, 0) as unit_cost')
                )
                ->get()
                ->groupBy('sale_id')
            : collect();

        $paymentsBySale = ! empty($allSaleIds)
            ? DB::table('sale_payments')
                ->whereIn('sale_id', $allSaleIds)
                ->get()
                ->groupBy('sale_id')
            : collect();

        $installmentsBySale = ! empty($allSaleIds)
            ? DB::table('installment_accounts')
                ->whereIn('sale_id', $allSaleIds)
                ->select('sale_id', 'document_number', 'principal', 'interest', 'deposit', 'status')
                ->get()
                ->keyBy('sale_id')
            : collect();

        $enrichedSales = $matchingSales->map(function ($s) use ($itemsBySale, $paymentsBySale, $installmentsBySale, $canViewCost) {
            $saleItems = $itemsBySale->get($s->id, collect());
            $salePayments = $paymentsBySale->get($s->id, collect());
            $instAcc = $installmentsBySale->get($s->id);

            $primaryMethod = strtolower((string) ($salePayments->first()?->method ?? ($instAcc ? 'installment' : 'cash')));
            $isInstallment = $instAcc !== null || $primaryMethod === 'installment';

            $methodLabel = match (true) {
                $isInstallment => 'Installment Plan',
                $primaryMethod === 'card' => 'Card',
                $primaryMethod === 'bank_transfer' => 'Bank Transfer',
                default => 'Cash',
            };

            $unitsSold = (float) $saleItems->sum('quantity');
            $costTotal = (float) $saleItems->sum(fn ($it) => (float) $it->quantity * (float) $it->unit_cost);
            $totalAmount = (float) $s->total;
            $taxTotal = (float) ($s->tax_total ?? 0);
            $netRevenue = max(0.0, $totalAmount - $taxTotal);
            $grossProfit = $netRevenue - $costTotal;
            $marginPercent = $netRevenue > 0 ? round(($grossProfit / $netRevenue) * 100, 1) : 0.0;

            $depositPaid = $isInstallment
                ? (float) ($instAcc->deposit ?? $salePayments->where('method', '!=', 'installment')->sum('amount'))
                : (float) $salePayments->sum('amount');
            if (! $isInstallment && $depositPaid <= 0) {
                $depositPaid = $totalAmount;
            }
            $financedPrincipal = $isInstallment ? (float) ($instAcc->principal ?? max(0, $totalAmount - $depositPaid)) : 0.0;

            $itemsSummary = $saleItems->map(fn ($it) => $it->product_name.' × '.(float) $it->quantity)->implode(', ');

            $vehicleLabel = trim(implode(' ', array_filter([$s->vehicle_make ?? '', $s->vehicle_model ?? '']))) ?: 'Delivery Van';

            return [
                'id' => (int) $s->id,
                'invoice_no' => $s->invoice_no,
                'date' => substr((string) $s->created_at, 0, 10),
                'time' => substr((string) $s->created_at, 11, 5),
                'vehicle_id' => $s->resolved_vehicle_id ? (int) $s->resolved_vehicle_id : null,
                'plate_number' => $s->plate_number ?: 'Unassigned Van',
                'vehicle_model' => $vehicleLabel,
                'trip_id' => $s->trip_id ? (int) $s->trip_id : null,
                'trip_reference' => $s->trip_reference ?: '—',
                'route_name' => $s->route_name ?: 'Mobile Field Route',
                'branch_name' => $s->branch_name ?: 'Main Hub',
                'customer_name' => $s->customer_name ?: 'Walk-in Customer',
                'customer_phone' => $s->customer_phone ?: '—',
                'sales_type' => $isInstallment ? 'installment' : 'direct',
                'sales_type_label' => $isInstallment ? 'Installment Sale' : 'Direct Sale',
                'payment_method' => $methodLabel,
                'installment_account_no' => $instAcc->document_number ?? null,
                'items_count' => $saleItems->count(),
                'units_sold' => $unitsSold,
                'items_summary' => $itemsSummary ?: 'General Stock',
                'cost_total' => $canViewCost ? round($costTotal, 2) : null,
                'tax_total' => round($taxTotal, 2),
                'net_revenue' => round($netRevenue, 2),
                'total_amount' => round($totalAmount, 2),
                'deposit_paid' => round($depositPaid, 2),
                'financed_principal' => round($financedPrincipal, 2),
                'gross_profit' => $canViewCost ? round($grossProfit, 2) : null,
                'margin_percent' => $canViewCost ? $marginPercent : null,
                'operator' => $s->operator ?: 'Field Officer',
            ];
        });

        // Summary KPIs across full matching set
        $directRows = $enrichedSales->where('sales_type', 'direct');
        $installmentRows = $enrichedSales->where('sales_type', 'installment');

        $totalRevenue = (float) $enrichedSales->sum('total_amount');
        $totalTax = (float) $enrichedSales->sum('tax_total');
        $netRevenueTotal = (float) $enrichedSales->sum('net_revenue');
        $directRevenue = (float) $directRows->sum('total_amount');
        $installmentRevenue = (float) $installmentRows->sum('total_amount');
        $totalCost = $canViewCost ? (float) $enrichedSales->sum('cost_total') : null;
        $grossProfitTotal = $canViewCost ? ($netRevenueTotal - (float) $totalCost) : null;
        $avgMargin = ($canViewCost && $netRevenueTotal > 0) ? round(($grossProfitTotal / $netRevenueTotal) * 100, 1) : null;

        // Grouped Vehicle Breakdown
        $byVehicle = $enrichedSales
            ->groupBy(fn ($row) => $row['vehicle_id'] ? 'V:'.$row['vehicle_id'] : 'P:'.$row['plate_number'])
            ->map(function ($group) use ($canViewCost) {
                $first = $group->first();
                $directGrp = $group->where('sales_type', 'direct');
                $instGrp = $group->where('sales_type', 'installment');
                $totRev = (float) $group->sum('total_amount');
                $totNetRev = (float) $group->sum('net_revenue');
                $totProfit = $canViewCost ? (float) $group->sum('gross_profit') : null;

                return [
                    'vehicle_id' => $first['vehicle_id'],
                    'plate_number' => $first['plate_number'],
                    'vehicle_model' => $first['vehicle_model'],
                    'trips_count' => $group->pluck('trip_id')->filter()->unique()->count(),
                    'total_invoices' => $group->count(),
                    'direct_invoices' => $directGrp->count(),
                    'installment_invoices' => $instGrp->count(),
                    'direct_revenue' => round((float) $directGrp->sum('total_amount'), 2),
                    'installment_revenue' => round((float) $instGrp->sum('total_amount'), 2),
                    'deposits_collected' => round((float) $instGrp->sum('deposit_paid'), 2),
                    'cash_received_total' => round((float) $group->sum('deposit_paid'), 2),
                    'financed_principal' => round((float) $instGrp->sum('financed_principal'), 2),
                    'total_revenue' => round($totRev, 2),
                    'net_revenue' => round($totNetRev, 2),
                    'gross_profit' => $canViewCost ? round((float) $totProfit, 2) : null,
                    'margin_percent' => ($canViewCost && $totNetRev > 0) ? round(((float) $totProfit / $totNetRev) * 100, 1) : null,
                    'units_sold' => (float) $group->sum('units_sold'),
                ];
            })
            ->sortByDesc('total_revenue')
            ->values();

        $totalRowsCount = $enrichedSales->count();
        $slicedSales = $enrichedSales->slice(0, $perPage)->values();

        return response()->json([
            'status' => 'success',
            'filters' => [
                'from' => $data['from'] ?? null,
                'to' => $data['to'] ?? null,
                'branch_id' => $data['branch_id'] ?? null,
                'vehicle_id' => $data['vehicle_id'] ?? null,
                'sales_method' => $normalizedMethod,
            ],
            'summary' => [
                'total_invoices' => $totalRowsCount,
                'direct_invoices' => $directRows->count(),
                'installment_invoices' => $installmentRows->count(),
                'total_sales_revenue' => round($totalRevenue, 2),
                'direct_sales_revenue' => round($directRevenue, 2),
                'installment_sales_revenue' => round($installmentRevenue, 2),
                'installment_deposits_total' => round((float) $installmentRows->sum('deposit_paid'), 2),
                'installment_principal_total' => round((float) $installmentRows->sum('financed_principal'), 2),
                'cash_received_total' => round((float) $enrichedSales->sum('deposit_paid'), 2),
                'total_units_sold' => (float) $enrichedSales->sum('units_sold'),
                'total_cost' => $canViewCost ? round((float) $totalCost, 2) : null,
                'gross_profit' => $canViewCost ? round((float) $grossProfitTotal, 2) : null,
                'avg_margin_percent' => $avgMargin,
                'active_vehicles_count' => $byVehicle->count(),
            ],
            'by_vehicle' => $byVehicle,
            'data' => $slicedSales,
            'total' => $totalRowsCount,
        ]);
    }

    private function query(Request $r, string $type)
    {
        if (in_array($type, ['dues', 'arrears'], true)) {
            $user = $r->user();
            abort_unless(
                $user && (
                    $user->can('reports.view')
                    || $user->can('installments.view')
                    || $user->can('collections.create')
                ),
                403,
                'This action is unauthorized.'
            );
        } elseif ($type === 'stock') {
            $user = $r->user();
            abort_unless(
                $user && (
                    $user->can('reports.view')
                    || $user->can('inventory.view')
                    || $user->can('inventory.transfer')
                    || $user->can('inventory.adjust')
                    || $user->can('inventory.approve')
                    || $user->can('warehouses.view')
                ),
                403,
                'This action is unauthorized.'
            );
        } elseif (in_array($type, ['staff-wallets', 'wallets'], true)) {
            $user = $r->user();
            abort_unless(
                $user && (
                    $user->can('reports.view')
                    || $user->can('wallets.view')
                    || $user->can('wallets.create')
                    || $user->can('wallets.approve')
                ),
                403,
                'This action is unauthorized.'
            );
        } elseif ($type === 'reconciliation') {
            $user = $r->user();
            abort_unless(
                $user && (
                    $user->can('reports.view')
                    || $user->can('inventory.investigate')
                    || $user->can('inventory.approve')
                    || $user->can('trips.view')
                    || $user->can('inventory.view')
                ),
                403,
                'This action is unauthorized.'
            );
        } else {
            Gate::authorize('reports.view');
        }
        $data = $r->validate([
            'branch_id' => 'nullable|integer|exists:branches,id',
            'from' => 'nullable|date_format:Y-m-d',
            'to' => 'nullable|date_format:Y-m-d|after_or_equal:from',
            'facility_role' => 'nullable|string|in:showroom,warehouse,vehicle',
            'inventory_location_id' => 'nullable|integer|exists:inventory_locations,id',
            'per_page' => 'sometimes|integer|min:1|max:500',
        ]);

        if ($type === 'stock') {
            $from = $data['from'] ?? now()->startOfMonth()->toDateString();
            $to = $data['to'] ?? now()->toDateString();
            $roleExpr = "CASE WHEN l.type = 'vehicle' THEN 'vehicle' WHEN w.warehouse_type IN ('warehouse', 'central_hub') THEN 'warehouse' WHEN w.warehouse_type IN ('showroom', 'branch_store') OR LOWER(l.name) LIKE '%showroom%' THEN 'showroom' WHEN EXISTS (SELECT 1 FROM warehouses w2 WHERE w2.branch_id = l.branch_id AND w2.warehouse_type IN ('showroom', 'branch_store')) THEN 'warehouse' ELSE 'showroom' END";

            $query = DB::table('stock_movements as m')
                ->join('inventory_locations as l', 'l.id', '=', 'm.inventory_location_id')
                ->leftJoin('warehouses as w', 'w.id', '=', 'l.warehouse_id')
                ->join('products as p', 'p.id', '=', 'm.product_id')
                ->select(
                    'l.branch_id',
                    'm.inventory_location_id',
                    'm.product_id',
                    'p.sku',
                    'p.name as product_name',
                    'p.cost_price as unit_cost',
                    'l.name as location_name',
                    'l.type as location_type',
                    'w.warehouse_type',
                    DB::raw("{$roleExpr} as facility_role"),
                    DB::raw("COALESCE(SUM(CASE WHEN DATE(m.created_at) < ? THEN m.quantity ELSE 0 END), 0) as opening_quantity"),
                    DB::raw("COALESCE(SUM(CASE WHEN DATE(m.created_at) BETWEEN ? AND ? AND m.quantity > 0 THEN m.quantity ELSE 0 END), 0) as stock_in"),
                    DB::raw("COALESCE(SUM(CASE WHEN DATE(m.created_at) BETWEEN ? AND ? AND m.quantity < 0 THEN ABS(m.quantity) ELSE 0 END), 0) as stock_out"),
                    DB::raw("COALESCE(SUM(CASE WHEN DATE(m.created_at) <= ? THEN m.quantity ELSE 0 END), 0) as closing_quantity")
                )
                ->whereDate('m.created_at', '<=', $to);

            if (! $r->user()->hasRole('Super Administrator')) {
                $query->whereIn('l.branch_id', $r->user()->branches()->select('branches.id'));
            }
            if (! empty($data['branch_id'])) {
                BranchAccess::ensure($r->user(), $data['branch_id']);
                $query->where('l.branch_id', $data['branch_id']);
            }
            if (! empty($data['inventory_location_id'])) {
                $query->where('m.inventory_location_id', (int) $data['inventory_location_id']);
            }
            if (! empty($data['facility_role'])) {
                $query->whereRaw("{$roleExpr} = ?", [$data['facility_role']]);
            }

            // Bind parameters for the raw expressions (6 bindings: from, from, to, from, to, to)
            $query->addBinding([$from, $from, $to, $from, $to, $to], 'select');

            return $query
                ->groupBy('l.branch_id', 'm.inventory_location_id', 'm.product_id', 'p.sku', 'p.name', 'p.cost_price', 'l.name', 'l.type', 'w.warehouse_type')
                ->orderBy('l.branch_id')
                ->orderBy('l.name')
                ->orderBy('p.name');
        }

        if (in_array($type, ['dues', 'arrears'])) {
            $query = DB::table('v_installment_schedule_balances as v')
                ->join('installment_accounts as a', 'a.id', '=', 'v.installment_account_id')
                ->join('customers as c', 'c.id', '=', 'a.customer_id')
                ->leftJoin('branches as b', 'b.id', '=', 'a.branch_id')
                ->leftJoin('sales as s', 's.id', '=', 'a.sale_id')
                ->leftJoin('sale_items as si', function ($join) {
                    $join->on('si.sale_id', '=', 's.id')
                        ->whereRaw('si.id = (SELECT MIN(id) FROM sale_items WHERE sale_id = s.id)');
                })
                ->leftJoin('products as p', 'p.id', '=', 'si.product_id')
                ->select(
                    'v.schedule_id',
                    'v.installment_account_id',
                    'v.branch_id',
                    'v.customer_id',
                    'v.number',
                    'v.due_date',
                    'v.principal',
                    'v.interest',
                    'v.fee',
                    'v.principal_paid',
                    'v.interest_paid',
                    'v.fee_paid',
                    'v.outstanding',
                    'a.document_number as account_number',
                    DB::raw('(a.principal + a.deposit) as total_price'),
                    'a.principal as financed_amount',
                    'a.deposit as deposit_paid',
                    'a.status as account_status',
                    'c.name as customer_name',
                    'c.phone as customer_phone',
                    'c.identity_number as customer_nic',
                    'c.address as customer_address',
                    'b.name as branch_name',
                    'p.name as product_name',
                    DB::raw('GREATEST(0, DATEDIFF(CURRENT_DATE, v.due_date)) as days_overdue')
                );

            if (! $r->user()->hasRole('Super Administrator')) {
                $query->whereIn('v.branch_id', $r->user()->branches()->select('branches.id'));
            }
            if (! empty($data['branch_id'])) {
                BranchAccess::ensure($r->user(), $data['branch_id']);
                $query->where('v.branch_id', $data['branch_id']);
            }
            if (! empty($data['from'])) {
                $query->where('v.due_date', '>=', $data['from']);
            }
            if (! empty($data['to'])) {
                $query->where('v.due_date', '<=', $data['to']);
            }
            $query->where('v.outstanding', '>', 0);
            if ($type === 'arrears') {
                $query->where('v.due_date', '<', now()->toDateString());
            }

            return $query->orderBy('v.branch_id')->orderBy('v.due_date')->orderBy('v.schedule_id');
        }

        if ($type === 'receivables') {
            // Enhanced query for receivables with joins to provide rich data
            $query = DB::table('v_receivable_balances as v')
                ->join('installment_accounts as a', 'a.id', '=', 'v.installment_account_id')
                ->join('customers as c', 'c.id', '=', 'a.customer_id')
                ->leftJoin('branches as b', 'b.id', '=', 'a.branch_id')
                ->leftJoin('sales as s', 's.id', '=', 'a.sale_id')
                ->leftJoin('sale_items as si', function ($join) {
                    $join->on('si.sale_id', '=', 's.id')
                        ->whereRaw('si.id = (SELECT MIN(id) FROM sale_items WHERE sale_id = s.id)');
                })
                ->leftJoin('products as p', 'p.id', '=', 'si.product_id')
                ->select(
                    'v.installment_account_id',
                    'v.branch_id',
                    'v.customer_id',
                    'v.outstanding',
                    'a.document_number as account_number',
                    DB::raw('(a.principal + a.deposit) as total_price'),
                    'a.principal as financed_amount',
                    'a.interest',
                    DB::raw('(a.principal + a.interest) as total_financed'),
                    'a.deposit as deposit_paid',
                    'a.status as account_status',
                    DB::raw('DATE(a.created_at) as start_date'),
                    'c.name as customer_name',
                    'c.phone as customer_phone',
                    'c.identity_number as customer_nic',
                    'b.name as branch_name',
                    'p.name as product_name'
                );

            if (! $r->user()->hasRole('Super Administrator')) {
                $query->whereIn('v.branch_id', $r->user()->branches()->select('branches.id'));
            }
            if (! empty($data['branch_id'])) {
                BranchAccess::ensure($r->user(), $data['branch_id']);
                $query->where('v.branch_id', $data['branch_id']);
            }
            if (! empty($data['from'])) {
                $query->where('a.created_at', '>=', $data['from']);
            }
            if (! empty($data['to'])) {
                $query->where('a.created_at', '<=', $data['to']);
            }

            return $query->orderBy('v.branch_id')->orderBy('v.installment_account_id');
        }

        if ($type === 'staff-wallets' || $type === 'wallets') {
            // Enhanced query for staff wallets with joins
            $query = DB::table('v_staff_wallet_balances as v')
                ->join('staff as s', 's.id', '=', 'v.staff_id')
                ->leftJoin('branches as b', 'b.id', '=', 's.branch_id')
                ->select(
                    'v.staff_id',
                    'v.branch_id',
                    'v.balance',
                    's.code as staff_code',
                    's.name as staff_name',
                    's.designation',
                    'b.name as branch_name'
                );

            if (! $r->user()->hasRole('Super Administrator')) {
                $query->whereIn('v.branch_id', $r->user()->branches()->select('branches.id'));
            }
            if (! empty($data['branch_id'])) {
                BranchAccess::ensure($r->user(), $data['branch_id']);
                $query->where('v.branch_id', $data['branch_id']);
            }
            if (! empty($data['from'])) {
                // Filter by latest entry date - would need a date column in the view
            }

            return $query->orderBy('v.branch_id')->orderBy('v.staff_id');
        }

        if ($type === 'reconciliation') {
            $roleExpr = "CASE WHEN l.type = 'vehicle' THEN 'vehicle' WHEN w.warehouse_type IN ('warehouse', 'central_hub') THEN 'warehouse' WHEN w.warehouse_type IN ('showroom', 'branch_store') OR LOWER(l.name) LIKE '%showroom%' THEN 'showroom' WHEN EXISTS (SELECT 1 FROM warehouses w2 WHERE w2.branch_id = l.branch_id AND w2.warehouse_type IN ('showroom', 'branch_store')) THEN 'warehouse' ELSE 'showroom' END";

            $query = DB::table('v_stock_ledger_reconciliation as r')
                ->leftJoin('products as p', 'p.id', '=', 'r.product_id')
                ->leftJoin('branches as b', 'b.id', '=', 'r.branch_id')
                ->leftJoin('inventory_locations as l', 'l.id', '=', 'r.inventory_location_id')
                ->leftJoin('warehouses as w', 'w.id', '=', 'l.warehouse_id')
                ->leftJoin('stock_balances as sb', function ($j) {
                    $j->on('sb.inventory_location_id', '=', 'r.inventory_location_id')
                        ->on('sb.product_id', '=', 'r.product_id');
                })
                ->select([
                    'r.branch_id',
                    'r.inventory_location_id',
                    'r.product_id',
                    'r.recorded_quantity',
                    'r.ledger_quantity',
                    'r.variance',
                    'r.ledger_quantity as system_qty',
                    'r.recorded_quantity as physical_qty',
                    'p.name as product_name',
                    'p.sku',
                    'b.name as branch_name',
                    'l.name as location_name',
                    'l.type as location_type',
                    'w.warehouse_type',
                    DB::raw("{$roleExpr} as facility_role"),
                    DB::raw('COALESCE(sb.average_cost, p.cost_price, 0) as unit_cost'),
                ]);

            if (! $r->user()->hasRole('Super Administrator')) {
                $query->whereIn('r.branch_id', $r->user()->branches()->select('branches.id'));
            }
            if (! empty($data['branch_id'])) {
                BranchAccess::ensure($r->user(), $data['branch_id']);
                $query->where('r.branch_id', $data['branch_id']);
            }
            if ($r->boolean('variance_only') || $r->boolean('only_variance')) {
                $query->where('r.variance', '!=', 0);
            }

            return $query->orderBy('r.branch_id')->orderBy('r.product_id');
        }

        $view = match ($type) {
            'sales' => 'v_daily_sales',
            'stock' => 'v_stock_availability',
            default => 'v_daily_sales'
        };
        $query = DB::table($view);
        if (! $r->user()->hasRole('Super Administrator')) {
            $query->whereIn('branch_id', $r->user()->branches()->select('branches.id'));
        }
        if (! empty($data['branch_id'])) {
            BranchAccess::ensure($r->user(), $data['branch_id']);
            $query->where('branch_id', $data['branch_id']);
        }
        $date = $type === 'sales' ? 'business_date' : null;
        if ($date) {
            if (! empty($data['from'])) {
                $query->where($date, '>=', $data['from']);
            }
            if (! empty($data['to'])) {
                $query->where($date, '<=', $data['to']);
            }
        }

        return $query->orderBy('branch_id')->orderBy(match ($type) {
            'sales' => 'business_date',
            'stock', 'reconciliation' => 'product_id',
            'staff-wallets', 'wallets' => 'staff_id',
            default => 'branch_id'
        });
    }

    public function index(Request $r, string $type)
    {
        $paginated = $this->query($r, $type)->paginate($r->integer('per_page', 25));
        if (in_array($type, ['dues', 'arrears'], true)) {
            $this->enrichDuesAndArrearsRows($paginated->getCollection());
        }

        return $paginated;
    }

    /**
     * Resolve real collector_name and route_name for dues and arrears schedule rows.
     */
    private function enrichDuesAndArrearsRows(\Illuminate\Support\Collection $rows): void
    {
        if ($rows->isEmpty()) {
            return;
        }

        $accountIds = $rows->pluck('installment_account_id')->filter()->unique()->values()->all();
        $customerIds = $rows->pluck('customer_id')->filter()->unique()->values()->all();
        $branchIds = $rows->pluck('branch_id')->filter()->unique()->values()->all();

        $accountMeta = $accountIds !== []
            ? DB::table('installment_accounts as a')
                ->leftJoin('sales as s', 's.id', '=', 'a.sale_id')
                ->leftJoin('users as seller', 'seller.id', '=', 's.created_by')
                ->leftJoin('trips as tr', 'tr.id', '=', 's.trip_id')
                ->leftJoin('routes as rt', 'rt.id', '=', 'tr.route_id')
                ->whereIn('a.id', $accountIds)
                ->get([
                    'a.id',
                    's.trip_id',
                    'seller.name as seller_name',
                    'tr.route_id as sale_route_id',
                    'rt.name as sale_route_name',
                ])
                ->keyBy('id')
            : collect();

        $pinnedRoutesByCustomer = $customerIds !== []
            ? DB::table('route_stops as rs')
                ->join('routes as rt', 'rt.id', '=', 'rs.route_id')
                ->whereIn('rs.customer_id', $customerIds)
                ->orderByDesc('rs.id')
                ->get(['rs.customer_id', 'rt.id as route_id', 'rt.name as route_name'])
                ->unique('customer_id')
                ->keyBy('customer_id')
            : collect();

        $saleTripIds = $accountMeta->pluck('trip_id')->filter()->unique()->values()->all();
        $tripCollectorsByTrip = $saleTripIds !== []
            ? DB::table('trip_staff as ts')
                ->join('users as u', 'u.id', '=', 'ts.user_id')
                ->whereIn('ts.trip_id', $saleTripIds)
                ->orderByDesc('ts.user_id')
                ->pluck('u.name', 'ts.trip_id')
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

        $routesByBranch = $branchIds !== []
            ? DeliveryRoute::where('active', true)
                ->whereIn('branch_id', $branchIds)
                ->get()
                ->groupBy('branch_id')
            : collect();

        $routeIds = $routesByBranch->flatten()->pluck('id')
            ->merge($pinnedRoutesByCustomer->pluck('route_id'))
            ->merge($accountMeta->pluck('sale_route_id'))
            ->filter()
            ->unique()
            ->values()
            ->all();

        $activeTripCollectorsByRoute = $routeIds !== []
            ? DB::table('trips as tr')
                ->join('trip_staff as ts', 'ts.trip_id', '=', 'tr.id')
                ->join('users as u', 'u.id', '=', 'ts.user_id')
                ->whereIn('tr.route_id', $routeIds)
                ->whereIn('tr.status', ['in_progress', 'ready', 'loading', 'planned'])
                ->orderByDesc('tr.id')
                ->pluck('u.name', 'tr.route_id')
                ->all()
            : [];

        $routeStopsCache = [];
        foreach ($routesByBranch->flatten() as $rt) {
            $routeStopsCache[$rt->id] = RouteCityMatcher::extractRouteStops($rt);
        }

        foreach ($rows as $row) {
            $acc = $accountMeta->get($row->installment_account_id);
            $pinned = $pinnedRoutesByCustomer->get($row->customer_id);

            $routeId = $pinned?->route_id ?? $acc?->sale_route_id ?? null;
            $routeName = $pinned?->route_name ?? $acc?->sale_route_name ?? null;

            if (! $routeId && isset($row->branch_id)) {
                foreach ($routesByBranch->get($row->branch_id, collect()) as $rt) {
                    $stops = $routeStopsCache[$rt->id] ?? [];
                    if (RouteCityMatcher::matchCustomer($stops, $row->customer_address ?? null) !== null) {
                        $routeId = $rt->id;
                        $routeName = $rt->name;
                        break;
                    }
                }
            }

            $collectorName = ($routeId && isset($activeTripCollectorsByRoute[$routeId]))
                ? $activeTripCollectorsByRoute[$routeId]
                : (($acc?->trip_id && isset($tripCollectorsByTrip[$acc->trip_id]))
                    ? $tripCollectorsByTrip[$acc->trip_id]
                    : ($lastCollectorByAccount[$row->installment_account_id]
                        ?? $acc?->seller_name
                        ?? 'Unassigned'));

            $row->collector_name = $collectorName;
            $row->route_name = $routeName ?: 'Not assigned';
            $dueDate = substr((string) ($row->due_date ?? ''), 0, 10);
            if ($dueDate !== '') {
                $grace = SystemPolicy::effectiveGraceElapsed($dueDate);
                $row->grace_period_days = $grace['grace_days'];
                $row->grace_period_base = $grace['grace_base'];
                $row->effective_days_overdue = $grace['elapsed'];
                $row->estimated_penalty = SystemPolicy::computeLatePenalty((float) ($row->outstanding ?? 0), $dueDate);
            }
        }
    }

    public function csv(Request $r, string $type)
    {
        Gate::authorize('reports.export');
        $query = $this->query($r, $type);
        app(AuditService::class)->record($r->user()->id, $r->input('branch_id'), 'reports.export', 'report', $type);

        return response()->streamDownload(function () use ($query) {
            $stream = fopen('php://output', 'wb');
            $header = false;
            foreach ($query->limit(10000)->cursor() as $row) {
                $row = (array) $row;
                if (! $header) {
                    fputcsv($stream, array_keys($row), ',', '"', '');
                    $header = true;
                }
                $values = array_map(function ($value) {
                    $value = (string) ($value ?? '');

                    return preg_match('/^[\s]*[=+\-@]/', $value) ? "'".$value : $value;
                }, array_values($row));
                fputcsv($stream, $values, ',', '"', '');
            }
            fclose($stream);
        }, $type.'-'.now()->format('Ymd').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'no-store']);
    }
    public function posRegisterClose(Request $r)
    {
        $user = $r->user();
        abort_unless(
            $user && (
                $user->can('reports.view')
                || $user->can('finance.view')
                || $user->can('finance.manage')
                || $user->can('sales.create')
                || $user->can('sales.view')
            ),
            403,
            'This action is unauthorized.'
        );
        $data = $r->validate([
            'branch_id' => 'nullable|integer|exists:branches,id',
            'date' => 'nullable|date_format:Y-m-d',
        ]);
        if (! empty($data['branch_id'])) {
            BranchAccess::ensure($r->user(), (int) $data['branch_id']);
        }

        $branchIds = $this->branchScope($r, DB::table('branches'), 'id')
            ->when($data['branch_id'] ?? null, fn ($q, $id) => $q->where('id', $id))
            ->pluck('id');

        $targetDate = $data['date'] ?? now()->toDateString();

        $emptySummary = [
            'date' => $targetDate,
            'total_users' => 0,
            'total_shifts' => 0,
            'total_opening_float' => 0,
            'total_direct_sales' => 0,
            'total_direct_sales_cash' => 0,
            'total_direct_sales_card' => 0,
            'total_direct_sales_bank' => 0,
            'total_installment_payments' => 0,
            'total_installment_cash' => 0,
            'total_installment_card' => 0,
            'total_installment_bank' => 0,
            'total_expenses' => 0,
            'total_expenses_cash' => 0,
            'total_transfers_out' => 0,
            'total_expected_cash' => 0,
            'total_actual_cash' => 0,
            'total_variance' => 0,
        ];

        if ($branchIds->isEmpty()) {
            return response()->json([
                'data' => [],
                'summary' => $emptySummary,
            ]);
        }

        // 1. Get all shifts for the target date
        $shifts = DB::table('cash_shifts as cs')
            ->leftJoin('users as u_open', 'u_open.id', '=', 'cs.opened_by')
            ->leftJoin('users as u_close', 'u_close.id', '=', 'cs.closed_by')
            ->leftJoin('branches as b', 'b.id', '=', 'cs.branch_id')
            ->whereIn('cs.branch_id', $branchIds)
            ->whereDate('cs.opened_at', $targetDate)
            ->select(
                'cs.*',
                'b.name as branch_name',
                'u_open.name as opened_by_name',
                'u_open.email as opened_by_email',
                'u_close.name as closed_by_name'
            )
            ->orderBy('cs.opened_at')
            ->get();

        // 2. Fetch all sales on this date
        $salesOnDate = DB::table('sales as s')
            ->leftJoin('customers as c', 'c.id', '=', 's.customer_id')
            ->leftJoin('users as u', 'u.id', '=', 's.created_by')
            ->leftJoin('installment_accounts as ia', 'ia.sale_id', '=', 's.id')
            ->whereIn('s.branch_id', $branchIds)
            ->whereDate('s.created_at', $targetDate)
            ->where('s.status', 'posted')
            ->select(
                's.id as sale_id',
                's.reference',
                's.document_number',
                's.branch_id',
                's.created_by',
                'u.name as cashier_name',
                'c.name as customer_name',
                's.total',
                's.created_at',
                'ia.id as installment_account_id',
                DB::raw('COALESCE(ia.document_number, ia.reference) as account_number')
            )
            ->orderBy('s.created_at')
            ->get();

        $saleIds = $salesOnDate->pluck('sale_id')->all();

        // 2a. Fetch sale items
        $itemsBySale = [];
        if (!empty($saleIds)) {
            $items = DB::table('sale_items as si')
                ->join('products as p', 'p.id', '=', 'si.product_id')
                ->whereIn('si.sale_id', $saleIds)
                ->select(
                    'si.sale_id',
                    'p.name as product_name',
                    'p.sku',
                    'si.quantity',
                    'si.unit_price',
                    'si.line_total'
                )
                ->get();
            foreach ($items as $item) {
                $itemsBySale[$item->sale_id][] = [
                    'product_name' => $item->product_name,
                    'sku' => $item->sku,
                    'quantity' => (float) $item->quantity,
                    'unit_price' => (float) $item->unit_price,
                    'line_total' => (float) $item->line_total,
                ];
            }
        }

        // 2b. Fetch sale payments
        $paymentsBySale = [];
        if (!empty($saleIds)) {
            $payments = DB::table('sale_payments')
                ->whereIn('sale_id', $saleIds)
                ->get();
            foreach ($payments as $payment) {
                $paymentsBySale[$payment->sale_id][] = $payment;
            }
        }

        // 3. Fetch installment collections on this date
        $installmentPayments = DB::table('installment_payments as ip')
            ->join('installment_accounts as ia', 'ia.id', '=', 'ip.installment_account_id')
            ->leftJoin('customers as c', 'c.id', '=', 'ia.customer_id')
            ->leftJoin('users as u', 'u.id', '=', 'ip.actor_id')
            ->whereIn('ia.branch_id', $branchIds)
            ->whereDate('ip.created_at', $targetDate)
            ->select(
                'ip.id',
                'ip.receipt',
                'ip.installment_account_id',
                DB::raw('COALESCE(ia.document_number, ia.reference) as account_number'),
                'ia.branch_id',
                'ip.actor_id',
                'u.name as actor_name',
                'c.name as customer_name',
                'ip.amount',
                'ip.method',
                'ip.external_reference',
                'ip.created_at'
            )
            ->orderBy('ip.created_at')
            ->get();

        // 4. Fetch approved expenses only on this date
        $expensesOnDate = DB::table('expenses as e')
            ->leftJoin('expense_categories as ec', 'ec.id', '=', 'e.expense_category_id')
            ->leftJoin('users as u', 'u.id', '=', 'e.created_by')
            ->whereIn('e.branch_id', $branchIds)
            ->where('e.status', 'approved')
            ->whereDate('e.expense_date', $targetDate)
            ->select(
                'e.id',
                'e.reference',
                'e.branch_id',
                'e.created_by',
                'u.name as creator_name',
                'ec.name as category_name',
                'e.amount',
                'e.method',
                'e.expense_date',
                'e.description',
                'e.status',
                'e.created_at'
            )
            ->orderBy('e.created_at')
            ->get();

        // 5. Fetch cash transfers out on this date
        $transfersOnDate = DB::table('cash_transfers as ct')
            ->whereIn('ct.branch_id', $branchIds)
            ->whereDate('ct.created_at', $targetDate)
            ->whereIn('ct.type', ['cashier_banking', 'cashier_branch_transfer'])
            ->where('ct.status', 'approved')
            ->get();

        // Build report data grouped by shift / user session
        $reportData = [];

        foreach ($shifts as $shift) {
            $userId = (int) $shift->opened_by;
            $branchId = (int) $shift->branch_id;
            $shiftStart = $shift->opened_at;
            $shiftEnd = $shift->closed_at;

            // Direct sales for this user during shift
            $userSales = $salesOnDate->filter(function ($s) use ($userId, $branchId, $shiftStart, $shiftEnd) {
                if ((int) $s->created_by !== $userId || (int) $s->branch_id !== $branchId) {
                    return false;
                }
                if ($shiftEnd) {
                    return $s->created_at >= $shiftStart && $s->created_at <= $shiftEnd;
                }
                return $s->created_at >= $shiftStart;
            });

            $directSalesList = [];
            $directSalesCash = 0;
            $directSalesCard = 0;
            $directSalesBank = 0;
            $directSalesTotal = 0;

            foreach ($userSales as $sale) {
                $payments = $paymentsBySale[$sale->sale_id] ?? [];
                $primaryMethod = !empty($payments) ? $payments[0]->method : 'cash';

                $saleCash = 0;
                $saleCard = 0;
                $saleBank = 0;
                foreach ($payments as $p) {
                    $m = strtolower($p->method ?? 'cash');
                    $amt = (float) $p->amount;
                    if ($m === 'cash') $saleCash += $amt;
                    elseif ($m === 'card') $saleCard += $amt;
                    else $saleBank += $amt;
                }
                if (empty($payments)) {
                    $saleCash = (float) $sale->total;
                }

                $directSalesCash += $saleCash;
                $directSalesCard += $saleCard;
                $directSalesBank += $saleBank;
                $directSalesTotal += (float) $sale->total;

                $directSalesList[] = [
                    'sale_id' => $sale->sale_id,
                    'invoice_no' => $sale->document_number ?: $sale->reference,
                    'time' => substr($sale->created_at, 11, 5),
                    'customer_name' => $sale->customer_name ?: 'Walk-in Customer',
                    'payment_method' => $primaryMethod,
                    'cash_amount' => $saleCash,
                    'non_cash_amount' => $saleCard + $saleBank,
                    'total_amount' => (float) $sale->total,
                    'is_installment' => !empty($sale->installment_account_id),
                    'installment_account_no' => $sale->account_number,
                    'items' => $itemsBySale[$sale->sale_id] ?? [],
                ];
            }

            // Installment collections for this user strictly within shift window
            $userInstallments = $installmentPayments->filter(function ($ip) use ($userId, $branchId, $shiftStart, $shiftEnd) {
                if ((int) $ip->actor_id !== $userId || (int) $ip->branch_id !== $branchId) {
                    return false;
                }
                if ($shiftEnd) {
                    return $ip->created_at >= $shiftStart && $ip->created_at <= $shiftEnd;
                }
                return $ip->created_at >= $shiftStart;
            });

            $installmentList = [];
            $installmentCash = 0;
            $installmentCard = 0;
            $installmentBank = 0;
            $installmentTotal = 0;

            foreach ($userInstallments as $ip) {
                $amt = (float) $ip->amount;
                $m = strtolower($ip->method ?? 'cash');
                if ($m === 'cash') $installmentCash += $amt;
                elseif ($m === 'card') $installmentCard += $amt;
                else $installmentBank += $amt;
                $installmentTotal += $amt;

                $installmentList[] = [
                    'payment_id' => $ip->id,
                    'receipt_no' => $ip->receipt,
                    'account_number' => $ip->account_number,
                    'customer_name' => $ip->customer_name ?: 'Customer',
                    'time' => substr($ip->created_at, 11, 5),
                    'payment_method' => $m,
                    'amount' => $amt,
                    'reference' => $ip->external_reference,
                ];
            }

            // Approved expenses for this user & shift window
            $userExpenses = $expensesOnDate->filter(function ($e) use ($userId, $branchId, $shiftStart, $shiftEnd) {
                if ((int) $e->branch_id !== $branchId || (int) $e->created_by !== $userId) {
                    return false;
                }
                $ts = $e->created_at ?? ($e->expense_date . ' 00:00:00');
                return $shiftEnd ? ($ts >= $shiftStart && $ts <= $shiftEnd) : ($ts >= $shiftStart);
            });

            $expenseList = [];
            $expenseCash = 0;
            $expenseTotal = 0;

            foreach ($userExpenses as $e) {
                $amt = (float) $e->amount;
                $m = strtolower($e->method ?? 'cash');
                if ($m === 'cash') $expenseCash += $amt;
                $expenseTotal += $amt;

                $expenseList[] = [
                    'expense_id' => $e->id,
                    'reference' => $e->reference,
                    'category' => $e->category_name ?: 'Operating Expense',
                    'description' => $e->description,
                    'time' => substr($e->created_at, 11, 5),
                    'payment_method' => $m,
                    'amount' => $amt,
                    'status' => $e->status,
                ];
            }

            // Cash transfers out submitted by this user in shift window (cash_transfers uses submitted_by)
            $cashierName = (string) ($shift->opened_by_name ?? '');
            $transfersOut = (float) $transfersOnDate->filter(function ($t) use ($branchId, $userId, $cashierName, $shiftStart, $shiftEnd) {
                if ((int) $t->branch_id !== $branchId) {
                    return false;
                }
                if ($shiftEnd ? ($t->created_at < $shiftStart || $t->created_at > $shiftEnd) : ($t->created_at < $shiftStart)) {
                    return false;
                }
                $submitted = (string) ($t->submitted_by ?? '');
                return ($cashierName !== '' && strcasecmp($submitted, $cashierName) === 0) || $submitted === (string) $userId;
            })->sum('amount');

            // Drawer calculations
            $openingFloat = (float) $shift->opening_float;
            $totalCashIn = $directSalesCash + $installmentCash;
            $totalCashOut = $expenseCash + $transfersOut;
            $expectedCash = $openingFloat + $totalCashIn - $totalCashOut;
            $actualCash = $shift->status === 'closed' ? (float) $shift->actual_cash : null;
            $variance = $shift->status === 'closed' ? ((float) $shift->actual_cash - $expectedCash) : null;

            $reportData[] = [
                'user_id' => $userId,
                'user_name' => $shift->opened_by_name ?: 'Cashier',
                'user_email' => $shift->opened_by_email,
                'shift_id' => $shift->id,
                'shift_number' => $shift->shift_number,
                'terminal' => $shift->terminal,
                'branch_id' => $branchId,
                'branch_name' => $shift->branch_name,
                'status' => $shift->status,
                'opened_at' => $shift->opened_at,
                'closed_at' => $shift->closed_at,
                'closing_notes' => $shift->closing_notes,

                'opening_drawer_amount' => $openingFloat,

                'direct_sales_summary' => [
                    'total' => $directSalesTotal,
                    'cash' => $directSalesCash,
                    'card' => $directSalesCard,
                    'bank_online' => $directSalesBank,
                    'count' => count($directSalesList),
                ],
                'direct_sales_history' => $directSalesList,

                'installment_payments_summary' => [
                    'total' => $installmentTotal,
                    'cash' => $installmentCash,
                    'card' => $installmentCard,
                    'bank_online' => $installmentBank,
                    'count' => count($installmentList),
                ],
                'installment_payments_history' => $installmentList,

                'expenses_summary' => [
                    'total' => $expenseTotal,
                    'cash' => $expenseCash,
                    'count' => count($expenseList),
                ],
                'expenses_history' => $expenseList,

                'transfers_out_total' => $transfersOut,

                'drawer_reconciliation' => [
                    'opening_float' => $openingFloat,
                    'cash_direct_sales' => $directSalesCash,
                    'cash_installment_payments' => $installmentCash,
                    'total_cash_in' => $totalCashIn,
                    'cash_expenses' => $expenseCash,
                    'cash_transfers_out' => $transfersOut,
                    'total_cash_out' => $totalCashOut,
                    'expected_cash' => $expectedCash,
                    'actual_cash' => $actualCash,
                    'variance' => $variance,
                    'closing_notes' => $shift->closing_notes,
                ],
            ];
        }

        // Summary totals
        $summary = [
            'date' => $targetDate,
            'total_users' => count($reportData),
            'total_shifts' => $shifts->count(),
            'total_opening_float' => array_sum(array_column($reportData, 'opening_drawer_amount')),
            'total_direct_sales' => array_sum(array_map(fn ($r) => $r['direct_sales_summary']['total'], $reportData)),
            'total_direct_sales_cash' => array_sum(array_map(fn ($r) => $r['direct_sales_summary']['cash'], $reportData)),
            'total_direct_sales_card' => array_sum(array_map(fn ($r) => $r['direct_sales_summary']['card'], $reportData)),
            'total_direct_sales_bank' => array_sum(array_map(fn ($r) => $r['direct_sales_summary']['bank_online'], $reportData)),
            'total_installment_payments' => array_sum(array_map(fn ($r) => $r['installment_payments_summary']['total'], $reportData)),
            'total_installment_cash' => array_sum(array_map(fn ($r) => $r['installment_payments_summary']['cash'], $reportData)),
            'total_installment_card' => array_sum(array_map(fn ($r) => $r['installment_payments_summary']['card'], $reportData)),
            'total_installment_bank' => array_sum(array_map(fn ($r) => $r['installment_payments_summary']['bank_online'], $reportData)),
            'total_expenses' => array_sum(array_map(fn ($r) => $r['expenses_summary']['total'], $reportData)),
            'total_expenses_cash' => array_sum(array_map(fn ($r) => $r['expenses_summary']['cash'], $reportData)),
            'total_transfers_out' => array_sum(array_column($reportData, 'transfers_out_total')),
            'total_expected_cash' => array_sum(array_map(fn ($r) => $r['drawer_reconciliation']['expected_cash'], $reportData)),
            'total_actual_cash' => array_sum(array_filter(array_map(fn ($r) => $r['drawer_reconciliation']['actual_cash'], $reportData), fn ($v) => $v !== null)),
            'total_variance' => array_sum(array_filter(array_map(fn ($r) => $r['drawer_reconciliation']['variance'], $reportData), fn ($v) => $v !== null)),
        ];

        return response()->json([
            'data' => $reportData,
            'summary' => $summary,
        ]);
    }
}
