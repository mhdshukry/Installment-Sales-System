<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\BranchAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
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
        $user = $request->user();

        $branchScope = null;
        if ($branchId !== null && $branchId !== '') {
            $targetBranchId = (int) $branchId;
            if ($user) {
                BranchAccess::ensure($user, $targetBranchId);
            }
            $branchScope = $targetBranchId;
        } elseif ($user && ! $user->hasRole('Super Administrator')) {
            $branchScope = $user->branches()->pluck('branches.id')->map(fn ($id) => (int) $id)->all();
        }

        $journalEntries = self::buildJournalEntries($startDate, $endDate, $branchScope);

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
            'system' => 'Installment Sales GL Engine',
            'period' => ['start_date' => $startDate, 'end_date' => $endDate],
            'total_journals' => count($journalEntries),
            'total_debit' => round($totalDebits, 2),
            'total_credit' => round($totalCredits, 2),
            'balanced' => abs($totalDebits - $totalCredits) < 0.01,
            'chart_of_accounts' => self::chartOfAccounts(),
            'entries' => $journalEntries,
        ]);
    }

    public static function chartOfAccounts(): array
    {
        return [
            ['code' => '1010', 'name' => 'Cash on Hand (Till / POS Cash)', 'type' => 'Current Asset', 'impact' => 'Debit on Cash Sales / Collections'],
            ['code' => '1015', 'name' => 'Branch Cash Vault / Clearing', 'type' => 'Current Asset', 'impact' => 'Internal Vault Cash Transfers'],
            ['code' => '1020', 'name' => 'Bank Current / Clearing Account', 'type' => 'Current Asset', 'impact' => 'Debit on Bank Transfers & Cheques'],
            ['code' => '1025', 'name' => 'Inter-Bank Transfer Clearing', 'type' => 'Current Asset', 'impact' => 'Clearing for Inter-Bank Movements'],
            ['code' => '1030', 'name' => 'Credit Card Clearing Account', 'type' => 'Current Asset', 'impact' => 'Debit on Card POS Settlement'],
            ['code' => '1050', 'name' => 'Field In-Transit Cash Clearing', 'type' => 'Current Asset', 'impact' => 'Sales Rep Trip Collections Pending Handover'],
            ['code' => '1200', 'name' => 'Accounts Receivable — Hire Purchase', 'type' => 'Receivable Asset', 'impact' => 'Debit on Origination/Interest/Penalty, Credit on Collection/Waiver'],
            ['code' => '1210', 'name' => 'Service Receivables', 'type' => 'Receivable Asset', 'impact' => 'Unsettled Workshop Service Billings'],
            ['code' => '1220', 'name' => 'POS & Trade Receivables / Rounding', 'type' => 'Receivable Asset', 'impact' => 'Short-paid / Unallocated POS Invoice Balances'],
            ['code' => '1250', 'name' => 'Staff Salary Advances Receivable', 'type' => 'Receivable Asset', 'impact' => 'Debit on Advances, Credit on Deductions'],
            ['code' => '1400', 'name' => 'Merchandise Inventory Stock', 'type' => 'Current Asset', 'impact' => 'Debit on GRN Receipts / Return Restock, Credit on COGS / Adjustments'],
            ['code' => '1500', 'name' => 'Property, Plant & Equipment (Fixed Assets)', 'type' => 'Fixed Asset', 'impact' => 'Debit on Asset Purchase, Credit on Disposal / Write-off'],
            ['code' => '2000', 'name' => 'Accounts Payable — Trade Creditors', 'type' => 'Current Liability', 'impact' => 'Credit on GRN Receipts, Debit on Supplier Payments'],
            ['code' => '2100', 'name' => 'Customer Pre-Order Deposits', 'type' => 'Current Liability', 'impact' => 'Credit on Pre-Order Deposit, Debit on Refund'],
            ['code' => '2200', 'name' => 'Output VAT / Statutory Tax Payable', 'type' => 'Current Liability', 'impact' => 'Credit on Taxable Sales Invoices'],
            ['code' => '2300', 'name' => 'Staff Wallets & Payroll Payable', 'type' => 'Current Liability', 'impact' => 'Credit on Approved Staff Salaries, Commissions & Reimbursements'],
            ['code' => '3100', 'name' => 'Owner Equity & Opening Balance', 'type' => 'Equity', 'impact' => 'Credit on Opening Bank Balances'],
            ['code' => '4000', 'name' => 'Sales Revenue — Retail & Installments', 'type' => 'Operating Revenue', 'impact' => 'Credit on Net Posted Sales'],
            ['code' => '4100', 'name' => 'Sales Returns & Allowances', 'type' => 'Contra Revenue', 'impact' => 'Debit on Approved Customer Returns'],
            ['code' => '4150', 'name' => 'Installment Waivers & Early Settlement Discounts', 'type' => 'Contra Revenue', 'impact' => 'Debit on Approved Waivers & Settlement Rebates'],
            ['code' => '4200', 'name' => 'Workshop Service & Repair Revenue', 'type' => 'Operating Revenue', 'impact' => 'Credit on Completed Workshop Jobs'],
            ['code' => '4300', 'name' => 'Installment Finance & Interest Income', 'type' => 'Operating Revenue', 'impact' => 'Credit on Contract Finance Charges'],
            ['code' => '4310', 'name' => 'Late Payment Penalty Income', 'type' => 'Other Income', 'impact' => 'Credit on Assessed Arrears Penalties & Fees'],
            ['code' => '4950', 'name' => 'Cash Till Overage / Rounding Income', 'type' => 'Other Income', 'impact' => 'Credit on Positive Shift Overages & Rounding'],
            ['code' => '4960', 'name' => 'Inventory Adjustment & Opening Stock', 'type' => 'Other Income / Equity Offset', 'impact' => 'Credit on Positive Stock Adjustments'],
            ['code' => '4970', 'name' => 'Bank Interest & Finance Income', 'type' => 'Other Income', 'impact' => 'Credit on Reconciled Bank Interest Earned'],
            ['code' => '5000', 'name' => 'Cost of Goods Sold (COGS)', 'type' => 'Cost of Sales', 'impact' => 'Debit on Posted Sales, Credit on Resellable Returns'],
            ['code' => '6100', 'name' => 'Staff Payroll & Reimbursements', 'type' => 'Operating Expense', 'impact' => 'Debit on Approved Salaries & Reimbursements'],
            ['code' => '6110', 'name' => 'Sales Commissions Expense', 'type' => 'Operating Expense', 'impact' => 'Debit on Approved Staff Commissions'],
            ['code' => '6200', 'name' => 'Warehouse Facility Overheads', 'type' => 'Operating Expense', 'impact' => 'Debit on Warehouse Overhead Expenses'],
            ['code' => '6210', 'name' => 'Showroom Electricity & Utilities', 'type' => 'Operating Expense', 'impact' => 'Debit on Branch Utility Bills'],
            ['code' => '6300', 'name' => 'Staff Travel & Road Allowances', 'type' => 'Operating Expense', 'impact' => 'Debit on Recovery & Travel Allowances'],
            ['code' => '6310', 'name' => 'Staff Welfare & Refreshments', 'type' => 'Operating Expense', 'impact' => 'Debit on Team Welfare Expenses'],
            ['code' => '6400', 'name' => 'Stationery & Office Supplies', 'type' => 'Operating Expense', 'impact' => 'Debit on Printing & Office Supplies'],
            ['code' => '6500', 'name' => 'Legal & Professional Fees', 'type' => 'Operating Expense', 'impact' => 'Debit on Retainers, Stamp Duty & Audit Fees'],
            ['code' => '6550', 'name' => 'Cash Till Shortage / Variance', 'type' => 'Operating Expense', 'impact' => 'Debit on Negative Register Shift Shortages'],
            ['code' => '6560', 'name' => 'Bank Charges & Service Fees', 'type' => 'Operating Expense', 'impact' => 'Debit on Bank Service & Reconciliation Fees'],
            ['code' => '6600', 'name' => 'Fleet & Vehicle Maintenance Expense', 'type' => 'Operating Expense', 'impact' => 'Debit on Vehicle Service Logs'],
            ['code' => '6650', 'name' => 'Marketing & Promotional Campaigns', 'type' => 'Operating Expense', 'impact' => 'Debit on Branch Promotions & Advertising'],
            ['code' => '6700', 'name' => 'Inventory Shrinkage & Write-Off Expense', 'type' => 'Operating Expense', 'impact' => 'Debit on Outward Stock Adjustments'],
            ['code' => '6800', 'name' => 'Asset Disposal & Write-Off Expense', 'type' => 'Operating Expense', 'impact' => 'Debit on Written-off Fixed Assets'],
            ['code' => '6900', 'name' => 'Petty Cash & Miscellaneous Operating Expenses', 'type' => 'Operating Expense', 'impact' => 'Debit on General Branch Operating Expenses'],
        ];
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

    public static function buildJournalEntries(string $startDate, string $endDate, int|array|null $branchId = null): array
    {
        $branchIds = match (true) {
            is_array($branchId) => array_values(array_unique(array_map('intval', $branchId))),
            $branchId !== null && (int) $branchId > 0 => [(int) $branchId],
            default => null,
        };

        if ($branchIds === []) {
            return [];
        }

        $scopeBranch = static function ($query, string $column) use ($branchIds): void {
            if ($branchIds !== null) {
                $query->whereIn($column, $branchIds);
            }
        };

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

        $scopeBranch($salesQuery, 's.branch_id');

        $sales = $salesQuery->select(
            's.id', 's.reference', 's.document_number', 's.created_at', 's.subtotal', 's.tax_total', 's.total',
            'ia.id as installment_account_id', DB::raw('COALESCE(ia.document_number, ia.reference) as account_number'),
            DB::raw('COALESCE(ia.interest, 0) as installment_interest'),
            'b.name as branch_name', 'c.name as customer_name'
        )->get();

        $salePaymentsBySale = $sales->isNotEmpty()
            ? DB::table('sale_payments')->whereIn('sale_id', $sales->pluck('id'))->get()->groupBy('sale_id')
            : collect();
        $saleCostsBySale = $sales->isNotEmpty()
            ? DB::table('sale_items')
                ->whereIn('sale_id', $sales->pluck('id'))
                ->selectRaw('sale_id, SUM(quantity * unit_cost) as total_cost')
                ->groupBy('sale_id')
                ->pluck('total_cost', 'sale_id')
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
                $unbalancedDiff = round($totalAmount - $paidAtPos, 2);
                if ($unbalancedDiff > 0.009) {
                    $journalEntries[] = self::makeLine(
                        $journalId, $date, 'Sales', $invRef, $contact, '1220', 'POS & Trade Receivables / Rounding',
                        $unbalancedDiff, 0.0, "Short-paid / Rounding Receivable {$invRef} — {$sale->branch_name}",
                        $taxAmount > 0 ? 'OUTPUT_TAX' : 'EXEMPT'
                    );
                } elseif ($unbalancedDiff < -0.009) {
                    $journalEntries[] = self::makeLine(
                        $journalId, $date, 'Sales', $invRef, $contact, '4950', 'Cash Till Overage / Rounding Income',
                        0.0, abs($unbalancedDiff), "POS Rounding / Overpayment {$invRef} — {$sale->branch_name}",
                        'EXEMPT'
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
                    $journalId, $date, 'Sales', $invRef, $contact, '4000', 'Sales Revenue — Retail & Installments',
                    0.0, $netRevenue, "Revenue for {$invRef}",
                    $taxAmount > 0 ? 'OUTPUT_TAX' : 'EXEMPT', $taxAmount
                );
            }
            if ($taxAmount > 0) {
                $journalEntries[] = self::makeLine(
                    $journalId, $date, 'Sales', $invRef, $contact, '2200', 'Output VAT / Statutory Tax Payable',
                    0.0, $taxAmount, "Sales Tax on {$invRef}", 'OUTPUT_TAX', $taxAmount
                );
            }

            if ($isInstallment && round((float) ($sale->installment_interest ?? 0), 2) > 0) {
                $instInterest = round((float) $sale->installment_interest, 2);
                $pushPair(
                    $date, 'Installment Interest', $sale->account_number ?: $invRef, $contact,
                    '1200', 'Accounts Receivable — Hire Purchase', '4300', 'Installment Finance & Interest Income',
                    $instInterest,
                    "Contract finance interest receivable ({$sale->account_number})",
                    "Hire purchase finance income ({$sale->account_number})"
                );
            }

            $cogs = round((float) ($saleCostsBySale[$sale->id] ?? 0), 2);
            if ($cogs > 0) {
                $pushPair(
                    $date, 'Cost of Goods Sold', $invRef, $contact,
                    '5000', 'Cost of Goods Sold (COGS)', '1400', 'Merchandise Inventory Stock',
                    $cogs, "COGS for {$invRef}", "Inventory relieved on {$invRef}"
                );
            }
        }

        // 2. Installment Collections (Repayments), Reversals, Penalties, Waivers & Settlements
        $collectionsQuery = DB::table('installment_payments as p')
            ->join('installment_accounts as a', 'a.id', '=', 'p.installment_account_id')
            ->leftJoin('customers as c', 'c.id', '=', 'a.customer_id')
            ->leftJoin('branches as b', 'b.id', '=', 'a.branch_id')
            ->whereDate('p.created_at', '>=', $startDate)
            ->whereDate('p.created_at', '<=', $endDate);
        $scopeBranch($collectionsQuery, 'a.branch_id');
        $collections = $collectionsQuery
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

        // 2b. Installment Payment Reversals
        $reversalsQuery = DB::table('payment_reversals as pr')
            ->join('installment_payments as p', 'p.id', '=', 'pr.installment_payment_id')
            ->join('installment_accounts as a', 'a.id', '=', 'p.installment_account_id')
            ->leftJoin('customers as c', 'c.id', '=', 'a.customer_id')
            ->leftJoin('branches as b', 'b.id', '=', 'a.branch_id')
            ->whereDate('pr.created_at', '>=', $startDate)
            ->whereDate('pr.created_at', '<=', $endDate);
        $scopeBranch($reversalsQuery, 'a.branch_id');
        $reversals = $reversalsQuery
            ->select(
                'pr.id', 'pr.reason', 'pr.created_at', 'p.amount', 'p.method', 'p.document_number', 'p.receipt',
                DB::raw('COALESCE(a.document_number, a.reference) as account_number'), 'c.name as customer_name', 'b.name as branch_name'
            )->get();

        foreach ($reversals as $rev) {
            [$crCode, $crName] = self::methodAccount((string) ($rev->method ?? 'cash'));
            $receiptRef = 'REV-' . ($rev->document_number ?: $rev->receipt ?: $rev->id);
            $pushPair(
                substr($rev->created_at, 0, 10), 'Collection Reversals', $receiptRef, $rev->customer_name ?: 'Installment Customer',
                '1200', 'Accounts Receivable — Hire Purchase', $crCode, $crName, (float) $rev->amount,
                "Reversal {$rev->account_number}: {$rev->reason} — {$rev->branch_name}",
                "Reverse payment receipt {$receiptRef}"
            );
        }

        // 2c. Installment Penalties, Waivers & Settlements from receivable_ledger
        $ledgerAdjQuery = DB::table('receivable_ledger as rl')
            ->join('installment_accounts as a', 'a.id', '=', 'rl.installment_account_id')
            ->leftJoin('customers as c', 'c.id', '=', 'a.customer_id')
            ->leftJoin('branches as b', 'b.id', '=', 'a.branch_id')
            ->whereIn('rl.type', ['penalty', 'fee', 'waiver', 'settlement'])
            ->whereDate('rl.created_at', '>=', $startDate)
            ->whereDate('rl.created_at', '<=', $endDate);
        $scopeBranch($ledgerAdjQuery, 'a.branch_id');
        $ledgerAdjs = $ledgerAdjQuery
            ->select(
                'rl.id', 'rl.type', 'rl.debit', 'rl.credit', 'rl.created_at',
                DB::raw('COALESCE(a.document_number, a.reference) as account_number'),
                'c.name as customer_name', 'b.name as branch_name'
            )->get();

        foreach ($ledgerAdjs as $adj) {
            $date = substr($adj->created_at, 0, 10);
            $ref = ($adj->account_number ?: 'HP-' . $adj->id) . '-' . $adj->id;
            $contact = $adj->customer_name ?: 'Installment Customer';
            if (in_array($adj->type, ['penalty', 'fee'], true) && (float) $adj->debit > 0) {
                $pushPair(
                    $date, 'Late Payment Penalties', $ref, $contact,
                    '1200', 'Accounts Receivable — Hire Purchase', '4310', 'Late Payment Penalty Income',
                    (float) $adj->debit,
                    "Penalty accrued on {$adj->account_number} — {$adj->branch_name}",
                    "Late payment penalty income"
                );
            } elseif (in_array($adj->type, ['waiver', 'settlement'], true) && (float) $adj->credit > 0) {
                $pushPair(
                    $date, 'Waivers & Settlements', $ref, $contact,
                    '4150', 'Installment Waivers & Early Settlement Discounts', '1200', 'Accounts Receivable — Hire Purchase',
                    (float) $adj->credit,
                    ucfirst($adj->type) . " credit on {$adj->account_number} — {$adj->branch_name}",
                    "Receivable adjustment on {$adj->account_number}"
                );
            }
        }

        // 3. Operational Expenses (approved only)
        $expensesQuery = DB::table('expenses as e')
            ->leftJoin('expense_categories as ec', 'ec.id', '=', 'e.expense_category_id')
            ->leftJoin('branches as b', 'b.id', '=', 'e.branch_id')
            ->where('e.status', 'approved')
            ->whereDate('e.expense_date', '>=', $startDate)
            ->whereDate('e.expense_date', '<=', $endDate);
        $scopeBranch($expensesQuery, 'e.branch_id');
        $expenses = $expensesQuery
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

        // 4. Approved Sales Returns & Inventory/COGS Reversal
        $returnsQuery = DB::table('sale_returns as sr')
            ->join('sales as s', 's.id', '=', 'sr.sale_id')
            ->leftJoin('installment_accounts as ia', 'ia.sale_id', '=', 's.id')
            ->leftJoin('refunds as rf', 'rf.sale_return_id', '=', 'sr.id')
            ->leftJoin('customers as c', 'c.id', '=', 's.customer_id')
            ->leftJoin('branches as b', 'b.id', '=', 'sr.branch_id')
            ->where('sr.status', 'approved')
            ->whereDate('sr.created_at', '>=', $startDate)
            ->whereDate('sr.created_at', '<=', $endDate);
        $scopeBranch($returnsQuery, 'sr.branch_id');
        $returns = $returnsQuery
            ->select(
                'sr.id', 'sr.reference', 'sr.refund_total', 'sr.net_refund_payable', 'sr.refund_method', 'sr.condition', 'sr.created_at',
                'ia.id as installment_account_id', DB::raw('COALESCE(ia.document_number, ia.reference) as account_number'),
                'rf.amount as cash_refund_amount', 'rf.method as cash_refund_method',
                'c.name as customer_name', 'b.name as branch_name'
            )
            ->get();

        $returnCostByReturn = $returns->isNotEmpty()
            ? DB::table('return_items as ri')
                ->join('sale_items as si', 'si.id', '=', 'ri.sale_item_id')
                ->whereIn('ri.sale_return_id', $returns->pluck('id'))
                ->selectRaw('ri.sale_return_id, SUM(ri.quantity * si.unit_cost) as total_cost')
                ->groupBy('ri.sale_return_id')
                ->pluck('total_cost', 'sale_return_id')
            : collect();

        foreach ($returns as $ret) {
            $date = substr($ret->created_at, 0, 10);
            $ref = 'RET-' . str_pad((string) $ret->id, 4, '0', STR_PAD_LEFT);
            $contact = $ret->customer_name ?: 'Walk-in Customer';
            $effectiveTotal = round((float) ($ret->net_refund_payable ?? $ret->refund_total), 2);
            $cashRefundAmt = round((float) ($ret->cash_refund_amount ?? 0), 2);

            if ($ret->installment_account_id) {
                $arCreditAmt = round(max(0.0, $effectiveTotal - $cashRefundAmt), 2);
                if ($arCreditAmt > 0) {
                    $pushPair(
                        $date, 'Returns', $ref, $contact,
                        '4100', 'Sales Returns & Allowances', '1200', 'Accounts Receivable — Hire Purchase', $arCreditAmt,
                        "Installment Sales Return {$ref} ({$ret->account_number}) — {$ret->branch_name}",
                        "AR credit reversal for {$ref}", 'EXEMPT'
                    );
                }
                if ($cashRefundAmt > 0) {
                    [$crCode, $crName] = self::methodAccount((string) ($ret->cash_refund_method ?? $ret->refund_method ?? 'cash'));
                    $pushPair(
                        $date, 'Returns', $ref, $contact,
                        '4100', 'Sales Returns & Allowances', $crCode, $crName, $cashRefundAmt,
                        "Deposit refund on {$ref} — {$ret->branch_name}", "Cash deposit refund for {$ref}", 'EXEMPT'
                    );
                }
            } else {
                [$crCode, $crName] = self::methodAccount((string) ($ret->cash_refund_method ?? $ret->refund_method ?? 'cash'));
                $payoutAmt = $cashRefundAmt > 0 ? $cashRefundAmt : $effectiveTotal;
                $pushPair(
                    $date, 'Returns', $ref, $contact,
                    '4100', 'Sales Returns & Allowances', $crCode, $crName, $payoutAmt,
                    "Approved Sales Return {$ref} — {$ret->branch_name}", "Refund payout for {$ref}", 'EXEMPT'
                );
            }

            if (($ret->condition ?? 'resellable') === 'resellable') {
                $restockCost = round((float) ($returnCostByReturn[$ret->id] ?? 0), 2);
                if ($restockCost > 0) {
                    $pushPair(
                        $date, 'Returns', $ref, $contact,
                        '1400', 'Merchandise Inventory Stock', '5000', 'Cost of Goods Sold (COGS)', $restockCost,
                        "Inventory restocked from {$ref} — {$ret->branch_name}",
                        "COGS reversal on resellable return {$ref}"
                    );
                }
            }
        }

        // 5. Received Purchases & Partial GRNs (Inventory Inward AP)
        $hasGrnTable = Schema::hasTable('purchase_receipts');
        if ($hasGrnTable) {
            $grnQuery = DB::table('purchase_receipts as pr')
                ->join('purchases as pur', 'pur.id', '=', 'pr.purchase_id')
                ->leftJoin('suppliers as sup', 'sup.id', '=', 'pur.supplier_id')
                ->leftJoin('branches as b', 'b.id', '=', 'pr.branch_id')
                ->leftJoin('warehouses as w', 'w.id', '=', 'pr.warehouse_id')
                ->whereDate('pr.received_at', '>=', $startDate)
                ->whereDate('pr.received_at', '<=', $endDate);
            $scopeBranch($grnQuery, 'pr.branch_id');
            $grnReceipts = $grnQuery
                ->select('pr.id', 'pr.purchase_id', 'pr.grn_number', 'pr.supplier_invoice', 'pr.total_received_value', 'pr.received_at', 'pur.document_number as po_number', 'sup.name as supplier_name', 'b.name as branch_name', 'w.name as warehouse_name')
                ->get();
        } else {
            $grnReceipts = collect();
        }

        foreach ($grnReceipts as $grn) {
            $ref = $grn->grn_number ?: ($grn->supplier_invoice ?: ('GRN-' . $grn->id));
            $facilitySuffix = $grn->warehouse_name ? " / {$grn->warehouse_name}" : '';
            $pushPair(
                substr($grn->received_at, 0, 10), 'Purchases / GRN', $ref, $grn->supplier_name ?: 'Trade Supplier',
                '1400', 'Merchandise Inventory Stock', '2000', 'Accounts Payable — Trade Creditors', (float) $grn->total_received_value,
                "GRN {$ref} into Showroom (PO " . ($grn->po_number ?: $grn->purchase_id) . ") — {$grn->branch_name}{$facilitySuffix}", "Payable accrued for {$ref}"
            );
        }

        // Legacy fallback for historical fully-received POs with no purchase_receipts rows
        $legacyQuery = DB::table('purchases as pur')
            ->leftJoin('suppliers as sup', 'sup.id', '=', 'pur.supplier_id')
            ->leftJoin('branches as b', 'b.id', '=', 'pur.branch_id')
            ->where('pur.status', 'received')
            ->when($hasGrnTable, function ($q) {
                $q->whereNotExists(function ($sub) {
                    $sub->select(DB::raw(1))->from('purchase_receipts')->whereColumn('purchase_receipts.purchase_id', 'pur.id');
                });
            })
            ->whereDate('pur.updated_at', '>=', $startDate)
            ->whereDate('pur.updated_at', '<=', $endDate);
        $scopeBranch($legacyQuery, 'pur.branch_id');
        $legacyPurchases = $legacyQuery
            ->select('pur.id', 'pur.reference', 'pur.supplier_invoice', 'pur.total', 'pur.updated_at', 'sup.name as supplier_name', 'b.name as branch_name')
            ->get();

        foreach ($legacyPurchases as $pur) {
            $ref = $pur->supplier_invoice ?: ('GRN-' . $pur->id);
            $pushPair(
                substr($pur->updated_at, 0, 10), 'Purchases / GRN', $ref, $pur->supplier_name ?: 'Trade Supplier',
                '1400', 'Merchandise Inventory Stock', '2000', 'Accounts Payable — Trade Creditors', (float) $pur->total,
                "Inventory Receipt {$ref} — {$pur->branch_name}", "Payable accrued for {$ref}"
            );
        }

        // 6. Approved Supplier Payments
        $spQuery = DB::table('supplier_payments as sp')
            ->join('purchases as pur', 'pur.id', '=', 'sp.purchase_id')
            ->leftJoin('suppliers as sup', 'sup.id', '=', 'pur.supplier_id')
            ->leftJoin('branches as b', 'b.id', '=', 'pur.branch_id')
            ->where('sp.status', 'approved')
            ->whereDate('sp.created_at', '>=', $startDate)
            ->whereDate('sp.created_at', '<=', $endDate);
        $scopeBranch($spQuery, 'pur.branch_id');
        $supplierPayments = $spQuery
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
        $ctQuery = DB::table('cash_transfers as ct')
            ->leftJoin('branches as b', 'b.id', '=', 'ct.branch_id')
            ->where('ct.status', 'approved')
            ->whereDate('ct.created_at', '>=', $startDate)
            ->whereDate('ct.created_at', '<=', $endDate);
        $scopeBranch($ctQuery, 'ct.branch_id');
        $cashTransfers = $ctQuery
            ->select('ct.*', 'b.name as branch_name')
            ->get();

        foreach ($cashTransfers as $ct) {
            $isBankDest = in_array($ct->type, ['cashier_banking', 'rep_trip_bank_deposit'], true) || $ct->destination_type === 'bank_account';
            $isVaultDest = $ct->type === 'cashier_branch_transfer' || $ct->destination_type === 'branch_vault';
            $isTripSource = $ct->source_type === 'sales_rep_trip';
            $drCode = $isBankDest ? '1020' : ($isVaultDest ? '1015' : '1010');
            $drName = $isBankDest ? 'Bank Current / Clearing Account' : ($isVaultDest ? 'Branch Cash Vault / Clearing' : 'Cash on Hand (Till)');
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

        $btQuery = DB::table('bank_transactions as bt')
            ->join('bank_accounts as ba', 'ba.id', '=', 'bt.bank_account_id')
            ->whereIn('bt.type', ['opening_balance', 'deposit', 'transfer_in', 'transfer_out', 'withdrawal', 'bank_fee', 'interest_income'])
            ->where(function ($q) {
                $q->whereNull('bt.description')->orWhere('bt.description', 'not like', 'Approved cash deposit from%');
            })
            ->whereDate('bt.created_at', '>=', $startDate)
            ->whereDate('bt.created_at', '<=', $endDate);
        $scopeBranch($btQuery, 'ba.branch_id');
        $bankTxns = $btQuery
            ->select('bt.*', 'ba.bank_name', 'ba.account_number')
            ->get();

        foreach ($bankTxns as $bt) {
            $date = substr($bt->created_at, 0, 10);
            $ref = $bt->reference ?: ('BNK-' . $bt->id);
            $contact = "{$bt->bank_name} ({$bt->account_number})";
            if ($bt->type === 'opening_balance') {
                $pushPair($date, 'Bank Opening Balances', $ref, $contact, '1020', 'Bank Current / Clearing Account', '3100', 'Owner Equity & Opening Balance', (float) $bt->amount, $bt->description ?: 'Opening bank balance', 'Opening bank equity offset');
            } elseif ($bt->type === 'deposit') {
                $pushPair($date, 'Bank Deposits', $ref, $contact, '1020', 'Bank Current / Clearing Account', '1010', 'Cash on Hand (Till)', (float) $bt->amount, $bt->description ?: 'Direct bank deposit', 'Cash deposited into bank');
            } elseif ($bt->type === 'withdrawal') {
                $pushPair($date, 'Bank Withdrawals', $ref, $contact, '1010', 'Cash on Hand (Till)', '1020', 'Bank Current / Clearing Account', (float) $bt->amount, $bt->description ?: 'Cash withdrawal', 'Bank withdrawal');
            } elseif ($bt->type === 'transfer_out') {
                $pushPair($date, 'Bank Transfers', $ref, $contact, '1025', 'Inter-Bank Transfer Clearing', '1020', 'Bank Current / Clearing Account', (float) $bt->amount, $bt->description ?: 'Inter-bank transfer out', 'Source bank transfer debit');
            } elseif ($bt->type === 'transfer_in') {
                $pushPair($date, 'Bank Transfers', $ref, $contact, '1020', 'Bank Current / Clearing Account', '1025', 'Inter-Bank Transfer Clearing', (float) $bt->amount, $bt->description ?: 'Inter-bank transfer in', 'Target bank transfer credit');
            } elseif ($bt->type === 'bank_fee') {
                $pushPair($date, 'Bank Reconciliation', $ref, $contact, '6560', 'Bank Charges & Service Fees', '1020', 'Bank Current / Clearing Account', (float) $bt->amount, $bt->description ?: 'Reconciliation bank fee adjustment', 'Bank fee debited via reconciliation');
            } elseif ($bt->type === 'interest_income') {
                $pushPair($date, 'Bank Reconciliation', $ref, $contact, '1020', 'Bank Current / Clearing Account', '4970', 'Bank Interest & Finance Income', (float) $bt->amount, $bt->description ?: 'Reconciliation bank interest credit', 'Bank interest credited via reconciliation');
            }
        }

        // 8. Cash Shift Closing Variances
        $shiftsQuery = DB::table('cash_shifts as cs')
            ->leftJoin('users as u', 'u.id', '=', 'cs.opened_by')
            ->where('cs.status', 'closed')
            ->whereNotNull('cs.variance')
            ->whereDate('cs.closed_at', '>=', $startDate)
            ->whereDate('cs.closed_at', '<=', $endDate);
        $scopeBranch($shiftsQuery, 'cs.branch_id');
        $shifts = $shiftsQuery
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
        $walletQuery = DB::table('staff_wallet_requests as swr')
            ->join('staff as st', 'st.id', '=', 'swr.staff_id')
            ->where('swr.status', 'approved')
            ->whereDate('swr.updated_at', '>=', $startDate)
            ->whereDate('swr.updated_at', '<=', $endDate);
        $scopeBranch($walletQuery, 'st.branch_id');
        $walletRequests = $walletQuery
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
                $pushPair($date, 'Staff Wallets', $ref, $wr->staff_name, '6110', 'Sales Commissions Expense', '2300', 'Staff Wallets & Payroll Payable', $amt, $wr->reason ?: 'Staff commission accrual', "Commission credited to {$wr->staff_name} wallet");
            } else {
                $pushPair($date, 'Staff Wallets', $ref, $wr->staff_name, '6100', 'Staff Payroll & Reimbursements', '2300', 'Staff Wallets & Payroll Payable', $amt, $wr->reason ?: "Staff {$wr->type}", "Credited to {$wr->staff_name} wallet");
            }
        }

        // 10. Completed Paid Service Workshop Jobs
        $servicesQuery = DB::table('service_records')
            ->where('status', 'completed')
            ->where('net_total_cost', '>', 0)
            ->whereDate('created_at', '>=', $startDate)
            ->whereDate('created_at', '<=', $endDate);
        $scopeBranch($servicesQuery, 'branch_id');
        $services = $servicesQuery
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

        // 11. Asset Purchases & Disposals
        $assetPurchasesQuery = DB::table('assets as ast')
            ->leftJoin('branches as b', 'b.id', '=', 'ast.branch_id')
            ->where('ast.purchase_cost', '>', 0)
            ->whereDate('ast.purchased_on', '>=', $startDate)
            ->whereDate('ast.purchased_on', '<=', $endDate);
        $scopeBranch($assetPurchasesQuery, 'ast.branch_id');
        $assetPurchases = $assetPurchasesQuery
            ->select('ast.id', 'ast.code', 'ast.name', 'ast.purchase_cost', 'ast.purchased_on', 'b.name as branch_name')
            ->get();

        foreach ($assetPurchases as $ap) {
            $pushPair(
                substr((string) $ap->purchased_on, 0, 10), 'Fixed Assets', $ap->code, 'Internal Fixed Asset Register',
                '1500', 'Property, Plant & Equipment (Fixed Assets)', '1010', 'Cash on Hand (Till)', (float) $ap->purchase_cost,
                "Capitalization of {$ap->name} ({$ap->code}) — {$ap->branch_name}", "Cash disbursement for {$ap->code}"
            );
        }

        $disposalsQuery = DB::table('asset_events as ae')
            ->join('assets as ast', 'ast.id', '=', 'ae.asset_id')
            ->where('ae.type', 'disposed')
            ->whereDate('ae.created_at', '>=', $startDate)
            ->whereDate('ae.created_at', '<=', $endDate);
        $scopeBranch($disposalsQuery, 'ast.branch_id');
        $disposals = $disposalsQuery
            ->select('ae.id', 'ae.note', 'ae.created_at', 'ast.code', 'ast.name', 'ast.purchase_cost')
            ->get();

        foreach ($disposals as $disp) {
            $pushPair(
                substr($disp->created_at, 0, 10), 'Fixed Assets', $disp->code, 'Internal Fixed Asset Register',
                '6800', 'Asset Disposal & Write-Off Expense', '1500', 'Property, Plant & Equipment', (float) $disp->purchase_cost,
                "Disposal of {$disp->name} ({$disp->code}): {$disp->note}", "Derecognize disposed asset {$disp->code}"
            );
        }

        // 12. Pre-Order Customer Deposits & Refunds
        $podQuery = DB::table('pre_order_deposits as pod')
            ->join('pre_orders as po', 'po.id', '=', 'pod.pre_order_id')
            ->leftJoin('customers as c', 'c.id', '=', 'po.customer_id')
            ->leftJoin('branches as b', 'b.id', '=', 'po.branch_id')
            ->whereDate('pod.created_at', '>=', $startDate)
            ->whereDate('pod.created_at', '<=', $endDate);
        $scopeBranch($podQuery, 'po.branch_id');
        $preOrderDeposits = $podQuery
            ->select('pod.*', 'c.name as customer_name', 'b.name as branch_name')
            ->get();

        foreach ($preOrderDeposits as $pod) {
            [$drCode, $drName] = self::methodAccount((string) ($pod->method ?? 'cash'));
            $ref = 'POD-' . $pod->pre_order_id;
            $pushPair(
                substr($pod->created_at, 0, 10), 'Pre-Orders', $ref, $pod->customer_name ?: 'Pre-Order Customer',
                $drCode, $drName, '2100', 'Customer Pre-Order Deposits', (float) $pod->amount,
                "Pre-order deposit ({$pod->method}) — {$pod->branch_name}", "Advance liability recorded for {$ref}"
            );
        }

        $porQuery = DB::table('pre_order_refunds as por')
            ->join('pre_orders as po', 'po.id', '=', 'por.pre_order_id')
            ->leftJoin('customers as c', 'c.id', '=', 'po.customer_id')
            ->whereDate('por.created_at', '>=', $startDate)
            ->whereDate('por.created_at', '<=', $endDate);
        $scopeBranch($porQuery, 'po.branch_id');
        $preOrderRefunds = $porQuery
            ->select('por.*', 'c.name as customer_name')
            ->get();

        foreach ($preOrderRefunds as $por) {
            [$crCode, $crName] = self::methodAccount((string) ($por->method ?? 'cash'));
            $ref = 'POR-' . $por->pre_order_id;
            $pushPair(
                substr($por->created_at, 0, 10), 'Pre-Orders', $ref, $por->customer_name ?: 'Pre-Order Customer',
                '2100', 'Customer Pre-Order Deposits', $crCode, $crName, (float) $por->amount,
                "Pre-order cancellation refund {$ref}: {$por->reason}", "Refund payout ({$por->method})"
            );
        }

        // 13. Stock Adjustments & Discrepancy Movements
        $stockAdjQuery = DB::table('stock_movements as sm')
            ->join('inventory_locations as loc', 'loc.id', '=', 'sm.inventory_location_id')
            ->join('products as p', 'p.id', '=', 'sm.product_id')
            ->whereIn('sm.type', ['adjustment', 'write_off', 'quarantine_writeoff'])
            ->whereDate('sm.created_at', '>=', $startDate)
            ->whereDate('sm.created_at', '<=', $endDate);
        $scopeBranch($stockAdjQuery, 'loc.branch_id');
        $stockAdj = $stockAdjQuery
            ->select('sm.id', 'sm.reference', 'sm.quantity', 'sm.unit_cost', 'sm.type', 'sm.reason', 'sm.created_at', 'p.name as product_name', 'p.sku')
            ->get();

        foreach ($stockAdj as $adj) {
            $val = round(abs((float) $adj->quantity) * (float) $adj->unit_cost, 2);
            if ($val <= 0) {
                continue;
            }
            $date = substr($adj->created_at, 0, 10);
            $ref = 'ADJ-' . $adj->id;
            if ((float) $adj->quantity > 0) {
                $pushPair(
                    $date, 'Inventory Adjustments', $ref, "{$adj->product_name} ({$adj->sku})",
                    '1400', 'Merchandise Inventory Stock', '4960', 'Inventory Adjustment & Opening Stock', $val,
                    $adj->reason ?: "Positive stock adjustment ({$adj->sku})", "Stock valuation increase"
                );
            } else {
                $pushPair(
                    $date, 'Inventory Adjustments', $ref, "{$adj->product_name} ({$adj->sku})",
                    '6700', 'Inventory Shrinkage & Write-Off Expense', '1400', 'Merchandise Inventory Stock', $val,
                    $adj->reason ?: "Stock reduction / write-off ({$adj->sku})", "Inventory relieved on adjustment"
                );
            }
        }

        // 13b. Approved Inter-Facility Transfers (e.g., Showroom -> Warehouse)
        $transferQuery = DB::table('stock_movements as sm')
            ->join('inventory_locations as loc', 'loc.id', '=', 'sm.inventory_location_id')
            ->join('products as p', 'p.id', '=', 'sm.product_id')
            ->where('sm.type', 'transfer')
            ->whereDate('sm.created_at', '>=', $startDate)
            ->whereDate('sm.created_at', '<=', $endDate);
        $scopeBranch($transferQuery, 'loc.branch_id');
        $transferRows = $transferQuery
            ->select('sm.id', 'sm.operation_id', 'sm.quantity', 'sm.unit_cost', 'sm.reason', 'sm.created_at', 'loc.name as location_name', 'p.name as product_name', 'p.sku')
            ->orderBy('sm.id')
            ->get()
            ->groupBy('operation_id');

        foreach ($transferRows as $opId => $pair) {
            $outRow = $pair->first(fn ($r) => (float) $r->quantity < 0);
            $inRow = $pair->first(fn ($r) => (float) $r->quantity > 0);
            if (! $outRow && ! $inRow) {
                continue;
            }
            $sample = $inRow ?: $outRow;
            $val = round(abs((float) $sample->quantity) * (float) $sample->unit_cost, 2);
            if ($val <= 0) {
                continue;
            }
            $fromName = $outRow?->location_name ?: 'Showroom';
            $toName = $inRow?->location_name ?: 'Warehouse';
            $ref = 'STN-' . strtoupper(substr((string) ($opId ?: $sample->id), 0, 8));
            $date = substr((string) $sample->created_at, 0, 10);
            $pushPair(
                $date, 'Inventory Transfers', $ref, "{$sample->product_name} ({$sample->sku})",
                '1400', 'Merchandise Inventory Stock', '1400', 'Merchandise Inventory Stock', $val,
                "Transfer In -> {$toName} ({$sample->sku})", "Transfer Out <- {$fromName} ({$sample->sku})"
            );
        }

        // 14. Vehicle Maintenance Logs
        $fleetQuery = DB::table('vehicle_maintenance_logs as vml')
            ->join('vehicles as v', 'v.id', '=', 'vml.vehicle_id')
            ->where('vml.cost_lkr', '>', 0)
            ->whereDate('vml.service_date', '>=', $startDate)
            ->whereDate('vml.service_date', '<=', $endDate);
        $scopeBranch($fleetQuery, 'vml.branch_id');
        $fleetMaint = $fleetQuery
            ->select('vml.*', 'v.registration_number')
            ->get();

        foreach ($fleetMaint as $vm) {
            $ref = $vm->invoice_ref ?: ('VM-' . $vm->id);
            $pushPair(
                $vm->service_date, 'Fleet Maintenance', $ref, $vm->workshop_name ?: $vm->registration_number,
                '6600', 'Fleet & Vehicle Maintenance Expense', '1010', 'Cash on Hand (Till)', (float) $vm->cost_lkr,
                "{$vm->service_type} — {$vm->registration_number}", "Workshop cash settlement {$ref}"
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
            'branch_id' => 'nullable|integer|exists:branches,id',
            'start_date' => 'nullable|date_format:Y-m-d',
            'end_date' => 'nullable|date_format:Y-m-d',
        ]);

        $requestedFormat = strtolower((string) ($data['format'] ?? 'json'));
        $exportParams = [
            'format' => $requestedFormat,
            'start_date' => $data['start_date'] ?? now()->subDays(1)->toDateString(),
            'end_date' => $data['end_date'] ?? now()->toDateString(),
        ];
        if (! empty($data['branch_id'])) {
            $exportParams['branch_id'] = (int) $data['branch_id'];
        }

        $exportReq = new Request($exportParams);
        $exportReq->setUserResolver($request->getUserResolver());

        $glResponse = $this->glExport($exportReq);
        if ($glResponse instanceof JsonResponse) {
            $payload = $glResponse->getData(true);
        } else {
            $jsonReq = new Request(array_merge($exportParams, ['format' => 'json']));
            $jsonReq->setUserResolver($request->getUserResolver());
            $summaryData = $this->glExport($jsonReq)->getData(true);
            $payload = array_merge($summaryData, [
                'format' => $requestedFormat,
                'csv_payload' => $glResponse->getContent(),
            ]);
        }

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
