<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class AccountingIntegrationController extends Controller
{
    public function glExport(Request $request): Response|JsonResponse
    {
        Gate::authorize('reports.view');

        $format = strtolower($request->input('format', 'json'));
        $startDate = $request->input('start_date', now()->subDays(30)->toDateString());
        $endDate = $request->input('end_date', now()->toDateString());
        $branchId = $request->input('branch_id');

        $journalEntries = self::buildJournalEntries($startDate, $endDate, $branchId ? (int) $branchId : null);

        // Render in requested format
        if ($format === 'xero') {
            return self::renderXeroCsv($journalEntries, $startDate, $endDate);
        } elseif ($format === 'quickbooks') {
            return self::renderQuickBooksCsv($journalEntries, $startDate, $endDate);
        } elseif ($format === 'sage') {
            return self::renderSageCsv($journalEntries, $startDate, $endDate);
        }

        // Default JSON
        $totalDebits = array_sum(array_column($journalEntries, 'debit'));
        $totalCredits = array_sum(array_column($journalEntries, 'credit'));

        return response()->json([
            'system' => 'Installment365 General Ledger Engine',
            'period' => ['start_date' => $startDate, 'end_date' => $endDate],
            'total_journals' => count($journalEntries),
            'total_debit' => round($totalDebits, 2),
            'total_credit' => round($totalCredits, 2),
            'balanced' => abs($totalDebits - $totalCredits) < 0.01,
            'entries' => $journalEntries,
        ]);
    }

    private static function methodAccount(string $method): array
    {
        return match (strtolower($method)) {
            'bank_transfer', 'cheque', 'bank' => ['1020', 'Bank Current / Clearing Account'],
            'card' => ['1030', 'Credit Card Clearing'],
            default => ['1010', 'Cash on Hand (Till)'],
        };
    }

    private static function makeLine(
        int $journalId,
        string $date,
        string $source,
        string $reference,
        string $contact,
        string $accountCode,
        string $accountName,
        float $debit,
        float $credit,
        string $description,
        string $taxType = 'EXEMPT',
        float $taxAmount = 0.0
    ): array {
        return [
            'journal_id' => "JRN-{$journalId}",
            'date' => $date,
            'source' => $source,
            'reference' => $reference,
            'contact' => $contact,
            'account_code' => $accountCode,
            'account_name' => $accountName,
            'debit' => round($debit, 2),
            'credit' => round($credit, 2),
            'description' => $description,
            'tax_type' => $taxType,
            'tax_amount' => round($taxAmount, 2),
        ];
    }

    public static function buildJournalEntries(string $startDate, string $endDate, ?int $branchId = null): array
    {
        $journalEntries = [];
        $journalId = 1000;

        $pushPair = static function (
            string $date,
            string $source,
            string $reference,
            string $contact,
            string $debitCode,
            string $debitName,
            string $creditCode,
            string $creditName,
            float $amount,
            string $debitDesc,
            string $creditDesc,
            string $taxType = 'NONE'
        ) use (&$journalEntries, &$journalId): void {
            if (round($amount, 2) <= 0) {
                return;
            }
            $journalId++;
            $journalEntries[] = self::makeLine($journalId, $date, $source, $reference, $contact, $debitCode, $debitName, $amount, 0.0, $debitDesc, $taxType);
            $journalEntries[] = self::makeLine($journalId, $date, $source, $reference, $contact, $creditCode, $creditName, 0.0, $amount, $creditDesc, $taxType);
        };

        // 1. Sales & Revenue Journals (splitting installment down-payments into Cash/Bank and financed balance into AR 1200)
        $salesQuery = DB::table('sales as s')
            ->leftJoin('branches as b', 'b.id', '=', 's.branch_id')
            ->leftJoin('customers as c', 'c.id', '=', 's.customer_id')
            ->leftJoin('installment_accounts as ia', 'ia.sale_id', '=', 's.id')
            ->where('s.status', 'posted')
            ->whereDate('s.created_at', '>=', $startDate)
            ->whereDate('s.created_at', '<=', $endDate);

        if ($branchId) {
            $salesQuery->where('s.branch_id', $branchId);
        }

        $sales = $salesQuery->select(
            's.id', 's.reference', 's.document_number', 's.created_at', 's.subtotal', 's.tax_total', 's.total',
            'ia.id as installment_account_id', DB::raw('COALESCE(ia.document_number, ia.reference) as account_number'),
            'b.name as branch_name', 'c.name as customer_name'
        )->get();

        $salePaymentsBySale = $sales->isNotEmpty()
            ? DB::table('sale_payments')->whereIn('sale_id', $sales->pluck('id'))->get()->groupBy('sale_id')
            : collect();

        foreach ($sales as $sale) {
            $journalId++;
            $date = substr($sale->created_at, 0, 10);
            $isInstallment = !empty($sale->installment_account_id);
            $invRef = $sale->document_number ?: $sale->reference;
            $totalAmount = round((float) $sale->total, 2);
            $taxAmount = round((float) $sale->tax_total, 2);
            $netRevenue = round(max(0.0, $totalAmount - $taxAmount), 2);
            $contact = $sale->customer_name ?: 'Walk-in Retail Customer';
            $salePays = $salePaymentsBySale->get($sale->id, collect());
            $paidAtPos = round((float) $salePays->sum('amount'), 2);

            if ($isInstallment) {
                foreach ($salePays as $pay) {
                    $amt = round((float) $pay->amount, 2);
                    if ($amt <= 0) continue;
                    [$accCode, $accName] = self::methodAccount((string) ($pay->method ?? 'cash'));
                    $journalEntries[] = self::makeLine(
                        $journalId, $date, 'Sales', $invRef, $contact, $accCode, $accName,
                        $amt, 0.0, "Installment Down Payment {$invRef} ({$sale->account_number}) — {$sale->branch_name}",
                        $taxAmount > 0 ? 'OUTPUT_TAX' : 'EXEMPT'
                    );
                }
                $financed = round(max(0.0, $totalAmount - $paidAtPos), 2);
                if ($financed > 0) {
                    $journalEntries[] = self::makeLine(
                        $journalId, $date, 'Sales', $invRef, $contact, '1200', 'Accounts Receivable — Hire Purchase',
                        $financed, 0.0, "Financed Receivable {$invRef} ({$sale->account_number}) — {$sale->branch_name}",
                        $taxAmount > 0 ? 'OUTPUT_TAX' : 'EXEMPT'
                    );
                }
            } elseif ($salePays->isNotEmpty()) {
                foreach ($salePays as $pay) {
                    $amt = round((float) $pay->amount, 2);
                    if ($amt <= 0) continue;
                    [$accCode, $accName] = self::methodAccount((string) ($pay->method ?? 'cash'));
                    $journalEntries[] = self::makeLine(
                        $journalId, $date, 'Sales', $invRef, $contact, $accCode, $accName,
                        $amt, 0.0, "Invoice {$invRef} — {$sale->branch_name}",
                        $taxAmount > 0 ? 'OUTPUT_TAX' : 'EXEMPT'
                    );
                }
            } else {
                $journalEntries[] = self::makeLine(
                    $journalId, $date, 'Sales', $invRef, $contact, '1010', 'Cash on Hand (Till)',
                    $totalAmount, 0.0, "Invoice {$invRef} — {$sale->branch_name}",
                    $taxAmount > 0 ? 'OUTPUT_TAX' : 'EXEMPT'
                );
            }

            if ($netRevenue > 0) {
                $journalEntries[] = self::makeLine(
                    $journalId, $date, 'Sales', $invRef, $contact, '4000', 'Sales Revenue — Retail & Electronics',
                    0.0, $netRevenue, "Revenue for {$invRef}",
                    $taxAmount > 0 ? 'OUTPUT_TAX' : 'EXEMPT', $taxAmount
                );
            }
            if ($taxAmount > 0) {
                $journalEntries[] = self::makeLine(
                    $journalId, $date, 'Sales', $invRef, $contact, '2200', 'Output VAT / Statutory Sales Tax',
                    0.0, $taxAmount, "Sales Tax on {$invRef}", 'OUTPUT_TAX', $taxAmount
                );
            }
        }

        // 2. Installment Collections (Repayments)
        $collections = DB::table('installment_payments as p')
            ->join('installment_accounts as a', 'a.id', '=', 'p.installment_account_id')
            ->leftJoin('customers as c', 'c.id', '=', 'a.customer_id')
            ->leftJoin('branches as b', 'b.id', '=', 'a.branch_id')
            ->whereDate('p.created_at', '>=', $startDate)
            ->whereDate('p.created_at', '<=', $endDate)
            ->when($branchId, fn ($q) => $q->where('a.branch_id', $branchId))
            ->select(
                'p.id', 'p.receipt', 'p.document_number', 'p.created_at', 'p.amount', 'p.method',
                DB::raw('COALESCE(a.document_number, a.reference) as account_number'), 'c.name as customer_name', 'b.name as branch_name'
            )->get();

        foreach ($collections as $col) {
            [$accCode, $accName] = self::methodAccount((string) ($col->method ?? 'cash'));
            $receiptRef = $col->document_number ?: $col->receipt ?: "RCT-{$col->id}";
            $pushPair(
                substr($col->created_at, 0, 10), 'Collections', $receiptRef, $col->customer_name ?: 'Installment Customer',
                $accCode, $accName, '1200', 'Accounts Receivable — Hire Purchase', (float) $col->amount,
                "Repayment {$col->account_number} ({$col->method}) — {$col->branch_name}",
                "Credit customer balance on {$col->account_number}"
            );
        }

        // 3. Operational Expenses (approved only)
        $expenses = DB::table('expenses as e')
            ->leftJoin('expense_categories as ec', 'ec.id', '=', 'e.expense_category_id')
            ->leftJoin('branches as b', 'b.id', '=', 'e.branch_id')
            ->where('e.status', 'approved')
            ->whereDate('e.expense_date', '>=', $startDate)
            ->whereDate('e.expense_date', '<=', $endDate)
            ->when($branchId, fn ($q) => $q->where('e.branch_id', $branchId))
            ->select('e.id', 'e.reference', 'e.expense_date', 'e.amount', 'e.description', 'e.method', 'e.payee', 'ec.name as category_name', 'ec.gl_code', 'b.name as branch_name')
            ->get();

        foreach ($expenses as $exp) {
            [$creditAccount, $creditName] = self::methodAccount((string) ($exp->method ?? 'cash'));
            $pushPair(
                $exp->expense_date, 'Expenses', $exp->reference, $exp->payee ?: 'Vendor / Beneficiary',
                $exp->gl_code ?: '6900', $exp->category_name ?: 'General Operating Expense', $creditAccount, $creditName,
                (float) $exp->amount, "Expense: {$exp->description} ({$exp->branch_name})", "Disbursement for {$exp->reference}", 'EXEMPT'
            );
        }

        // 4. Approved Sales Returns
        $returns = DB::table('sale_returns as sr')
            ->join('sales as s', 's.id', '=', 'sr.sale_id')
            ->leftJoin('customers as c', 'c.id', '=', 's.customer_id')
            ->leftJoin('branches as b', 'b.id', '=', 'sr.branch_id')
            ->where('sr.status', 'approved')
            ->whereDate('sr.created_at', '>=', $startDate)
            ->whereDate('sr.created_at', '<=', $endDate)
            ->when($branchId, fn ($q) => $q->where('sr.branch_id', $branchId))
            ->select('sr.id', 'sr.reference', 'sr.refund_total', 'sr.refund_method', 'sr.created_at', 'c.name as customer_name', 'b.name as branch_name')
            ->get();

        foreach ($returns as $ret) {
            [$crCode, $crName] = self::methodAccount((string) ($ret->refund_method ?? 'cash'));
            $ref = 'RET-' . str_pad((string) $ret->id, 4, '0', STR_PAD_LEFT);
            $pushPair(
                substr($ret->created_at, 0, 10), 'Returns', $ref, $ret->customer_name ?: 'Walk-in Customer',
                '4100', 'Sales Returns & Allowances', $crCode, $crName, (float) $ret->refund_total,
                "Approved Sales Return {$ref} — {$ret->branch_name}", "Refund payout for {$ref}", 'EXEMPT'
            );
        }

        // 5. Received Purchases (Inventory Inward AP)
        $purchases = DB::table('purchases as pur')
            ->leftJoin('suppliers as sup', 'sup.id', '=', 'pur.supplier_id')
            ->leftJoin('branches as b', 'b.id', '=', 'pur.branch_id')
            ->where('pur.status', 'received')
            ->whereDate('pur.updated_at', '>=', $startDate)
            ->whereDate('pur.updated_at', '<=', $endDate)
            ->when($branchId, fn ($q) => $q->where('pur.branch_id', $branchId))
            ->select('pur.id', 'pur.reference', 'pur.supplier_invoice', 'pur.total', 'pur.updated_at', 'sup.name as supplier_name', 'b.name as branch_name')
            ->get();

        foreach ($purchases as $pur) {
            $ref = $pur->supplier_invoice ?: ('GRN-' . $pur->id);
            $pushPair(
                substr($pur->updated_at, 0, 10), 'Purchases', $ref, $pur->supplier_name ?: 'Trade Supplier',
                '1400', 'Inventory / Merchandise Stock', '2000', 'Accounts Payable — Trade Creditors', (float) $pur->total,
                "Inventory Receipt {$ref} — {$pur->branch_name}", "Payable accrued for {$ref}"
            );
        }

        // 6. Approved Supplier Payments
        $supplierPayments = DB::table('supplier_payments as sp')
            ->join('purchases as pur', 'pur.id', '=', 'sp.purchase_id')
            ->leftJoin('suppliers as sup', 'sup.id', '=', 'pur.supplier_id')
            ->leftJoin('branches as b', 'b.id', '=', 'pur.branch_id')
            ->where('sp.status', 'approved')
            ->whereDate('sp.created_at', '>=', $startDate)
            ->whereDate('sp.created_at', '<=', $endDate)
            ->when($branchId, fn ($q) => $q->where('pur.branch_id', $branchId))
            ->select('sp.id', 'sp.receipt', 'sp.amount', 'sp.method', 'sp.created_at', 'sup.name as supplier_name', 'b.name as branch_name')
            ->get();

        foreach ($supplierPayments as $sp) {
            [$crCode, $crName] = self::methodAccount((string) ($sp->method ?? 'bank_transfer'));
            $ref = 'SPAY-' . $sp->id;
            $pushPair(
                substr($sp->created_at, 0, 10), 'Supplier Payments', $ref, $sp->supplier_name ?: 'Trade Supplier',
                '2000', 'Accounts Payable — Trade Creditors', $crCode, $crName, (float) $sp->amount,
                "Supplier settlement {$ref} ({$sp->method}) — {$sp->branch_name}", "Disbursement for {$ref}"
            );
        }

        // 7. Approved Cash Transfers & Bank Deposits / Inter-Bank Transfers
        $cashTransfers = DB::table('cash_transfers as ct')
            ->leftJoin('branches as b', 'b.id', '=', 'ct.branch_id')
            ->where('ct.status', 'approved')
            ->whereDate('ct.created_at', '>=', $startDate)
            ->whereDate('ct.created_at', '<=', $endDate)
            ->when($branchId, fn ($q) => $q->where('ct.branch_id', $branchId))
            ->select('ct.*', 'b.name as branch_name')
            ->get();

        foreach ($cashTransfers as $ct) {
            $isBankDest = in_array($ct->type, ['cashier_banking', 'rep_trip_bank_deposit'], true) || $ct->destination_type === 'bank_account';
            $isTripSource = $ct->source_type === 'sales_rep_trip';
            $drCode = $isBankDest ? '1020' : '1010';
            $drName = $isBankDest ? 'Bank Current Account' : 'Cash on Hand (Till)';
            $crCode = $isTripSource ? '1050' : '1010';
            $crName = $isTripSource ? 'Field In-Transit Cash Clearing' : 'Cash on Hand (Till)';
            if ($drCode === $crCode) {
                $crCode = '1015';
                $crName = 'Branch Cash Vault / Clearing';
            }
            $pushPair(
                substr($ct->created_at, 0, 10), 'Treasury / Banking', $ct->transfer_number, $ct->destination_name ?: 'Bank / Vault',
                $drCode, $drName, $crCode, $crName, (float) $ct->amount,
                "Cash transfer {$ct->transfer_number}: {$ct->source_name} -> {$ct->destination_name}",
                "Transfer credit from {$ct->source_name}"
            );
        }

        $bankTxns = DB::table('bank_transactions as bt')
            ->join('bank_accounts as ba', 'ba.id', '=', 'bt.bank_account_id')
            ->whereIn('bt.type', ['deposit', 'transfer_in', 'transfer_out', 'withdrawal'])
            ->where(function ($q) {
                $q->whereNull('bt.description')->orWhere('bt.description', 'not like', 'Approved cash deposit from%');
            })
            ->whereDate('bt.created_at', '>=', $startDate)
            ->whereDate('bt.created_at', '<=', $endDate)
            ->when($branchId, fn ($q) => $q->where('ba.branch_id', $branchId))
            ->select('bt.*', 'ba.bank_name', 'ba.account_number')
            ->get();

        foreach ($bankTxns as $bt) {
            $date = substr($bt->created_at, 0, 10);
            $ref = $bt->reference ?: ('BNK-' . $bt->id);
            $contact = "{$bt->bank_name} ({$bt->account_number})";
            if ($bt->type === 'deposit') {
                $pushPair($date, 'Bank Deposits', $ref, $contact, '1020', 'Bank Current Account', '1010', 'Cash on Hand (Till)', (float) $bt->amount, $bt->description ?: 'Direct bank deposit', 'Cash deposited into bank');
            } elseif ($bt->type === 'withdrawal') {
                $pushPair($date, 'Bank Withdrawals', $ref, $contact, '1010', 'Cash on Hand (Till)', '1020', 'Bank Current Account', (float) $bt->amount, $bt->description ?: 'Cash withdrawal', 'Bank withdrawal');
            } elseif ($bt->type === 'transfer_out') {
                $pushPair($date, 'Bank Transfers', $ref, $contact, '1025', 'Inter-Bank Transfer Clearing', '1020', 'Bank Current Account', (float) $bt->amount, $bt->description ?: 'Inter-bank transfer out', 'Source bank transfer debit');
            } elseif ($bt->type === 'transfer_in') {
                $pushPair($date, 'Bank Transfers', $ref, $contact, '1020', 'Bank Current Account', '1025', 'Inter-Bank Transfer Clearing', (float) $bt->amount, $bt->description ?: 'Inter-bank transfer in', 'Target bank transfer credit');
            }
        }

        // 8. Cash Shift Closing Variances
        $shifts = DB::table('cash_shifts as cs')
            ->leftJoin('users as u', 'u.id', '=', 'cs.opened_by')
            ->where('cs.status', 'closed')
            ->whereNotNull('cs.variance')
            ->whereDate('cs.closed_at', '>=', $startDate)
            ->whereDate('cs.closed_at', '<=', $endDate)
            ->when($branchId, fn ($q) => $q->where('cs.branch_id', $branchId))
            ->select('cs.shift_number', 'cs.variance', 'cs.closed_at', 'u.name as cashier_name')
            ->get();

        foreach ($shifts as $sh) {
            $var = round((float) $sh->variance, 2);
            if (abs($var) < 0.01) continue;
            $date = substr($sh->closed_at, 0, 10);
            $cashier = $sh->cashier_name ?: 'Cashier';
            if ($var < 0) {
                $pushPair($date, 'Shift Variances', $sh->shift_number, $cashier, '6550', 'Cash Till Shortage / Variance', '1010', 'Cash on Hand (Till)', abs($var), "Cash shortage on shift {$sh->shift_number}", "Adjust till cash for shortage");
            } else {
                $pushPair($date, 'Shift Variances', $sh->shift_number, $cashier, '1010', 'Cash on Hand (Till)', '4950', 'Cash Till Overage / Misc Income', $var, "Cash overage on shift {$sh->shift_number}", "Credit till overage");
            }
        }

        // 9. Staff Wallet Requests (Advances, Salaries, Commissions, Reimbursements, Repayments)
        $walletRequests = DB::table('staff_wallet_requests as swr')
            ->join('staff as st', 'st.id', '=', 'swr.staff_id')
            ->where('swr.status', 'approved')
            ->whereDate('swr.updated_at', '>=', $startDate)
            ->whereDate('swr.updated_at', '<=', $endDate)
            ->when($branchId, fn ($q) => $q->where('st.branch_id', $branchId))
            ->select('swr.id', 'swr.type', 'swr.amount', 'swr.reason', 'swr.updated_at', 'st.name as staff_name')
            ->get();

        foreach ($walletRequests as $wr) {
            $date = substr($wr->updated_at, 0, 10);
            $ref = 'STF-' . $wr->id;
            $amt = (float) $wr->amount;
            if ($wr->type === 'advance') {
                $pushPair($date, 'Staff Wallets', $ref, $wr->staff_name, '1250', 'Staff Salary Advances Receivable', '1010', 'Cash on Hand (Till)', $amt, $wr->reason ?: 'Staff salary advance', "Cash advance paid to {$wr->staff_name}");
            } elseif ($wr->type === 'repayment') {
                $pushPair($date, 'Staff Wallets', $ref, $wr->staff_name, '1010', 'Cash on Hand (Till)', '1250', 'Staff Salary Advances Receivable', $amt, $wr->reason ?: 'Staff advance deduction/repayment', "Advance recovered from {$wr->staff_name}");
            } elseif ($wr->type === 'commission') {
                $pushPair($date, 'Staff Wallets', $ref, $wr->staff_name, '6110', 'Sales Commissions Expense', '1010', 'Cash on Hand (Till)', $amt, $wr->reason ?: 'Staff commission payout', "Commission paid to {$wr->staff_name}");
            } else {
                $pushPair($date, 'Staff Wallets', $ref, $wr->staff_name, '6100', 'Staff Payroll & Reimbursements', '1010', 'Cash on Hand (Till)', $amt, $wr->reason ?: "Staff {$wr->type}", "Paid to {$wr->staff_name}");
            }
        }

        // 10. Completed Paid Service Workshop Jobs
        $services = DB::table('service_records')
            ->where('status', 'completed')
            ->where('net_total_cost', '>', 0)
            ->whereDate('created_at', '>=', $startDate)
            ->whereDate('created_at', '<=', $endDate)
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->select('id', 'service_job_number', 'customer_name', 'net_total_cost', 'payment_status', 'created_at')
            ->get();

        foreach ($services as $srv) {
            $isSettled = $srv->payment_status === 'settled';
            $pushPair(
                substr($srv->created_at, 0, 10), 'Workshop Services', $srv->service_job_number, $srv->customer_name ?: 'Service Customer',
                $isSettled ? '1010' : '1210', $isSettled ? 'Cash on Hand (Till)' : 'Service Receivables',
                '4200', 'Workshop Service & Repair Revenue', (float) $srv->net_total_cost,
                "Service job {$srv->service_job_number}", "Service revenue earned"
            );
        }

        // 11. Asset Disposals
        $disposals = DB::table('asset_events as ae')
            ->join('assets as ast', 'ast.id', '=', 'ae.asset_id')
            ->where('ae.type', 'disposed')
            ->whereDate('ae.created_at', '>=', $startDate)
            ->whereDate('ae.created_at', '<=', $endDate)
            ->when($branchId, fn ($q) => $q->where('ast.branch_id', $branchId))
            ->select('ae.id', 'ae.note', 'ae.created_at', 'ast.code', 'ast.name', 'ast.purchase_cost')
            ->get();

        foreach ($disposals as $disp) {
            $pushPair(
                substr($disp->created_at, 0, 10), 'Fixed Assets', $disp->code, 'Internal Fixed Asset Register',
                '6800', 'Asset Disposal & Write-Off Expense', '1500', 'Property, Plant & Equipment', (float) $disp->purchase_cost,
                "Disposal of {$disp->name} ({$disp->code}): {$disp->note}", "Derecognize disposed asset {$disp->code}"
            );
        }

        return $journalEntries;
    }

    public function dispatchWebhook(Request $request): JsonResponse
    {
        Gate::authorize('settings.update');

        $data = $request->validate([
            'webhook_url' => 'required|url',
            'secret' => 'nullable|string',
            'format' => 'sometimes|in:json,xero,quickbooks,sage',
            'start_date' => 'nullable|date_format:Y-m-d',
            'end_date' => 'nullable|date_format:Y-m-d',
        ]);

        $exportReq = new Request([
            'format' => 'json',
            'start_date' => $data['start_date'] ?? now()->subDays(1)->toDateString(),
            'end_date' => $data['end_date'] ?? now()->toDateString(),
        ]);
        $exportReq->setUserResolver($request->getUserResolver());

        $glResponse = $this->glExport($exportReq);
        $payload = $glResponse->getData(true);

        $secret = $data['secret'] ?? config('app.key');
        $signature = hash_hmac('sha256', json_encode($payload), $secret);

        try {
            $client = Http::timeout(10)->withHeaders([
                'X-Installment365-Signature' => "sha256={$signature}",
                'X-Installment365-Event' => 'accounting.gl.sync',
                'Content-Type' => 'application/json',
                'User-Agent' => 'Installment365-GL-Bridge/2.4',
            ]);

            $res = $client->post($data['webhook_url'], $payload);

            return response()->json([
                'success' => $res->successful(),
                'status_code' => $res->status(),
                'webhook_url' => $data['webhook_url'],
                'entries_dispatched' => count($payload['entries'] ?? []),
                'total_debit' => $payload['total_debit'] ?? 0,
                'total_credit' => $payload['total_credit'] ?? 0,
                'response_body' => Str::limit($res->body(), 300),
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'error' => $e->getMessage(),
                'webhook_url' => $data['webhook_url'],
            ], 502);
        }
    }

    public static function renderXeroCsv(array $entries, string $startDate, string $endDate): Response
    {
        $headers = ['*ContactName', '*InvoiceNumber', '*InvoiceDate', '*DueDate', '*Total', '*AccountCode', '*TaxType', '*Description'];
        $handle = fopen('php://temp', 'r+');
        fputcsv($handle, $headers);

        foreach ($entries as $e) {
            $amount = $e['debit'] > 0 ? $e['debit'] : -$e['credit'];
            fputcsv($handle, [
                $e['contact'],
                $e['reference'],
                $e['date'],
                $e['date'],
                number_format(abs($amount), 2, '.', ''),
                $e['account_code'],
                $e['tax_type'],
                $e['description'],
            ]);
        }

        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);

        $filename = "Xero_GL_Export_{$startDate}_to_{$endDate}.csv";
        return response($csv, 200, [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ]);
    }

    public static function renderQuickBooksCsv(array $entries, string $startDate, string $endDate): Response
    {
        $headers = ['JournalNo', 'JournalDate', 'AccountName', 'AccountCode', 'Debits', 'Credits', 'Description', 'Name'];
        $handle = fopen('php://temp', 'r+');
        fputcsv($handle, $headers);

        foreach ($entries as $e) {
            fputcsv($handle, [
                $e['journal_id'],
                $e['date'],
                $e['account_name'],
                $e['account_code'],
                $e['debit'] > 0 ? number_format($e['debit'], 2, '.', '') : '0.00',
                $e['credit'] > 0 ? number_format($e['credit'], 2, '.', '') : '0.00',
                $e['description'],
                $e['contact'],
            ]);
        }

        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);

        $filename = "QuickBooks_General_Journal_{$startDate}_to_{$endDate}.csv";
        return response($csv, 200, [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ]);
    }

    public static function renderSageCsv(array $entries, string $startDate, string $endDate): Response
    {
        $headers = ['Type', 'Account Reference', 'Nominal A/C Ref', 'Date', 'Ref', 'Details', 'Net Amount', 'Tax Code', 'Tax Amount'];
        $handle = fopen('php://temp', 'r+');
        fputcsv($handle, $headers);

        foreach ($entries as $e) {
            $type = $e['debit'] > 0 ? 'JD' : 'JC'; // Journal Debit or Journal Credit
            $amount = $e['debit'] > 0 ? $e['debit'] : $e['credit'];
            fputcsv($handle, [
                $type,
                $e['contact'],
                $e['account_code'],
                $e['date'],
                $e['reference'],
                $e['description'],
                number_format($amount, 2, '.', ''),
                'T0',
                '0.00',
            ]);
        }

        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);

        $filename = "Sage50_Audit_Trail_{$startDate}_to_{$endDate}.csv";
        return response($csv, 200, [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ]);
    }
}
