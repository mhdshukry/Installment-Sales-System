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

    public static function buildJournalEntries(string $startDate, string $endDate, ?int $branchId = null): array
    {
        $journalEntries = [];
        $journalId = 1000;

        // 1. Sales & Revenue Journals
        $salesQuery = DB::table('sales as s')
            ->leftJoin('branches as b', 'b.id', '=', 's.branch_id')
            ->leftJoin('customers as c', 'c.id', '=', 's.customer_id')
            ->leftJoin('installment_accounts as ia', 'ia.sale_id', '=', 's.id')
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

        foreach ($sales as $sale) {
            $journalId++;
            $date = substr($sale->created_at, 0, 10);
            $isInstallment = !empty($sale->installment_account_id);
            $invRef = $sale->document_number ?: $sale->reference;
            $totalAmount = (float) $sale->total;
            $taxAmount = (float) $sale->tax_total;
            $netRevenue = (float) $sale->subtotal ?: max(0.0, $totalAmount - $taxAmount);

            $debitAccount = $isInstallment ? '1200' : '1010'; // 1200 = Accounts Receivable, 1010 = Cash in Till
            $debitName = $isInstallment ? 'Accounts Receivable — Hire Purchase' : 'Cash on Hand (Till)';

            // Debit: Receivable or Cash
            $journalEntries[] = [
                'journal_id' => "JRN-{$journalId}",
                'date' => $date,
                'source' => 'Sales',
                'reference' => $invRef,
                'contact' => $sale->customer_name ?: 'Walk-in Retail Customer',
                'account_code' => $debitAccount,
                'account_name' => $debitName,
                'debit' => $totalAmount,
                'credit' => 0.0,
                'description' => "Invoice {$invRef}" . ($isInstallment ? " ({$sale->account_number})" : '') . " — {$sale->branch_name}",
                'tax_type' => $taxAmount > 0 ? 'OUTPUT_TAX' : 'EXEMPT',
                'tax_amount' => 0.0,
            ];

            // Credit: Sales Revenue (4000)
            $journalEntries[] = [
                'journal_id' => "JRN-{$journalId}",
                'date' => $date,
                'source' => 'Sales',
                'reference' => $invRef,
                'contact' => $sale->customer_name ?: 'Walk-in Retail Customer',
                'account_code' => '4000',
                'account_name' => 'Sales Revenue — Retail & Electronics',
                'debit' => 0.0,
                'credit' => $netRevenue,
                'description' => "Revenue for {$invRef}",
                'tax_type' => $taxAmount > 0 ? 'OUTPUT_TAX' : 'EXEMPT',
                'tax_amount' => $taxAmount,
            ];

            // Credit: Output VAT/Tax (2200) if applicable
            if ($taxAmount > 0) {
                $journalEntries[] = [
                    'journal_id' => "JRN-{$journalId}",
                    'date' => $date,
                    'source' => 'Sales',
                    'reference' => $invRef,
                    'contact' => $sale->customer_name ?: 'Walk-in Retail Customer',
                    'account_code' => '2200',
                    'account_name' => 'Output VAT / Statutory Sales Tax',
                    'debit' => 0.0,
                    'credit' => $taxAmount,
                    'description' => "Sales Tax on {$invRef}",
                    'tax_type' => 'OUTPUT_TAX',
                    'tax_amount' => $taxAmount,
                ];
            }
        }

        // 2. Installment Collections (Repayments)
        $collectionsQuery = DB::table('installment_payments as p')
            ->join('installment_accounts as a', 'a.id', '=', 'p.installment_account_id')
            ->leftJoin('customers as c', 'c.id', '=', 'a.customer_id')
            ->leftJoin('branches as b', 'b.id', '=', 'a.branch_id')
            ->whereDate('p.created_at', '>=', $startDate)
            ->whereDate('p.created_at', '<=', $endDate);

        if ($branchId) {
            $collectionsQuery->where('a.branch_id', $branchId);
        }

        $collections = $collectionsQuery->select(
            'p.id', 'p.receipt', 'p.document_number', 'p.created_at', 'p.amount', 'p.method',
            DB::raw('COALESCE(a.document_number, a.reference) as account_number'), 'c.name as customer_name', 'b.name as branch_name'
        )->get();

        foreach ($collections as $col) {
            $journalId++;
            $date = substr($col->created_at, 0, 10);
            $receiptRef = $col->document_number ?: $col->receipt ?: "RCT-{$col->id}";
            $bankAccount = $col->method === 'bank_transfer' ? '1020' : ($col->method === 'card' ? '1030' : '1010');
            $bankName = $col->method === 'bank_transfer' ? 'Bank Clearing Account' : ($col->method === 'card' ? 'Credit Card Clearing' : 'Cash in Hand');

            // Debit: Cash or Bank
            $journalEntries[] = [
                'journal_id' => "JRN-{$journalId}",
                'date' => $date,
                'source' => 'Collections',
                'reference' => $receiptRef,
                'contact' => $col->customer_name ?: 'Installment Customer',
                'account_code' => $bankAccount,
                'account_name' => $bankName,
                'debit' => (float) $col->amount,
                'credit' => 0.0,
                'description' => "Repayment {$col->account_number} ({$col->method}) — {$col->branch_name}",
                'tax_type' => 'NONE',
                'tax_amount' => 0.0,
            ];

            // Credit: Accounts Receivable (1200)
            $journalEntries[] = [
                'journal_id' => "JRN-{$journalId}",
                'date' => $date,
                'source' => 'Collections',
                'reference' => $receiptRef,
                'contact' => $col->customer_name ?: 'Installment Customer',
                'account_code' => '1200',
                'account_name' => 'Accounts Receivable — Hire Purchase',
                'debit' => 0.0,
                'credit' => (float) $col->amount,
                'description' => "Credit customer balance on {$col->account_number}",
                'tax_type' => 'NONE',
                'tax_amount' => 0.0,
            ];
        }

        // 3. Operational Expenses (Using database-backed GL categories)
        $expensesQuery = DB::table('expenses as e')
            ->leftJoin('expense_categories as ec', 'ec.id', '=', 'e.expense_category_id')
            ->leftJoin('branches as b', 'b.id', '=', 'e.branch_id')
            ->where('e.status', 'approved')
            ->whereDate('e.expense_date', '>=', $startDate)
            ->whereDate('e.expense_date', '<=', $endDate);

        if ($branchId) {
            $expensesQuery->where('e.branch_id', $branchId);
        }

        $expenses = $expensesQuery->select(
            'e.id', 'e.reference', 'e.expense_date', 'e.amount', 'e.description', 'e.method', 'e.payee',
            'ec.name as category_name', 'ec.gl_code', 'b.name as branch_name'
        )->get();

        foreach ($expenses as $exp) {
            $journalId++;
            $date = $exp->expense_date;
            $glCode = $exp->gl_code ?: '6900'; // Fallback to 6900 Miscellaneous
            $creditAccount = in_array($exp->method, ['bank_transfer', 'cheque']) ? '1020' : '1010';
            $creditName = in_array($exp->method, ['bank_transfer', 'cheque']) ? 'Bank Current Account' : 'Cash in Hand (Till)';

            // Debit: Expense GL Account
            $journalEntries[] = [
                'journal_id' => "JRN-{$journalId}",
                'date' => $date,
                'source' => 'Expenses',
                'reference' => $exp->reference,
                'contact' => $exp->payee ?: 'Vendor / Beneficiary',
                'account_code' => $glCode,
                'account_name' => $exp->category_name ?: 'General Operating Expense',
                'debit' => (float) $exp->amount,
                'credit' => 0.0,
                'description' => "Expense: {$exp->description} ({$exp->branch_name})",
                'tax_type' => 'EXEMPT',
                'tax_amount' => 0.0,
            ];

            // Credit: Cash or Bank
            $journalEntries[] = [
                'journal_id' => "JRN-{$journalId}",
                'date' => $date,
                'source' => 'Expenses',
                'reference' => $exp->reference,
                'contact' => $exp->payee ?: 'Vendor / Beneficiary',
                'account_code' => $creditAccount,
                'account_name' => $creditName,
                'debit' => 0.0,
                'credit' => (float) $exp->amount,
                'description' => "Disbursement for {$exp->reference}",
                'tax_type' => 'EXEMPT',
                'tax_amount' => 0.0,
            ];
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
