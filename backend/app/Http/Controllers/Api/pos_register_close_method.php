public function posRegisterClose(Request $r)
    {
        Gate::authorize('reports.view');
        $data = $r->validate([
            'branch_id' => 'nullable|integer|exists:branches,id',
            'date' => 'required|date_format:Y-m-d',
        ]);

        $branchIds = $this->branchScope($r, DB::table('branches'), 'id')
            ->when($data['branch_id'] ?? null, fn ($q, $id) => $q->where('id', $id))
            ->pluck('id');

        if ($branchIds->isEmpty()) {
            return response()->json([
                'data' => [],
                'summary' => [
                    'date' => $data['date'],
                    'total_shifts' => 0,
                    'total_opening_float' => 0,
                    'total_cash_sales' => 0,
                    'total_installment_deposits' => 0,
                    'total_rep_handovers' => 0,
                    'total_expenses' => 0,
                    'total_transfers_out' => 0,
                    'total_expected_cash' => 0,
                    'total_actual_cash' => 0,
                    'total_variance' => 0,
                ],
            ]);
        }

        $targetDate = $data['date'];

        // 1. Get all cash shifts for the date across authorized branches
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
                'u_close.name as closed_by_name'
            )
            ->orderBy('b.name')
            ->orderBy('cs.opened_at')
            ->get();

        if ($shifts->isEmpty()) {
            return response()->json([
                'data' => [],
                'summary' => [
                    'date' => $targetDate,
                    'total_shifts' => 0,
                    'total_opening_float' => 0,
                    'total_cash_sales' => 0,
                    'total_installment_deposits' => 0,
                    'total_rep_handovers' => 0,
                    'total_expenses' => 0,
                    'total_transfers_out' => 0,
                    'total_expected_cash' => 0,
                    'total_actual_cash' => 0,
                    'total_variance' => 0,
                ],
            ]);
        }

        // 2. Calculate sales per user per shift
        $shiftIds = $shifts->pluck('id')->all();
        $userIds = $shifts->pluck('opened_by')->unique()->filter()->all();

        // 2a. Cash sales per shift (POS cash sales)
        $cashSalesPerShift = DB::table('sale_payments as p')
            ->join('sales as s', 's.id', '=', 'p.sale_id')
            ->join('cash_shifts as cs', function ($join) {
                $join->on('cs.branch_id', '=', 's.branch_id')
                    ->whereDate('p.created_at', '>=', DB::raw('DATE(cs.opened_at)'))
                    ->whereDate('p.created_at', '<=', DB::raw('IFNULL(DATE(cs.closed_at), CURDATE())'));
            })
            ->whereIn('cs.id', $shiftIds)
            ->where('p.method', 'cash')
            ->where('s.status', 'posted')
            ->select('cs.id as shift_id', DB::raw('COALESCE(SUM(p.amount), 0) as total'))
            ->groupBy('cs.id')
            ->get()
            ->keyBy('shift_id');

        // 2b. Installment deposits per shift
        $installmentPerShift = DB::table('installment_payments as p')
            ->join('installment_accounts as a', 'a.id', '=', 'p.installment_account_id')
            ->join('cash_shifts as cs', function ($join) {
                $join->on('cs.branch_id', '=', 'a.branch_id')
                    ->whereDate('p.created_at', '>=', DB::raw('DATE(cs.opened_at)'))
                    ->whereDate('p.created_at', '<=', DB::raw('IFNULL(DATE(cs.closed_at), CURDATE())'));
            })
            ->whereIn('cs.id', $shiftIds)
            ->where('p.method', 'cash')
            ->select('cs.id as shift_id', DB::raw('COALESCE(SUM(p.amount), 0) as total'))
            ->groupBy('cs.id')
            ->get()
            ->keyBy('shift_id');

        // 2c. Expenses paid from cash during shift
        $expensesPerShift = DB::table('expenses as e')
            ->join('cash_shifts as cs', function ($join) {
                $join->on('cs.branch_id', '=', 'e.branch_id')
                    ->whereDate('e.expense_date', '>=', DB::raw('DATE(cs.opened_at)'))
                    ->whereDate('e.expense_date', '<=', DB::raw('IFNULL(DATE(cs.closed_at), CURDATE())'));
            })
            ->whereIn('cs.id', $shiftIds)
            ->where('e.method', 'cash')
            ->where('e.status', 'approved')
            ->select('cs.id as shift_id', DB::raw('COALESCE(SUM(e.amount), 0) as total'))
            ->groupBy('cs.id')
            ->get()
            ->keyBy('shift_id');

        // 2d. Cash transfers out (banking, branch transfers) during shift
        $transfersOutPerShift = DB::table('cash_transfers as ct')
            ->join('cash_shifts as cs', function ($join) {
                $join->on('cs.branch_id', '=', 'ct.branch_id')
                    ->whereDate('ct.created_at', '>=', DB::raw('DATE(cs.opened_at)'))
                    ->whereDate('ct.created_at', '<=', DB::raw('IFNULL(DATE(cs.closed_at), CURDATE())'));
            })
            ->whereIn('cs.id', $shiftIds)
            ->whereIn('ct.type', ['cashier_banking', 'cashier_branch_transfer'])
            ->where('ct.status', 'approved')
            ->select('cs.id as shift_id', DB::raw('COALESCE(SUM(ct.amount), 0) as total'))
            ->groupBy('cs.id')
            ->get()
            ->keyBy('shift_id');

        // 2e. Installment deposits collected (rep handover to cashier)
        $repHandoverPerShift = DB::table('cash_transfers as ct')
            ->join('cash_shifts as cs', function ($join) {
                $join->on('cs.branch_id', '=', 'ct.branch_id')
                    ->whereDate('ct.created_at', '>=', DB::raw('DATE(cs.opened_at)'))
                    ->whereDate('ct.created_at', '<=', DB::raw('IFNULL(DATE(cs.closed_at), CURDATE())'));
            })
            ->whereIn('cs.id', $shiftIds)
            ->where('ct.type', 'rep_trip_cashier_handover')
            ->where('ct.status', 'approved')
            ->select('cs.id as shift_id', DB::raw('COALESCE(SUM(ct.amount), 0) as total'))
            ->groupBy('cs.id')
            ->get()
            ->keyBy('shift_id');

        // 2f. Sales details per user per shift
        $salesDetailsPerShift = DB::table('sales as s')
            ->leftJoin('sale_items as si', 'si.sale_id', '=', 's.id')
            ->leftJoin('products as p', 'p.id', '=', 'si.product_id')
            ->leftJoin('categories as cat', 'cat.id', '=', 'si.category_id')
            ->leftJoin('customers as c', 'c.id', '=', 's.customer_id')
            ->leftJoin('cash_shifts as cs', function ($join) {
                $join->on('cs.branch_id', '=', 's.branch_id')
                    ->whereDate('s.created_at', '>=', DB::raw('DATE(cs.opened_at)'))
                    ->whereDate('s.created_at', '<=', DB::raw('IFNULL(DATE(cs.closed_at), CURDATE())'));
            })
            ->leftJoin('users as u', 'u.id', '=', 's.created_by')
            ->whereIn('cs.id', $shiftIds)
            ->where('s.status', 'posted')
            ->select(
                'cs.id as shift_id',
                's.id as sale_id',
                's.document_number',
                's.created_at',
                's.total',
                's.trip_id',
                'u.id as user_id',
                'u.name as user_name',
                'si.product_id',
                'si.quantity',
                'si.unit_price',
                'si.line_total',
                'p.name as product_name',
                'p.sku',
                'cat.name as category',
                's.trip_id'
            )
            ->orderBy('cs.id')
            ->orderBy('s.created_at')
            ->get()
            ->groupBy('shift_id');

        // Build response
        $reportData = [];
        $totals = [
            'total_opening_float' => 0,
            'total_cash_sales' => 0,
            'total_installment_deposits' => 0,
            'total_rep_handovers' => 0,
            'total_expenses' => 0,
            'total_transfers_out' => 0,
            'total_expected_cash' => 0,
            'total_actual_cash' => 0,
            'total_variance' => 0,
        ];

        foreach ($shifts as $shift) {
            $shiftId = $shift->id;
            $openedBy = $shift->opened_by_name ?? 'Unknown';
            $closedBy = $shift->closed_by_name ?? 'N/A';
            $status = $shift->status;

            $cashSales = (float) ($cashSalesPerShift->get($shift->id)->total ?? 0);
            $installmentDeposits = (float) ($installmentPerShift->get($shiftId)->total ?? 0);
            $repHandovers = (float) ($repHandoverPerShift->get($shiftId)->total ?? 0);
            $expenses = (float) ($expensesPerShift->get($shiftId)->total ?? 0);
            $transfersOut = (float) ($transfersOutPerShift->get($shiftId)->total ?? 0);

            $openingFloat = (float) $shift->opening_float;
            $installmentDepositsCollected = (float) $shift->installment_deposits;
            $repHandover = $repHandoverPerShift->get($shift->id)?->total ?? 0;
            $expenses = $expensesPerShift->get($shift->id)->total ?? 0;
            $transfersOut = $transfersOutPerShift->get($shift->id)->total ?? 0;

            $expectedCash = $openingFloat + $cashSales + $installmentDepositsCollected + $repHandover - $expenses - $transfersOut;
            $actualCash = $status === 'closed' ? (float) $shift->actual_cash : $expectedCash;
            $variance = $status === 'closed' ? $actualCash - $expectedCash : 0;

            // Sales details
            $sales = $salesDetailsPerShift->get($shift->id, collect());
            $directSales = $sales->where('trip_id', null)->whereDoesntHave('installmentAccount');
            $installmentSales = $sales->where(function ($q) {
                $q->whereNotNull('trip_id')->orWhereHas('installmentAccount');
            });

            $directSalesTotal = $directSales->sum('line_total');
            $installmentSalesTotal = $installmentSales->sum('line_total');

            $salesBreakdown = $sales->groupBy('user_id')->map(function ($sales) {
                $user = $sales->first();
                return [
                    'user_id' => $user->user_id,
                    'user_name' => $user->user_name,
                    'total_sales' => $sales->sum('line_total'),
                    'cash_sales' => $sales->where('payment_method', 'cash')->sum('line_total'),
                    'installment_sales' => $sales->whereHas('installmentAccount')->sum('line_total'),
                    'items' => $sales->map(function ($s) {
                        return [
                            'invoice_no' => $s->document_number,
                            'date' => substr($s->created_at, 0, 10),
                            'time' => substr($s->created_at, 11, 5),
                            'customer_name' => 'Walk-in Customer',
                            'product' => $s->product_name,
                            'sku' => $s->sku,
                            'category' => $s->category,
                            'qty' => $s->quantity,
                            'unit_price' => $s->unit_price,
                            'line_total' => $s->line_total,
                            'trip_id' => $s->trip_id,
                        ];
                    })->values(),
                ];
            });

            $totalExpectedCash = (float) $shift->expected_cash;
            $totalActualCash = (float) $shift->actual_cash;
            $variance = (float) $shift->variance;

            $reportData[] = [
                'shift' => [
                    'id' => $shift->id,
                    'shift_number' => $shift->shift_number,
                    'branch_name' => $shift->branch_name,
                    'terminal' => $shift->terminal,
                    'opened_at' => $shift->opened_at,
                    'closed_at' => $shift->closed_at,
                    'status' => $shift->status,
                    'opened_by' => $shift->opened_by_name ?? 'Unknown',
                    'closed_by' => $shift->closed_by_name ?? 'N/A',
                ],
                'drawer' => [
                    'opening_float' => $openingFloat,
                    'cash_sales' => $cashSales,
                    'installment_deposits' => $installmentDepositsCollected,
                    'rep_handovers' => $repHandoverPerShift->get($shift->id)?->total ?? 0,
                    'expenses' => $expenses,
                    'transfers_out' => $transfersOut,
                    'expected_cash' => $expectedCash,
                    'actual_cash' => $actualCash,
                    'variance' => $variance,
                ],
                'sales' => [
                    'direct_sales_total' => $directSalesTotal,
                    'installment_sales_total' => $installmentSalesTotal,
                    'total_sales' => $directSalesTotal + $installmentSalesTotal,
                    'by_user' => $salesBreakdown->values(),
                    'details' => $sales->map(function ($s) {
                        return [
                            'invoice_no' => $s->document_number,
                            'date' => substr($s->created_at, 0, 10),
                            'time' => substr($s->created_at, 11, 5),
                            'product' => $s->product_name,
                            'sku' => $s->sku,
                            'category' => $s->category,
                            'qty' => $s->quantity,
                            'unit_price' => $s->unit_price,
                            'line_total' => $s->line_total,
                            'trip_id' => $s->trip_id,
                        ];
                    })->values(),
                ],
            ];

            // Accumulate totals
            $totals['total_opening_float'] += $openingFloat;
            $totals['total_cash_sales'] += $cashSales;
            $totals['total_installment_deposits'] += $installmentDepositsCollected;
            $totals['total_rep_handovers'] += $repHandoverPerShift->get($shift->id)?->total ?? 0;
            $totals['total_expenses'] += $expenses;
            $totals['total_transfers_out'] += $transfersOut;
            $totals['total_expected_cash'] += $expectedCash;
            $totals['total_actual_cash'] += $totalActualCash;
            $totals['total_variance'] += $variance;
        }

        return response()->json([
            'data' => $reportData,
            'summary' => [
                'date' => $targetDate,
                'total_shifts' => $shifts->count(),
                ...$totals,
            ],
        ]);
    }