<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Gate;
use App\Support\BranchAccess;

class CashTransferController extends Controller
{
    public function shifts(Request $request)
    {
        abort_unless(
            $request->user()->can('finance.view') ||
            $request->user()->can('sales.view') ||
            $request->user()->can('sales.create'),
            403,
            'This action is unauthorized.'
        );
        $query = $this->shiftQuery($request)
            ->leftJoin('branches as b', 'b.id', '=', 'cash_shifts.branch_id')
            ->leftJoin('users as u_open', 'u_open.id', '=', 'cash_shifts.opened_by')
            ->leftJoin('users as u_close', 'u_close.id', '=', 'cash_shifts.closed_by')
            ->select(
                'cash_shifts.*',
                'b.name as branch_name',
                'u_open.name as opened_by_name',
                'u_close.name as closed_by_name'
            )
            ->latest('cash_shifts.opened_at');
        $data = $request->validate([
            'branch_id' => 'nullable|integer|exists:branches,id',
            'terminal' => 'nullable|string',
            'user_id' => 'nullable|integer|exists:users,id',
            'opened_by' => 'nullable|integer|exists:users,id',
            'status' => 'nullable|in:open,closed',
            'from' => 'nullable|date_format:Y-m-d',
            'to' => 'nullable|date_format:Y-m-d|after_or_equal:from',
            'per_page' => 'sometimes|integer|min:1|max:100',
        ]);
        if (!empty($data['branch_id'])) {
            BranchAccess::ensure($request->user(), $data['branch_id']);
            $query->where('cash_shifts.branch_id', $data['branch_id']);
        }
        if (!empty($data['user_id'])) {
            $query->where('cash_shifts.opened_by', $data['user_id']);
        }
        if (!empty($data['opened_by'])) {
            $query->where('cash_shifts.opened_by', $data['opened_by']);
        }
        if (!empty($data['terminal'])) {
            $query->where('cash_shifts.terminal', $data['terminal']);
        }
        if (!empty($data['status'])) {
            $query->where('cash_shifts.status', $data['status']);
        }
        return $query->when($data['from'] ?? null, fn ($q, $date) => $q->whereDate('cash_shifts.opened_at', '>=', $date))
            ->when($data['to'] ?? null, fn ($q, $date) => $q->whereDate('cash_shifts.opened_at', '<=', $date))
            ->paginate($request->integer('per_page', 50));
    }

    public function openShift(Request $request)
    {
        abort_unless(
            $request->user()->can('finance.manage') ||
            $request->user()->can('sales.create'),
            403,
            'This action is unauthorized.'
        );
        $data = $request->validate([
            'branch_id' => 'required|integer|exists:branches,id',
            'terminal' => 'required|string|max:100',
            'opening_float' => 'required|numeric|min:0|max:999999999.99',
        ]);
        BranchAccess::ensure($request->user(), $data['branch_id']);
        $exists = $this->shiftQuery($request)
            ->where('branch_id', $data['branch_id'])
            ->where('opened_by', $request->user()->id)
            ->where('status', 'open')
            ->exists();
        abort_if($exists, 409, 'You already have an active open cash shift at this branch.');
        $id = DB::table('cash_shifts')->insertGetId([
            'shift_number' => 'SFT-'.now()->format('YmdHis').'-'.Str::upper(Str::random(4)),
            'branch_id' => $data['branch_id'],
            'terminal' => $data['terminal'],
            'opened_by' => $request->user()->id,
            'opening_float' => $data['opening_float'],
            'expected_cash' => $data['opening_float'],
            'opened_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        return response()->json(DB::table('cash_shifts')->find($id), 201);
    }

    public function closeShift(Request $request, int $id)
    {
        abort_unless(
            $request->user()->can('finance.manage') ||
            $request->user()->can('sales.create'),
            403,
            'This action is unauthorized.'
        );
        $data = $request->validate([
            'actual_cash' => 'required|numeric|min:0|max:999999999.99',
            'closing_notes' => 'nullable|string|max:2000',
        ]);

        return DB::transaction(function () use ($request, $id, $data) {
            $shift = $this->shiftQuery($request)->where('id', $id)->lockForUpdate()->first();
            abort_unless($shift, 404, 'Cash shift not found.');
            abort_unless($shift->status === 'open', 409, 'Cash shift is already closed.');
            $closedAt = now();
            $multiCashier = DB::table('cash_shifts')
                ->where('branch_id', $shift->branch_id)
                ->where(function ($q) use ($shift) {
                    $q->where('status', 'open')
                        ->orWhereDate('opened_at', substr((string) $shift->opened_at, 0, 10));
                })
                ->distinct('opened_by')
                ->count('opened_by') > 1;

            $cashSales = DB::table('sale_payments as p')->join('sales as s', 's.id', '=', 'p.sale_id')
                ->where('s.branch_id', $shift->branch_id)->where('s.status', 'posted')->where('p.method', 'cash')
                ->when($multiCashier, fn ($q) => $q->where('s.created_by', $shift->opened_by))
                ->whereBetween('p.created_at', [$shift->opened_at, $closedAt])->sum('p.amount');

            $installmentDeposits = DB::table('installment_payments as p')
                ->join('installment_accounts as a', 'a.id', '=', 'p.installment_account_id')
                ->where('a.branch_id', $shift->branch_id)->where('p.method', 'cash')
                ->when($multiCashier, fn ($q) => $q->where('p.actor_id', $shift->opened_by))
                ->whereBetween('p.created_at', [$shift->opened_at, $closedAt])->sum('p.amount');

            $repHandoversIn = DB::table('cash_transfers')
                ->where('branch_id', $shift->branch_id)
                ->where('type', 'rep_trip_cashier_handover')
                ->where('status', 'approved')
                ->whereBetween('approved_at', [$shift->opened_at, $closedAt])->sum('amount');

            $cashTransfersOut = DB::table('cash_transfers')
                ->where('branch_id', $shift->branch_id)
                ->where('source_type', 'showroom_till')
                ->where('status', 'approved')
                ->whereBetween('created_at', [$shift->opened_at, $closedAt])->sum('amount');

            $cashRefundsOut = DB::table('refunds as r')
                ->join('sale_returns as sr', 'sr.id', '=', 'r.sale_return_id')
                ->where('sr.branch_id', $shift->branch_id)
                ->where('r.method', 'cash')
                ->when($multiCashier, fn ($q) => $q->where('r.actor_id', $shift->opened_by))
                ->whereBetween('r.created_at', [$shift->opened_at, $closedAt])->sum('r.amount');

            $expensesPaid = DB::table('expenses')
                ->where('branch_id', $shift->branch_id)
                ->where('method', 'cash')
                ->where('status', 'approved')
                ->when($multiCashier, fn ($q) => $q->where('created_by', $shift->opened_by))
                ->whereBetween('created_at', [$shift->opened_at, $closedAt])->sum('amount');

            $expected = (float) $shift->opening_float + (float) $cashSales + (float) $installmentDeposits + (float) $repHandoversIn - (float) $cashTransfersOut - (float) $cashRefundsOut - (float) $expensesPaid;

            DB::table('cash_shifts')->where('id', $id)->update([
                'cash_sales' => $cashSales,
                'installment_deposits' => $installmentDeposits,
                'expected_cash' => $expected,
                'actual_cash' => $data['actual_cash'],
                'variance' => (float) $data['actual_cash'] - $expected,
                'status' => 'closed',
                'closed_by' => $request->user()->id,
                'closed_at' => $closedAt,
                'closing_notes' => $data['closing_notes'] ?? null,
                'updated_at' => $closedAt,
            ]);
            return response()->json(DB::table('cash_shifts')->find($id));
        });
    }

    private function shiftQuery(Request $request)
    {
        $query = DB::table('cash_shifts');
        if (! $request->user()->hasRole('Super Administrator')) {
            $query->whereIn('branch_id', $request->user()->branches()->select('branches.id'));
        }
        return $query;
    }
    public function index(Request $request)
    {
        Gate::authorize('finance.view');
        $query = $this->scopedQuery($request)->orderBy('id', 'desc');

        if ($request->filled('branch_id')) {
            $bId = $request->integer('branch_id');
            BranchAccess::ensure($request->user(), $bId);
            $query->where('branch_id', $bId);
        }
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }
        if ($request->filled('type')) {
            $query->where('type', $request->type);
        }
        if ($request->filled('trip_id')) {
            $query->where('trip_id', $request->trip_id);
        }

        $transfers = $query->get();

        return response()->json($transfers);
    }

    public function show(Request $request, int $id)
    {
        Gate::authorize('finance.view');
        $transfer = $this->scopedQuery($request)->where('id', $id)->first();
        abort_unless($transfer, 404, 'Cash transfer not found');
        return response()->json($transfer);
    }

    public function store(Request $request)
    {
        Gate::authorize('finance.manage');
        $data = $request->validate([
            'type' => 'required|in:cashier_banking,cashier_branch_transfer,rep_trip_cashier_handover,rep_trip_bank_deposit',
            'source_type' => 'required|in:showroom_till,sales_rep_trip',
            'source_name' => 'required|string|max:255',
            'trip_id' => 'nullable|integer|exists:trips,id',
            'trip_number' => 'nullable|string|max:50',
            'destination_type' => 'required|in:bank_account,branch_vault,showroom_cashier',
            'destination_bank_id' => 'nullable|integer|exists:bank_accounts,id',
            'destination_name' => 'required|string|max:255',
            'amount' => 'required|numeric|gt:0',
            'reference_number' => 'required|string|max:100',
            'slip_url' => [
                'nullable',
                'string',
                'max:2000000',
                function (string $attribute, mixed $value, \Closure $fail) {
                    if ($value === null || $value === '') {
                        return;
                    }
                    $str = (string) $value;
                    $isHttp = filter_var($str, FILTER_VALIDATE_URL) !== false && preg_match('#^https?://#i', $str) === 1;
                    $isSafeDataUri = preg_match('#^data:(image/(png|jpe?g|webp|gif)|application/pdf);base64,[A-Za-z0-9+/=]+$#i', $str) === 1;
                    if (! $isHttp && ! $isSafeDataUri) {
                        $fail('The slip attachment must be a valid HTTP/HTTPS URL or an uploaded PNG/JPEG/WEBP/PDF data URI.');
                    }
                },
            ],
            'slip_name' => 'nullable|string|max:255',
            'slip_size' => 'nullable|string|max:50',
            'denominations' => 'nullable|array',
            'notes' => 'nullable|string|max:2000',
            'branch_id' => 'nullable|integer|exists:branches,id',
            'idempotency_key' => 'nullable|uuid',
        ]);
        if (! empty($data['idempotency_key'])) {
            $existing = $this->scopedQuery($request)->where('idempotency_key', $data['idempotency_key'])->first();
            if ($existing) {
                return response()->json($existing, 200);
            }
        }
        $branchId = $data['branch_id'] ?? $request->user()->branches()->value('branches.id');
        abort_unless($branchId, 422, 'A branch is required for a cash transfer.');
        BranchAccess::ensure($request->user(), (int) $branchId);
        if (! empty($data['trip_id'])) {
            $tripBranchId = (int) DB::table('trips')->where('id', (int) $data['trip_id'])->value('branch_id');
            abort_unless($tripBranchId === (int) $branchId, 422, 'Trip belongs to another branch.');
        }
        if (! empty($data['destination_bank_id'])) {
            $this->scopedBankAccount($request, (int) $data['destination_bank_id']);
        }

        $prefix = match ($data['type']) {
            'cashier_banking' => 'DEP',
            'cashier_branch_transfer' => 'TRF',
            'rep_trip_cashier_handover' => 'HND',
            'rep_trip_bank_deposit' => 'REP-DEP',
            default => 'TRF',
        };

        $year = date('Y');
        $random = rand(1000, 9999);
        $transferNumber = "{$prefix}-{$year}-{$random}";

        $id = DB::table('cash_transfers')->insertGetId([
            'transfer_number' => $transferNumber,
            'type' => $data['type'],
            'branch_id' => $branchId,
            'source_type' => $data['source_type'],
            'source_name' => $data['source_name'],
            'trip_id' => $data['trip_id'] ?? null,
            'trip_number' => $data['trip_number'] ?? null,
            'destination_type' => $data['destination_type'],
            'destination_bank_id' => $data['destination_bank_id'] ?? null,
            'destination_name' => $data['destination_name'],
            'amount' => $data['amount'],
            'reference_number' => $data['reference_number'],
            'idempotency_key' => $data['idempotency_key'] ?? null,
            'slip_url' => $data['slip_url'] ?? null,
            'slip_name' => $data['slip_name'] ?? null,
            'slip_size' => $data['slip_size'] ?? null,
            'denominations' => isset($data['denominations']) ? json_encode($data['denominations']) : null,
            'notes' => $data['notes'] ?? null,
            'status' => 'pending_approval',
            'submitted_by' => $request->user()?->name ?? 'Authenticated User',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $record = $this->scopedQuery($request)->where('id', $id)->first();
        return response()->json($record, 201);
    }

    public function approve(Request $request, int $id)
    {
        Gate::authorize('finance.approve');
        $transfer = $this->scopedQuery($request)->where('id', $id)->first();
        abort_unless($transfer, 404, 'Transfer record not found');
        abort_unless($transfer->status === 'pending_approval', 422, 'Only pending transfers can be approved.');

        $approver = $request->user()?->name ?? 'Authenticated User';
        abort_if(
            ! $request->user()->hasAnyRole(['Super Administrator', 'Company Administrator']) &&
            $transfer->submitted_by &&
            strcasecmp(trim((string) $transfer->submitted_by), trim($approver)) === 0,
            403,
            'Maker-checker policy requires a different officer to approve this cash transfer.'
        );

        DB::transaction(function () use ($request, $transfer, $approver) {
            // If it deposits to bank account, credit the bank account balance and record bank transaction
            if (in_array($transfer->type, ['cashier_banking', 'rep_trip_bank_deposit']) && $transfer->destination_bank_id) {
                $bankAccount = $this->scopedBankAccount($request, (int) $transfer->destination_bank_id);
                if ($bankAccount) {
                    DB::table('bank_accounts')
                        ->where('id', $bankAccount->id)
                        ->increment('current_balance', $transfer->amount);

                    DB::table('bank_transactions')->insert([
                        'bank_account_id' => $bankAccount->id,
                        'type' => 'deposit',
                        'amount' => $transfer->amount,
                        'reference' => $transfer->reference_number ?: $transfer->transfer_number,
                        'description' => "Approved cash deposit from {$transfer->source_name} ({$transfer->transfer_number})",
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }

            DB::table('cash_transfers')->where('id', $transfer->id)->update([
                'status' => 'approved',
                'approved_by' => $approver,
                'approved_at' => now(),
                'updated_at' => now(),
            ]);
        });

        $updated = $this->scopedQuery($request)->where('id', $id)->first();
        $vaultBalance = (float) $this->scopedQuery($request)
            ->where('branch_id', $transfer->branch_id)
            ->where('type', 'cashier_branch_transfer')
            ->where('status', 'approved')
            ->sum('amount');

        return response()->json([
            'message' => 'Transfer successfully approved and ledger updated.',
            'transfer' => $updated,
            'branch_vault_balance' => $vaultBalance,
        ]);
    }

    public function reject(Request $request, int $id)
    {
        Gate::authorize('finance.approve');
        $transfer = $this->scopedQuery($request)->where('id', $id)->first();
        abort_unless($transfer, 404, 'Transfer record not found');
        abort_unless($transfer->status === 'pending_approval', 422, 'Only pending transfers can be rejected.');

        $reason = $request->input('reason', 'Verification discrepancy with physical slip.');
        $approver = $request->user()?->name ?? 'Authenticated User';

        DB::table('cash_transfers')->where('id', $id)->update([
            'status' => 'rejected',
            'rejection_reason' => $reason,
            'approved_by' => $approver,
            'approved_at' => now(),
            'updated_at' => now(),
        ]);

        $updated = $this->scopedQuery($request)->where('id', $id)->first();
        return response()->json([
            'message' => 'Transfer rejected. Funds remain in source cash till.',
            'transfer' => $updated,
        ]);
    }

    public function tillLedger(Request $request)
    {
        Gate::authorize('finance.view');
        $branchIds = $request->user()->hasRole('Super Administrator')
            ? null
            : $request->user()->branches()->select('branches.id');
        if ($request->filled('branch_id')) {
            $bId = $request->integer('branch_id');
            BranchAccess::ensure($request->user(), $bId);
            $branchIds = [$bId];
        }
        $scope = static function ($query, $branchIds, string $col = 'branch_id') {
            return $branchIds ? $query->whereIn($col, $branchIds) : $query;
        };

        // Real opening float & period baseline (active open shifts if open, else today)
        $openShiftsQuery = $scope(DB::table('cash_shifts')->where('status', 'open'), $branchIds);
        $openingFloat = (float) $openShiftsQuery->sum('opening_float');
        $hasOpenShifts = $openingFloat > 0 || $scope(DB::table('cash_shifts')->where('status', 'open'), $branchIds)->exists();
        $periodStart = null;
        if ($hasOpenShifts) {
            $periodStart = $scope(DB::table('cash_shifts')->where('status', 'open'), $branchIds)->min('opened_at');
        } else {
            $todayShifts = $scope(
                DB::table('cash_shifts')->whereDate('opened_at', now()->toDateString()),
                $branchIds
            );
            $openingFloat = (float) $todayShifts->sum('opening_float');
            $periodStart = now()->startOfDay()->toDateTimeString();
        }

        // Cash sales in POS (posted sales only, scoped to current till period)
        $cashSales = (float) DB::table('sale_payments as p')
            ->join('sales as s', 's.id', '=', 'p.sale_id')
            ->where('s.status', 'posted')
            ->where('p.method', 'cash')
            ->when($periodStart, fn ($q) => $q->where('p.created_at', '>=', $periodStart))
            ->when($branchIds, fn ($q) => $q->whereIn('s.branch_id', $branchIds))
            ->sum('p.amount');

        // Cash installment payments (scoped to current till period)
        $installmentCash = (float) DB::table('installment_payments as p')
            ->join('installment_accounts as a', 'a.id', '=', 'p.installment_account_id')
            ->where('p.method', 'cash')
            ->when($periodStart, fn ($q) => $q->where('p.created_at', '>=', $periodStart))
            ->when($branchIds, fn ($q) => $q->whereIn('a.branch_id', $branchIds))
            ->sum('p.amount');

        // Rep collections handed over to cashier and approved (scoped to current till period)
        $repHandoverCash = (float) $scope(DB::table('cash_transfers')
            ->where('type', 'rep_trip_cashier_handover')
            ->where('status', 'approved')
            ->when($periodStart, fn ($q) => $q->where('created_at', '>=', $periodStart)), $branchIds)->sum('amount');

        // Outbound bank deposits approved (scoped to current till period)
        $bankDepositsOut = (float) $scope(DB::table('cash_transfers')
            ->where('type', 'cashier_banking')
            ->where('status', 'approved')
            ->when($periodStart, fn ($q) => $q->where('created_at', '>=', $periodStart)), $branchIds)->sum('amount');

        // Outbound branch vault transfers approved (scoped to current till period)
        $branchTransfersOut = (float) $scope(DB::table('cash_transfers')
            ->where('type', 'cashier_branch_transfer')
            ->where('status', 'approved')
            ->when($periodStart, fn ($q) => $q->where('created_at', '>=', $periodStart)), $branchIds)->sum('amount');

        $branchVaultBalance = (float) $scope(DB::table('cash_transfers')
            ->where('type', 'cashier_branch_transfer')
            ->where('status', 'approved'), $branchIds)->sum('amount');

        $pendingApprovalCount = $scope(DB::table('cash_transfers')->where('status', 'pending_approval'), $branchIds)->count();
        $pendingApprovalAmount = (float) $scope(DB::table('cash_transfers')->where('status', 'pending_approval'), $branchIds)->sum('amount');

        // Real in-transit field cash across staff wallets & active trips
        $inTransitCash = (float) $scope(DB::table('v_staff_wallet_balances'), $branchIds)->sum('balance');
        $activeTripsCount = $scope(
            DB::table('trips')->whereIn('status', ['loaded', 'submitted', 'approved', 'in_progress']),
            $branchIds
        )->count();

        // Approved cash expenses & cash refunds paid out from till in current period
        $cashExpensesOut = (float) $scope(
            DB::table('expenses')->where('method', 'cash')->where('status', 'approved')
                ->when($periodStart, fn ($q) => $q->where('created_at', '>=', $periodStart)),
            $branchIds
        )->sum('amount');

        $cashRefundsOut = (float) DB::table('refunds as r')
            ->join('sale_returns as sr', 'sr.id', '=', 'r.sale_return_id')
            ->where('r.method', 'cash')
            ->when($periodStart, fn ($q) => $q->where('r.created_at', '>=', $periodStart))
            ->when($branchIds, fn ($q) => $q->whereIn('sr.branch_id', $branchIds))
            ->sum('r.amount');

        // Total cash currently in showroom cashier hand
        $currentCashInHand = $openingFloat + $cashSales + $installmentCash + $repHandoverCash - $bankDepositsOut - $branchTransfersOut - $cashExpensesOut - $cashRefundsOut;

        // Build chronological showroom drawer ledger entries from real DB records
        $rawEntries = collect();

        $shiftRows = $scope(
            DB::table('cash_shifts as cs')
                ->leftJoin('users as u', 'u.id', '=', 'cs.opened_by')
                ->select('cs.id', 'cs.shift_number', 'cs.terminal', 'cs.opening_float', 'cs.status', 'cs.opened_at', 'u.name as opener_name')
                ->orderByDesc('cs.opened_at')
                ->limit(30),
            $branchIds,
            'cs.branch_id'
        )->get();

        foreach ($shiftRows as $sh) {
            if ((float) $sh->opening_float > 0) {
                $affectsBalance = $hasOpenShifts ? $sh->status === 'open' : substr((string) $sh->opened_at, 0, 10) === now()->toDateString();
                $rawEntries->push([
                    'id' => 'shift-' . $sh->id,
                    'occurred_at' => (string) $sh->opened_at,
                    'reference' => (string) $sh->shift_number,
                    'title' => 'Opening Cash Float Allocation',
                    'subtitle' => ($sh->terminal ?: 'POS Till') . ' • Drawer baseline verification',
                    'inflow' => (float) $sh->opening_float,
                    'outflow' => 0.0,
                    'affects_balance' => $affectsBalance,
                    'actor' => $sh->opener_name ?: 'Cashier',
                    'status_label' => $sh->status === 'open' ? 'Shift Opened' : 'Shift Closed',
                    'status_tone' => 'neutral',
                ]);
            }
        }

        $cashSaleRows = DB::table('sale_payments as p')
            ->join('sales as s', 's.id', '=', 'p.sale_id')
            ->leftJoin('customers as c', 'c.id', '=', 's.customer_id')
            ->leftJoin('users as u', 'u.id', '=', 's.created_by')
            ->where('s.status', 'posted')
            ->where('p.method', 'cash')
            ->when($branchIds, fn ($q) => $q->whereIn('s.branch_id', $branchIds))
            ->select(
                'p.id',
                'p.amount',
                'p.created_at',
                DB::raw('COALESCE(s.document_number, s.reference) as invoice_no'),
                'c.name as customer_name',
                'u.name as cashier_name'
            )
            ->orderByDesc('p.created_at')
            ->limit(50)
            ->get();

        foreach ($cashSaleRows as $sr) {
            $rawEntries->push([
                'id' => 'sale-' . $sr->id,
                'occurred_at' => (string) $sr->created_at,
                'reference' => (string) ($sr->invoice_no ?: 'SALE-' . $sr->id),
                'title' => 'Showroom Direct Cash Sale',
                'subtitle' => 'Cust: ' . ($sr->customer_name ?: 'Walk-in Customer'),
                'inflow' => (float) $sr->amount,
                'outflow' => 0.0,
                'affects_balance' => true,
                'actor' => $sr->cashier_name ?: 'Cashier',
                'status_label' => 'Invoice Settled',
                'status_tone' => 'emerald',
            ]);
        }

        $instCashRows = DB::table('installment_payments as p')
            ->join('installment_accounts as a', 'a.id', '=', 'p.installment_account_id')
            ->leftJoin('customers as c', 'c.id', '=', 'a.customer_id')
            ->leftJoin('users as u', 'u.id', '=', 'p.actor_id')
            ->where('p.method', 'cash')
            ->when($branchIds, fn ($q) => $q->whereIn('a.branch_id', $branchIds))
            ->select(
                'p.id',
                'p.amount',
                'p.created_at',
                DB::raw('COALESCE(p.receipt, a.document_number, a.reference) as receipt_no'),
                'a.document_number as account_no',
                'c.name as customer_name',
                'u.name as actor_name'
            )
            ->orderByDesc('p.created_at')
            ->limit(50)
            ->get();

        foreach ($instCashRows as $ir) {
            $custDesc = ($ir->customer_name ?: 'Customer') . ($ir->account_no ? " ({$ir->account_no})" : '');
            $rawEntries->push([
                'id' => 'inst-' . $ir->id,
                'occurred_at' => (string) $ir->created_at,
                'reference' => (string) ($ir->receipt_no ?: 'RCP-' . $ir->id),
                'title' => 'Installment Payment (Cash)',
                'subtitle' => 'Cust: ' . $custDesc,
                'inflow' => (float) $ir->amount,
                'outflow' => 0.0,
                'affects_balance' => true,
                'actor' => $ir->actor_name ?: 'Cashier',
                'status_label' => 'Receipt Posted',
                'status_tone' => 'emerald',
            ]);
        }

        $transferRows = $scope(
            DB::table('cash_transfers')
                ->whereIn('type', ['rep_trip_cashier_handover', 'cashier_banking', 'cashier_branch_transfer'])
                ->where('status', '!=', 'rejected')
                ->orderByDesc('created_at')
                ->limit(50),
            $branchIds
        )->get();

        foreach ($transferRows as $tr) {
            $isHandover = $tr->type === 'rep_trip_cashier_handover';
            $isApproved = $tr->status === 'approved';
            $title = match ($tr->type) {
                'cashier_banking' => 'Commercial Bank Day-End Deposit',
                'cashier_branch_transfer' => 'Branch Cash Vault Transfer',
                default => 'Sales Rep Trip Collection Handover',
            };
            $refInfo = $tr->reference_number ? "Ref: {$tr->reference_number}" : $tr->destination_name;
            $rawEntries->push([
                'id' => 'trf-' . $tr->id,
                'occurred_at' => (string) $tr->created_at,
                'reference' => (string) $tr->transfer_number,
                'title' => $title,
                'subtitle' => $isHandover
                    ? $tr->source_name
                    : "{$refInfo} (" . ($isApproved ? 'Approved' : 'Pending Manager Approval') . ')',
                'inflow' => $isHandover ? (float) $tr->amount : 0.0,
                'outflow' => $isHandover ? 0.0 : (float) $tr->amount,
                'affects_balance' => $isApproved,
                'actor' => $tr->submitted_by ?: 'Cashier',
                'status_label' => $isApproved ? ($isHandover ? 'Verified at Desk' : 'Approved & Posted') : 'Pending Sign-off',
                'status_tone' => $isApproved ? 'emerald' : 'amber',
            ]);
        }

        $expenseRows = $scope(
            DB::table('expenses as e')
                ->leftJoin('expense_categories as ec', 'ec.id', '=', 'e.expense_category_id')
                ->leftJoin('users as u', 'u.id', '=', 'e.created_by')
                ->where('e.method', 'cash')
                ->where('e.status', 'approved')
                ->select('e.id', 'e.reference', 'e.amount', 'e.description', 'e.expense_date', 'e.created_at', 'ec.name as category_name', 'u.name as creator_name')
                ->orderByDesc('e.created_at')
                ->limit(50),
            $branchIds,
            'e.branch_id'
        )->get();

        foreach ($expenseRows as $er) {
            $rawEntries->push([
                'id' => 'exp-' . $er->id,
                'occurred_at' => (string) ($er->created_at ?: ($er->expense_date . ' 00:00:00')),
                'reference' => (string) ($er->reference ?: 'EXP-' . $er->id),
                'title' => 'Approved Till Cash Expense',
                'subtitle' => ($er->category_name ?: 'Expense') . ' — ' . ($er->description ?: 'Operating disbursement'),
                'inflow' => 0.0,
                'outflow' => (float) $er->amount,
                'affects_balance' => true,
                'actor' => $er->creator_name ?: 'Staff',
                'status_label' => 'Approved Expense',
                'status_tone' => 'neutral',
            ]);
        }

        $running = 0.0;
        $chronological = $rawEntries->sortBy('occurred_at')->values()->map(function ($entry) use (&$running) {
            if ($entry['affects_balance']) {
                $running += $entry['inflow'] - $entry['outflow'];
            }
            $entry['running_balance'] = $running;
            unset($entry['affects_balance']);
            return $entry;
        });

        $ledgerEntries = $chronological->reverse()->take(100)->values();

        return response()->json([
            'opening_float' => $openingFloat,
            'cash_sales' => $cashSales,
            'installment_cash' => $installmentCash,
            'rep_handovers_received' => $repHandoverCash,
            'bank_deposits_sent' => $bankDepositsOut,
            'branch_transfers_sent' => $branchTransfersOut,
            'branch_vault_balance' => $branchVaultBalance,
            'cash_refunds_out' => $cashRefundsOut,
            'current_cash_in_hand' => $currentCashInHand,
            'in_transit_cash' => $inTransitCash,
            'active_trips_count' => $activeTripsCount,
            'pending_approval_count' => $pendingApprovalCount,
            'pending_approval_amount' => $pendingApprovalAmount,
            'ledger_entries' => $ledgerEntries,
        ]);
    }

    private function scopedQuery(Request $request)
    {
        $query = DB::table('cash_transfers');
        if (! $request->user()->hasRole('Super Administrator')) {
            $query->whereIn('branch_id', $request->user()->branches()->select('branches.id'));
        }
        return $query;
    }

    private function scopedBankAccount(Request $request, int $id): object
    {
        $query = DB::table('bank_accounts')->where('id', $id);
        if (! $request->user()->hasRole('Super Administrator')) {
            $query->whereIn('branch_id', $request->user()->branches()->select('branches.id'));
        }
        $account = $query->first();
        abort_unless($account, 404, 'Destination bank account not found');
        return $account;
    }
}
