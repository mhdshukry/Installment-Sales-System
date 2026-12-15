<?php

namespace App\Services;

use App\Http\Controllers\Api\AccountingIntegrationController;
use App\Models\User;
use App\Support\BranchAccess;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class LedgerService
{
    public const ALLOWED_TYPES = [
        'general',
        'trial-balance',
        'customers',
        'suppliers',
        'cash-bank',
        'inventory',
        'staff',
        'expenses',
    ];

    public const TITLES = [
        'general' => 'General Ledger',
        'trial-balance' => 'Trial Balance',
        'customers' => 'Customer & Receivable Ledger',
        'suppliers' => 'Supplier & Accounts Payable Ledger',
        'cash-bank' => 'Cash, Vault & Bank Book',
        'inventory' => 'Inventory Stock Valuation Ledger',
        'staff' => 'Staff Payroll, Advances & Wallet Ledger',
        'expenses' => 'Operating Expense Ledger',
    ];

    private const NORMAL_CREDIT_LEDGERS = ['suppliers'];

    public function meta(User $actor): array
    {
        $isSuper = $actor->hasRole('Super Administrator');
        $allowedBranchIds = $isSuper
            ? null
            : $actor->branches()->pluck('branches.id')->map(fn ($id) => (int) $id)->all();

        $branches = DB::table('branches')
            ->when($allowedBranchIds !== null, fn ($q) => $q->whereIn('id', $allowedBranchIds ?: [-1]))
            ->orderBy('name')
            ->get(['id', 'name', 'code', 'address', 'phone'])
            ->all();

        $customers = DB::table('customers')
            ->when($allowedBranchIds !== null, fn ($q) => $q->whereIn('branch_id', $allowedBranchIds ?: [-1]))
            ->orderBy('name')
            ->get(['id', 'code', 'name', 'phone', 'branch_id'])
            ->all();

        $suppliers = DB::table('suppliers')
            ->when($allowedBranchIds !== null, fn ($q) => $q->whereIn('branch_id', $allowedBranchIds ?: [-1]))
            ->orderBy('name')
            ->get(['id', 'name', 'phone'])
            ->all();

        $bankAccounts = DB::table('bank_accounts as ba')
            ->leftJoin('branches as b', 'b.id', '=', 'ba.branch_id')
            ->when($allowedBranchIds !== null, fn ($q) => $q->whereIn('ba.branch_id', $allowedBranchIds ?: [-1]))
            ->orderBy('ba.bank_name')
            ->get(['ba.id', 'ba.bank_name', 'ba.account_number', 'ba.branch', 'ba.account_type', 'ba.branch_id', 'b.name as branch_name'])
            ->all();

        $products = DB::table('products')
            ->where('active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'sku', 'cost_price'])
            ->all();

        $locations = DB::table('inventory_locations as il')
            ->leftJoin('branches as b', 'b.id', '=', 'il.branch_id')
            ->leftJoin('warehouses as w', 'w.id', '=', 'il.warehouse_id')
            ->when($allowedBranchIds !== null, fn ($q) => $q->whereIn('il.branch_id', $allowedBranchIds ?: [-1]))
            ->orderBy('il.name')
            ->get(['il.id', 'il.name', 'il.type', 'il.branch_id', 'il.warehouse_id', 'w.warehouse_type', 'b.name as branch_name'])
            ->map(function ($loc) {
                if ($loc->type === 'vehicle') {
                    $loc->facility_role = 'vehicle';
                } elseif (in_array($loc->warehouse_type, ['warehouse', 'central_hub'], true)) {
                    $loc->facility_role = 'warehouse';
                } elseif (in_array($loc->warehouse_type, ['showroom', 'branch_store'], true) || str_contains(strtolower((string) $loc->name), 'showroom')) {
                    $loc->facility_role = 'showroom';
                } else {
                    $loc->facility_role = 'warehouse';
                }

                return $loc;
            })
            ->all();

        $staff = DB::table('staff as s')
            ->leftJoin('branches as b', 'b.id', '=', 's.branch_id')
            ->when($allowedBranchIds !== null, fn ($q) => $q->whereIn('s.branch_id', $allowedBranchIds ?: [-1]))
            ->orderBy('s.name')
            ->get(['s.id', 's.code', 's.name', 's.designation', 's.branch_id', 'b.name as branch_name'])
            ->all();

        $expenseCategories = DB::table('expense_categories')
            ->orderBy('name')
            ->get(['id', 'name', 'code', 'gl_code', 'active'])
            ->all();

        $glSources = [
            'Sales',
            'Cost of Goods Sold',
            'Collections',
            'Purchases / GRN',
            'Supplier Payments',
            'Expenses',
            'Returns',
            'Treasury / Banking',
            'Bank Deposits',
            'Bank Withdrawals',
            'Bank Transfers',
            'Shift Variances',
            'Staff Wallets',
            'Pre-Orders',
            'Workshop Services',
            'Inventory Adjustments',
            'Inventory Transfers',
            'Fleet Maintenance',
            'Fixed Assets',
        ];

        return [
            'ledger_types' => array_map(
                fn (string $key) => ['id' => $key, 'label' => self::TITLES[$key]],
                self::ALLOWED_TYPES
            ),
            'branches' => $branches,
            'accounts' => AccountingIntegrationController::chartOfAccounts(),
            'sources' => $glSources,
            'facility_roles' => [
                ['id' => 'showroom', 'label' => 'Showroom'],
                ['id' => 'warehouse', 'label' => 'Warehouse'],
                ['id' => 'vehicle', 'label' => 'Mobile Vehicle'],
            ],
            'customers' => $customers,
            'suppliers' => $suppliers,
            'bank_accounts' => $bankAccounts,
            'products' => $products,
            'locations' => $locations,
            'staff' => $staff,
            'expense_categories' => $expenseCategories,
            'company_profile' => $this->companyBranding(),
        ];
    }

    public function companyBranding(): array
    {
        $company = DB::table('companies')->first();
        $settings = DB::table('system_settings')->pluck('value', 'key')->all();
        $branches = DB::table('branches')->where('active', true)->orderBy('id')->pluck('name')->all();

        $companyName = trim((string) ($company->name ?? ''));

        return [
            'company_display_name' => trim((string) ($settings['company_display_name'] ?? '')) ?: ($companyName !== '' ? strtoupper($companyName) : 'COMPANY ERP'),
            'company_legal_name' => trim((string) ($settings['company_legal_name'] ?? '')) ?: $companyName,
            'registration_number' => trim((string) ($settings['registration_number'] ?? ($settings['tax_registration_no'] ?? ($company->registration_number ?? '')))),
            'tax_number' => trim((string) ($settings['vat_tin_no'] ?? ($company->tax_number ?? ''))),
            'head_office_address' => trim((string) ($settings['head_office_address'] ?? ($company->address ?? ''))),
            'head_office_city' => trim((string) ($settings['head_office_city'] ?? '')),
            'official_hotline' => trim((string) ($settings['official_hotline'] ?? ($company->phone ?? ''))),
            'company_email' => trim((string) ($settings['company_email'] ?? ($company->email ?? ''))),
            'official_website' => trim((string) ($settings['official_website'] ?? '')),
            'company_logo' => trim((string) ($settings['company_logo'] ?? '')),
            'receipt_subtitle' => trim((string) ($settings['receipt_subtitle'] ?? '')),
            'receipt_footer_note' => trim((string) ($settings['receipt_footer_note'] ?? '')),
            'director_name' => trim((string) ($settings['director_name'] ?? '')),
            'accountant_name' => trim((string) ($settings['accountant_name'] ?? '')),
            'currency' => trim((string) ($company->currency ?? ($settings['currency'] ?? 'LKR'))) ?: 'LKR',
            'currency_symbol' => trim((string) ($settings['currency_symbol'] ?? 'Rs.')) ?: 'Rs.',
            'branches_summary' => implode(' • ', $branches),
        ];
    }

    public function generate(string $type, array $filters, User $actor): array
    {
        abort_unless(in_array($type, self::ALLOWED_TYPES, true), 404, 'Unknown ledger type.');

        $startDate = $this->sanitizeDate($filters['start_date'] ?? null, now()->startOfMonth()->toDateString());
        $endDate = $this->sanitizeDate($filters['end_date'] ?? null, now()->toDateString());
        if ($startDate > $endDate) {
            [$startDate, $endDate] = [$endDate, $startDate];
        }

        $branchScope = $this->resolveBranchScope(
            isset($filters['branch_id']) && $filters['branch_id'] !== '' ? (int) $filters['branch_id'] : null,
            $actor
        );

        $search = strtolower(trim((string) ($filters['search'] ?? '')));

        $payload = match ($type) {
            'general' => $this->buildGeneralLedger($startDate, $endDate, $branchScope, $filters, $search),
            'trial-balance' => $this->buildTrialBalance($startDate, $endDate, $branchScope, $filters, $search),
            'customers' => $this->buildCustomerLedger($startDate, $endDate, $branchScope, $filters, $search),
            'suppliers' => $this->buildSupplierLedger($startDate, $endDate, $branchScope, $filters, $search),
            'cash-bank' => $this->buildCashBankLedger($startDate, $endDate, $branchScope, $filters, $search),
            'inventory' => $this->buildInventoryLedger($startDate, $endDate, $branchScope, $filters, $search),
            'staff' => $this->buildStaffLedger($startDate, $endDate, $branchScope, $filters, $search),
            'expenses' => $this->buildExpenseLedger($startDate, $endDate, $branchScope, $filters, $search),
        };

        $branchLabel = 'All Branches';
        if ($branchScope['selected_id'] !== null) {
            $branchName = DB::table('branches')->where('id', $branchScope['selected_id'])->value('name');
            $branchLabel = $branchName ?: ('Branch #' . $branchScope['selected_id']);
        } elseif (!$branchScope['is_super']) {
            $branchLabel = 'Assigned Branches';
        }

        return [
            'type' => $type,
            'title' => self::TITLES[$type],
            'period' => [
                'start_date' => $startDate,
                'end_date' => $endDate,
            ],
            'branch' => [
                'id' => $branchScope['selected_id'],
                'name' => $branchLabel,
            ],
            'entity_label' => $payload['entity_label'],
            'summary' => $payload['summary'],
            'rows' => $payload['rows'],
            'company_profile' => $this->companyBranding(),
        ];
    }

    public function buildCsv(array $ledger): string
    {
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, "\xEF\xBB\xBF");

        $companyName = $ledger['company_profile']['company_display_name'] ?? 'COMPANY ERP';
        $currency = $ledger['company_profile']['currency'] ?? 'LKR';

        fputcsv($handle, [$companyName, $ledger['title']]);
        fputcsv($handle, [
            'Period',
            $ledger['period']['start_date'] . ' to ' . $ledger['period']['end_date'],
            'Branch',
            $ledger['branch']['name'],
            'Scope',
            $ledger['entity_label'],
            'Currency',
            $currency,
        ]);
        fputcsv($handle, []);

        $type = $ledger['type'];
        $summary = $ledger['summary'];

        if ($type === 'trial-balance') {
            fputcsv($handle, [
                'Account Code',
                'Account Name',
                'Account Type',
                'Opening Debit',
                'Opening Credit',
                'Period Debit',
                'Period Credit',
                'Closing Debit',
                'Closing Credit',
            ]);
            foreach ($ledger['rows'] as $row) {
                fputcsv($handle, [
                    $row['account_code'],
                    $row['account_name'],
                    $row['account_type'],
                    $this->fmtCsv($row['opening_debit']),
                    $this->fmtCsv($row['opening_credit']),
                    $this->fmtCsv($row['period_debit']),
                    $this->fmtCsv($row['period_credit']),
                    $this->fmtCsv($row['closing_debit']),
                    $this->fmtCsv($row['closing_credit']),
                ]);
            }
            fputcsv($handle, [
                'TOTAL',
                '',
                $summary['balanced'] ? 'BALANCED' : 'OUT OF BALANCE',
                $this->fmtCsv($summary['total_opening_debit'] ?? 0),
                $this->fmtCsv($summary['total_opening_credit'] ?? 0),
                $this->fmtCsv($summary['total_debit']),
                $this->fmtCsv($summary['total_credit']),
                $this->fmtCsv($summary['total_closing_debit'] ?? 0),
                $this->fmtCsv($summary['total_closing_credit'] ?? 0),
            ]);
        } elseif ($type === 'inventory') {
            fputcsv($handle, [
                'Date',
                'Voucher / Ref',
                'Movement Type',
                'Product',
                'SKU',
                'Location',
                'Qty In',
                'Qty Out',
                'Running Qty',
                'Unit Cost',
                'Debit (Inward Value)',
                'Credit (Outward Value)',
                'Running Valuation',
                'Side',
            ]);
            fputcsv($handle, [
                $ledger['period']['start_date'],
                'OPENING',
                'Balance b/d',
                $ledger['entity_label'],
                '',
                '',
                '',
                '',
                number_format((float) ($summary['opening_qty'] ?? 0), 3, '.', ''),
                '',
                '',
                '',
                $this->fmtCsv($summary['opening_balance']),
                $summary['opening_side'],
            ]);
            foreach ($ledger['rows'] as $row) {
                fputcsv($handle, [
                    $row['date'],
                    $row['reference'],
                    $row['source'],
                    $row['entity'],
                    $row['sku'] ?? '',
                    $row['counterparty'],
                    $row['qty_in'] > 0 ? number_format((float) $row['qty_in'], 3, '.', '') : '0.000',
                    $row['qty_out'] > 0 ? number_format((float) $row['qty_out'], 3, '.', '') : '0.000',
                    number_format((float) $row['running_qty'], 3, '.', ''),
                    $this->fmtCsv($row['unit_cost'] ?? 0),
                    $this->fmtCsv($row['debit']),
                    $this->fmtCsv($row['credit']),
                    $this->fmtCsv($row['running_balance']),
                    $row['balance_side'],
                ]);
            }
            fputcsv($handle, [
                $ledger['period']['end_date'],
                'CLOSING',
                'Balance c/d',
                $ledger['entity_label'],
                '',
                '',
                number_format((float) ($summary['total_qty_in'] ?? 0), 3, '.', ''),
                number_format((float) ($summary['total_qty_out'] ?? 0), 3, '.', ''),
                number_format((float) ($summary['closing_qty'] ?? 0), 3, '.', ''),
                '',
                $this->fmtCsv($summary['total_debit']),
                $this->fmtCsv($summary['total_credit']),
                $this->fmtCsv($summary['closing_balance']),
                $summary['closing_side'],
            ]);
        } else {
            fputcsv($handle, [
                'Date',
                'Voucher / Ref',
                'Source / Type',
                'Account / Party',
                'Branch / Counterparty',
                'Description',
                'Debit',
                'Credit',
                'Running Balance',
                'Side',
            ]);
            fputcsv($handle, [
                $ledger['period']['start_date'],
                'OPENING',
                'Balance b/d',
                $ledger['entity_label'],
                $ledger['branch']['name'],
                'Opening balance brought forward prior to period start',
                '0.00',
                '0.00',
                $this->fmtCsv($summary['opening_balance']),
                $summary['opening_side'],
            ]);
            foreach ($ledger['rows'] as $row) {
                fputcsv($handle, [
                    $row['date'],
                    $row['reference'],
                    $row['source'],
                    $row['entity'],
                    $row['counterparty'],
                    $row['description'],
                    $this->fmtCsv($row['debit']),
                    $this->fmtCsv($row['credit']),
                    $this->fmtCsv($row['running_balance']),
                    $row['balance_side'],
                ]);
            }
            fputcsv($handle, [
                $ledger['period']['end_date'],
                'CLOSING',
                'Balance c/d',
                $ledger['entity_label'],
                $ledger['branch']['name'],
                'Period totals & closing balance carried down',
                $this->fmtCsv($summary['total_debit']),
                $this->fmtCsv($summary['total_credit']),
                $this->fmtCsv($summary['closing_balance']),
                $summary['closing_side'],
            ]);
        }

        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);

        return $csv ?: '';
    }

    // ------------------------------------------------------------------
    // 1. General Ledger
    // ------------------------------------------------------------------
    private function buildGeneralLedger(string $startDate, string $endDate, array $branchScope, array $filters, string $search): array
    {
        $accountCode = trim((string) ($filters['account_code'] ?? ''));
        $sourceFilter = trim((string) ($filters['source'] ?? ''));

        $preEnd = $this->prePeriodEnd($startDate);
        $openingCents = 0;

        if ($preEnd !== null) {
            $preEntries = $this->collectJournalEntriesForBranches('1970-01-01', $preEnd, $branchScope);
            foreach ($preEntries as $e) {
                if ($accountCode !== '' && (string) $e['account_code'] !== $accountCode) {
                    continue;
                }
                if ($sourceFilter !== '' && strcasecmp((string) $e['source'], $sourceFilter) !== 0) {
                    continue;
                }
                $openingCents += $this->toCents($e['debit']) - $this->toCents($e['credit']);
            }
        }

        $entries = $this->collectJournalEntriesForBranches($startDate, $endDate, $branchScope);
        $rawRows = [];
        foreach ($entries as $idx => $e) {
            if ($accountCode !== '' && (string) $e['account_code'] !== $accountCode) {
                continue;
            }
            if ($sourceFilter !== '' && strcasecmp((string) $e['source'], $sourceFilter) !== 0) {
                continue;
            }

            $rawRows[] = [
                'id' => 'gl-' . $idx . '-' . ($e['journal_id'] ?? $idx),
                'date' => (string) $e['date'],
                'reference' => (string) ($e['reference'] ?: $e['journal_id']),
                'journal_id' => (string) ($e['journal_id'] ?? ''),
                'source' => (string) $e['source'],
                'entity' => $e['account_code'] . ' — ' . $e['account_name'],
                'account_code' => (string) $e['account_code'],
                'account_name' => (string) $e['account_name'],
                'counterparty' => (string) ($e['contact'] ?: 'System'),
                'description' => (string) $e['description'],
                'debit_cents' => $this->toCents($e['debit']),
                'credit_cents' => $this->toCents($e['credit']),
                'sort_order' => $this->toCents($e['debit']) > 0 ? 0 : 1,
            ];
        }

        $rawRows = $this->filterBySearch($rawRows, $search, ['reference', 'source', 'entity', 'counterparty', 'description']);

        usort($rawRows, static function (array $a, array $b): int {
            return [$a['date'], $a['journal_id'], $a['sort_order'], $a['id']]
                <=> [$b['date'], $b['journal_id'], $b['sort_order'], $b['id']];
        });

        $entityLabel = 'All GL Accounts';
        if ($accountCode !== '') {
            $coaMap = collect(AccountingIntegrationController::chartOfAccounts())->keyBy('code');
            $accName = $coaMap->get($accountCode)['name'] ?? ($rawRows[0]['account_name'] ?? 'GL Account');
            $entityLabel = "{$accountCode} — {$accName}";
        }

        return [
            'entity_label' => $entityLabel,
            ...$this->finalizeRunningLedger($rawRows, $openingCents, 'Dr'),
        ];
    }

    // ------------------------------------------------------------------
    // 2. Trial Balance
    // ------------------------------------------------------------------
    private function buildTrialBalance(string $startDate, string $endDate, array $branchScope, array $filters, string $search): array
    {
        $hideZero = filter_var($filters['hide_zero'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $preEnd = $this->prePeriodEnd($startDate);

        $accounts = [];
        foreach (AccountingIntegrationController::chartOfAccounts() as $acc) {
            if ($acc['code'] === '6100–6900') {
                continue;
            }
            $accounts[(string) $acc['code']] = [
                'account_code' => (string) $acc['code'],
                'account_name' => (string) $acc['name'],
                'account_type' => (string) $acc['type'],
                'opening_cents' => 0,
                'period_debit_cents' => 0,
                'period_credit_cents' => 0,
            ];
        }

        $ensureAccount = static function (string $code, string $name) use (&$accounts): void {
            if (!isset($accounts[$code])) {
                $accounts[$code] = [
                    'account_code' => $code,
                    'account_name' => $name,
                    'account_type' => str_starts_with($code, '6') ? 'Operating Expense' : 'General Ledger Account',
                    'opening_cents' => 0,
                    'period_debit_cents' => 0,
                    'period_credit_cents' => 0,
                ];
            }
        };

        if ($preEnd !== null) {
            foreach ($this->collectJournalEntriesForBranches('1970-01-01', $preEnd, $branchScope) as $e) {
                $code = (string) $e['account_code'];
                $ensureAccount($code, (string) $e['account_name']);
                $accounts[$code]['opening_cents'] += $this->toCents($e['debit']) - $this->toCents($e['credit']);
            }
        }

        foreach ($this->collectJournalEntriesForBranches($startDate, $endDate, $branchScope) as $e) {
            $code = (string) $e['account_code'];
            $ensureAccount($code, (string) $e['account_name']);
            $accounts[$code]['period_debit_cents'] += $this->toCents($e['debit']);
            $accounts[$code]['period_credit_cents'] += $this->toCents($e['credit']);
        }

        ksort($accounts, SORT_NATURAL);

        $rows = [];
        $totOpenDr = 0;
        $totOpenCr = 0;
        $totPerDr = 0;
        $totPerCr = 0;
        $totCloseDr = 0;
        $totCloseCr = 0;

        foreach ($accounts as $acc) {
            if ($search !== '') {
                $hay = strtolower($acc['account_code'] . ' ' . $acc['account_name'] . ' ' . $acc['account_type']);
                if (!str_contains($hay, $search)) {
                    continue;
                }
            }

            $openDr = $acc['opening_cents'] > 0 ? $acc['opening_cents'] : 0;
            $openCr = $acc['opening_cents'] < 0 ? abs($acc['opening_cents']) : 0;
            $perDr = $acc['period_debit_cents'];
            $perCr = $acc['period_credit_cents'];
            $closingNet = $acc['opening_cents'] + $perDr - $perCr;
            $closeDr = $closingNet > 0 ? $closingNet : 0;
            $closeCr = $closingNet < 0 ? abs($closingNet) : 0;

            if ($hideZero && $openDr === 0 && $openCr === 0 && $perDr === 0 && $perCr === 0 && $closeDr === 0 && $closeCr === 0) {
                continue;
            }

            $totOpenDr += $openDr;
            $totOpenCr += $openCr;
            $totPerDr += $perDr;
            $totPerCr += $perCr;
            $totCloseDr += $closeDr;
            $totCloseCr += $closeCr;

            $rows[] = [
                'id' => 'tb-' . $acc['account_code'],
                'account_code' => $acc['account_code'],
                'account_name' => $acc['account_name'],
                'account_type' => $acc['account_type'],
                'opening_debit' => $this->fromCents($openDr),
                'opening_credit' => $this->fromCents($openCr),
                'period_debit' => $this->fromCents($perDr),
                'period_credit' => $this->fromCents($perCr),
                'closing_debit' => $this->fromCents($closeDr),
                'closing_credit' => $this->fromCents($closeCr),
            ];
        }

        $periodBalanced = $totPerDr === $totPerCr;
        $closingBalanced = $totCloseDr === $totCloseCr;
        $varianceCents = ($totCloseDr - $totCloseCr);

        return [
            'entity_label' => 'Chart of Accounts Trial Balance',
            'summary' => [
                'opening_balance' => $this->fromCents(abs($totOpenDr - $totOpenCr)),
                'opening_side' => $totOpenDr >= $totOpenCr ? 'Dr' : 'Cr',
                'total_opening_debit' => $this->fromCents($totOpenDr),
                'total_opening_credit' => $this->fromCents($totOpenCr),
                'total_debit' => $this->fromCents($totPerDr),
                'total_credit' => $this->fromCents($totPerCr),
                'total_closing_debit' => $this->fromCents($totCloseDr),
                'total_closing_credit' => $this->fromCents($totCloseCr),
                'closing_balance' => $this->fromCents($totCloseDr),
                'closing_side' => $totCloseDr >= $totCloseCr ? 'Dr' : 'Cr',
                'balanced' => $periodBalanced && $closingBalanced,
                'variance' => $this->fromCents(abs($varianceCents)),
                'row_count' => count($rows),
            ],
            'rows' => $rows,
        ];
    }

    // ------------------------------------------------------------------
    // 3. Customer & Receivable Sub-Ledger
    // ------------------------------------------------------------------
    private function buildCustomerLedger(string $startDate, string $endDate, array $branchScope, array $filters, string $search): array
    {
        $customerId = isset($filters['customer_id']) && $filters['customer_id'] !== '' ? (int) $filters['customer_id'] : null;

        $allEvents = $this->fetchCustomerEvents($branchScope, $customerId, $endDate);
        $openingCents = 0;
        $rawRows = [];

        foreach ($allEvents as $idx => $ev) {
            if ($ev['date'] < $startDate) {
                $openingCents += $ev['debit_cents'] - $ev['credit_cents'];
                continue;
            }
            $rawRows[] = $ev + ['id' => 'cust-' . $idx];
        }

        $rawRows = $this->filterBySearch($rawRows, $search, ['reference', 'source', 'entity', 'counterparty', 'description']);
        usort($rawRows, static fn (array $a, array $b): int => [$a['date'], $a['sort_ts'], $a['id']] <=> [$b['date'], $b['sort_ts'], $b['id']]);

        $entityLabel = 'All Registered & Installment Customers';
        if ($customerId !== null) {
            $c = DB::table('customers')
                ->where('id', $customerId)
                ->when($branchScope['ids'] !== null, fn ($q) => $q->whereIn('branch_id', $branchScope['ids'] ?: [-1]))
                ->first(['name', 'phone']);
            abort_if(! $c, 404, 'Customer not found or branch access denied.');
            $entityLabel = $c->name . ($c->phone ? " ({$c->phone})" : '');
        }

        return [
            'entity_label' => $entityLabel,
            ...$this->finalizeRunningLedger($rawRows, $openingCents, 'Dr'),
        ];
    }

    private function fetchCustomerEvents(array $branchScope, ?int $customerId, string $endDate): array
    {
        $events = [];

        // A. Authoritative Hire-Purchase Receivable Ledger entries
        $hpRows = DB::table('receivable_ledger as rl')
            ->join('installment_accounts as ia', 'ia.id', '=', 'rl.installment_account_id')
            ->leftJoin('customers as c', 'c.id', '=', 'ia.customer_id')
            ->leftJoin('branches as b', 'b.id', '=', 'ia.branch_id')
            ->leftJoin('installment_payments as ip', 'ip.id', '=', 'rl.installment_payment_id')
            ->whereDate('rl.created_at', '<=', $endDate)
            ->when($customerId !== null, fn ($q) => $q->where('ia.customer_id', $customerId))
            ->when($branchScope['ids'] !== null, fn ($q) => $q->whereIn('ia.branch_id', $branchScope['ids'] ?: [-1]))
            ->select(
                'rl.id', 'rl.debit', 'rl.credit', 'rl.type', 'rl.created_at',
                DB::raw('COALESCE(ia.document_number, ia.reference) as account_ref'),
                'c.name as customer_name',
                'b.name as branch_name',
                'ip.document_number as pay_doc',
                'ip.receipt as pay_receipt',
                'ip.method as pay_method'
            )
            ->get();

        foreach ($hpRows as $r) {
            $ref = match ($r->type) {
                'collection' => $r->pay_doc ?: $r->pay_receipt ?: $r->account_ref,
                'reversal' => 'REV-' . ($r->pay_doc ?: $r->pay_receipt ?: $r->account_ref),
                default => $r->account_ref,
            };
            $desc = match ($r->type) {
                'origination' => "Installment Contract Origination ({$r->account_ref})",
                'collection' => "Installment Collection ({$r->pay_method}) on {$r->account_ref}",
                'reversal' => "Payment Reversal on {$r->account_ref}",
                'return' => "Sales Return Receivable Credit on {$r->account_ref}",
                default => ucfirst((string) $r->type) . " Adjustment on {$r->account_ref}",
            };

            $events[] = [
                'date' => substr((string) $r->created_at, 0, 10),
                'sort_ts' => (string) $r->created_at,
                'reference' => (string) $ref,
                'source' => 'HP ' . ucfirst((string) $r->type),
                'entity' => (string) ($r->customer_name ?: 'Customer'),
                'counterparty' => (string) ($r->branch_name ?: 'Branch'),
                'description' => $desc,
                'debit_cents' => $this->toCents($r->debit),
                'credit_cents' => $this->toCents($r->credit),
            ];
        }

        // B. Direct POS / Cash / Credit Invoices for customers WITHOUT installment contract
        $posSales = DB::table('sales as s')
            ->leftJoin('customers as c', 'c.id', '=', 's.customer_id')
            ->leftJoin('branches as b', 'b.id', '=', 's.branch_id')
            ->leftJoin('installment_accounts as ia', 'ia.sale_id', '=', 's.id')
            ->whereNull('ia.id')
            ->whereNotNull('s.customer_id')
            ->where('s.status', 'posted')
            ->whereDate('s.created_at', '<=', $endDate)
            ->when($customerId !== null, fn ($q) => $q->where('s.customer_id', $customerId))
            ->when($branchScope['ids'] !== null, fn ($q) => $q->whereIn('s.branch_id', $branchScope['ids'] ?: [-1]))
            ->select(
                's.id', 's.reference', 's.document_number', 's.total', 's.created_at',
                'c.name as customer_name', 'b.name as branch_name'
            )
            ->get();

        $posPayments = $posSales->isNotEmpty()
            ? DB::table('sale_payments')->whereIn('sale_id', $posSales->pluck('id'))->get()->groupBy('sale_id')
            : collect();

        foreach ($posSales as $sale) {
            $ref = (string) ($sale->document_number ?: $sale->reference);
            $date = substr((string) $sale->created_at, 0, 10);
            $events[] = [
                'date' => $date,
                'sort_ts' => (string) $sale->created_at . '-1',
                'reference' => $ref,
                'source' => 'POS Invoice',
                'entity' => (string) ($sale->customer_name ?: 'Customer'),
                'counterparty' => (string) ($sale->branch_name ?: 'Branch'),
                'description' => "Retail / Wholesale Invoice {$ref}",
                'debit_cents' => $this->toCents($sale->total),
                'credit_cents' => 0,
            ];

            foreach ($posPayments->get($sale->id, collect()) as $pay) {
                $amtCents = $this->toCents($pay->amount);
                if ($amtCents <= 0) {
                    continue;
                }
                $events[] = [
                    'date' => $date,
                    'sort_ts' => (string) $sale->created_at . '-2',
                    'reference' => $ref,
                    'source' => 'POS Receipt',
                    'entity' => (string) ($sale->customer_name ?: 'Customer'),
                    'counterparty' => (string) ($sale->branch_name ?: 'Branch'),
                    'description' => "Payment Received ({$pay->method}) for {$ref}",
                    'debit_cents' => 0,
                    'credit_cents' => $amtCents,
                ];
            }
        }

        // C. Approved Returns on Non-Installment Customer Sales
        $posReturns = DB::table('sale_returns as sr')
            ->join('sales as s', 's.id', '=', 'sr.sale_id')
            ->leftJoin('installment_accounts as ia', 'ia.sale_id', '=', 's.id')
            ->leftJoin('customers as c', 'c.id', '=', 's.customer_id')
            ->leftJoin('branches as b', 'b.id', '=', 'sr.branch_id')
            ->whereNull('ia.id')
            ->whereNotNull('s.customer_id')
            ->where('sr.status', 'approved')
            ->whereDate('sr.created_at', '<=', $endDate)
            ->when($customerId !== null, fn ($q) => $q->where('s.customer_id', $customerId))
            ->when($branchScope['ids'] !== null, fn ($q) => $q->whereIn('sr.branch_id', $branchScope['ids'] ?: [-1]))
            ->select('sr.id', 'sr.refund_total', 'sr.refund_method', 'sr.created_at', 's.document_number', 's.reference as sale_ref', 'c.name as customer_name', 'b.name as branch_name')
            ->get();

        foreach ($posReturns as $ret) {
            $ref = 'RET-' . str_pad((string) $ret->id, 4, '0', STR_PAD_LEFT);
            $events[] = [
                'date' => substr((string) $ret->created_at, 0, 10),
                'sort_ts' => (string) $ret->created_at . '-3',
                'reference' => $ref,
                'source' => 'Sales Return',
                'entity' => (string) ($ret->customer_name ?: 'Customer'),
                'counterparty' => (string) ($ret->branch_name ?: 'Branch'),
                'description' => "Credit Note / Return against " . ($ret->document_number ?: $ret->sale_ref) . " ({$ret->refund_method})",
                'debit_cents' => 0,
                'credit_cents' => $this->toCents($ret->refund_total),
            ];
        }

        return $events;
    }

    // ------------------------------------------------------------------
    // 4. Supplier & Accounts Payable Sub-Ledger
    // ------------------------------------------------------------------
    private function buildSupplierLedger(string $startDate, string $endDate, array $branchScope, array $filters, string $search): array
    {
        $supplierId = isset($filters['supplier_id']) && $filters['supplier_id'] !== '' ? (int) $filters['supplier_id'] : null;

        $events = [];

        // A. Partial / Full GRN Receipts (Credit Payable)
        $hasGrnTable = Schema::hasTable('purchase_receipts');
        $grns = $hasGrnTable
            ? DB::table('purchase_receipts as pr')
                ->join('purchases as pur', 'pur.id', '=', 'pr.purchase_id')
                ->leftJoin('suppliers as sup', 'sup.id', '=', 'pur.supplier_id')
                ->leftJoin('branches as b', 'b.id', '=', 'pr.branch_id')
                ->leftJoin('warehouses as w', 'w.id', '=', 'pr.warehouse_id')
                ->whereDate('pr.received_at', '<=', $endDate)
                ->when($supplierId !== null, fn ($q) => $q->where('pur.supplier_id', $supplierId))
                ->when($branchScope['ids'] !== null, fn ($q) => $q->whereIn('pr.branch_id', $branchScope['ids'] ?: [-1]))
                ->select(
                    'pr.id', 'pr.purchase_id', 'pr.grn_number', 'pr.supplier_invoice', 'pr.total_received_value', 'pr.received_at',
                    'pur.document_number as po_number', 'sup.name as supplier_name', 'b.name as branch_name', 'w.name as warehouse_name'
                )
                ->get()
            : collect();

        foreach ($grns as $grn) {
            $ref = (string) ($grn->grn_number ?: $grn->supplier_invoice ?: ('GRN-' . $grn->id));
            $facilityLabel = trim((string) ($grn->warehouse_name ?: ''));
            $branchCounterparty = trim((string) ($grn->branch_name ?: 'Branch')) . ($facilityLabel !== '' ? " ({$facilityLabel})" : '');
            $events[] = [
                'date' => substr((string) $grn->received_at, 0, 10),
                'sort_ts' => (string) $grn->received_at . '-1',
                'reference' => $ref,
                'source' => 'GRN / Purchase Bill',
                'entity' => (string) ($grn->supplier_name ?: 'Trade Supplier'),
                'counterparty' => $branchCounterparty,
                'description' => "Goods Received into " . ($facilityLabel !== '' ? $facilityLabel : 'Showroom') . " ({$ref}, PO " . ($grn->po_number ?: $grn->purchase_id) . ")" . ($grn->supplier_invoice ? " [Inv {$grn->supplier_invoice}]" : ''),
                'debit_cents' => 0,
                'credit_cents' => $this->toCents($grn->total_received_value),
            ];
        }

        // B. Legacy Received POs without purchase_receipts rows
        $legacyPur = DB::table('purchases as pur')
            ->leftJoin('suppliers as sup', 'sup.id', '=', 'pur.supplier_id')
            ->leftJoin('branches as b', 'b.id', '=', 'pur.branch_id')
            ->where('pur.status', 'received')
            ->when($hasGrnTable, function ($q) {
                $q->whereNotExists(function ($sub) {
                    $sub->select(DB::raw(1))->from('purchase_receipts')->whereColumn('purchase_receipts.purchase_id', 'pur.id');
                });
            })
            ->whereDate('pur.updated_at', '<=', $endDate)
            ->when($supplierId !== null, fn ($q) => $q->where('pur.supplier_id', $supplierId))
            ->when($branchScope['ids'] !== null, fn ($q) => $q->whereIn('pur.branch_id', $branchScope['ids'] ?: [-1]))
            ->select('pur.id', 'pur.document_number', 'pur.reference', 'pur.supplier_invoice', 'pur.total', 'pur.updated_at', 'sup.name as supplier_name', 'b.name as branch_name')
            ->get();

        foreach ($legacyPur as $pur) {
            $ref = (string) ($pur->supplier_invoice ?: $pur->document_number ?: ('PO-' . $pur->id));
            $events[] = [
                'date' => substr((string) $pur->updated_at, 0, 10),
                'sort_ts' => (string) $pur->updated_at . '-1',
                'reference' => $ref,
                'source' => 'Purchase Receipt',
                'entity' => (string) ($pur->supplier_name ?: 'Trade Supplier'),
                'counterparty' => (string) ($pur->branch_name ?: 'Branch'),
                'description' => "Inventory Received ({$ref})",
                'debit_cents' => 0,
                'credit_cents' => $this->toCents($pur->total),
            ];
        }

        // C. Approved Supplier Payments (Debit Payable)
        $payments = DB::table('supplier_payments as sp')
            ->join('purchases as pur', 'pur.id', '=', 'sp.purchase_id')
            ->leftJoin('suppliers as sup', 'sup.id', '=', 'pur.supplier_id')
            ->leftJoin('branches as b', 'b.id', '=', 'pur.branch_id')
            ->where('sp.status', 'approved')
            ->whereDate('sp.created_at', '<=', $endDate)
            ->when($supplierId !== null, fn ($q) => $q->where('pur.supplier_id', $supplierId))
            ->when($branchScope['ids'] !== null, fn ($q) => $q->whereIn('pur.branch_id', $branchScope['ids'] ?: [-1]))
            ->select('sp.id', 'sp.receipt', 'sp.amount', 'sp.method', 'sp.created_at', 'pur.document_number as po_number', 'sup.name as supplier_name', 'b.name as branch_name')
            ->get();

        foreach ($payments as $sp) {
            $ref = (string) ($sp->receipt ?: ('SPAY-' . $sp->id));
            $events[] = [
                'date' => substr((string) $sp->created_at, 0, 10),
                'sort_ts' => (string) $sp->created_at . '-2',
                'reference' => $ref,
                'source' => 'Supplier Payment',
                'entity' => (string) ($sp->supplier_name ?: 'Trade Supplier'),
                'counterparty' => (string) ($sp->branch_name ?: 'Branch'),
                'description' => "Payment ({$sp->method}) against PO " . ($sp->po_number ?: $sp->id),
                'debit_cents' => $this->toCents($sp->amount),
                'credit_cents' => 0,
            ];
        }

        $openingCents = 0;
        $rawRows = [];
        foreach ($events as $idx => $ev) {
            if ($ev['date'] < $startDate) {
                $openingCents += $ev['debit_cents'] - $ev['credit_cents'];
                continue;
            }
            $rawRows[] = $ev + ['id' => 'sup-' . $idx];
        }

        $rawRows = $this->filterBySearch($rawRows, $search, ['reference', 'source', 'entity', 'counterparty', 'description']);
        usort($rawRows, static fn (array $a, array $b): int => [$a['date'], $a['sort_ts'], $a['id']] <=> [$b['date'], $b['sort_ts'], $b['id']]);

        $entityLabel = 'All Trade Suppliers';
        if ($supplierId !== null) {
            $supName = DB::table('suppliers')
                ->where('id', $supplierId)
                ->when($branchScope['ids'] !== null, fn ($q) => $q->whereIn('branch_id', $branchScope['ids'] ?: [-1]))
                ->value('name');
            abort_if(! $supName, 404, 'Supplier not found or branch access denied.');
            $entityLabel = $supName;
        }

        return [
            'entity_label' => $entityLabel,
            ...$this->finalizeRunningLedger($rawRows, $openingCents, 'Cr'),
        ];
    }

    // ------------------------------------------------------------------
    // 5. Cash, Vault & Bank Book
    // ------------------------------------------------------------------
    private function buildCashBankLedger(string $startDate, string $endDate, array $branchScope, array $filters, string $search): array
    {
        $scope = trim((string) ($filters['account_scope'] ?? 'all')) ?: 'all';

        // Dedicated individual Bank Account Passbook mode: "bank:<id>"
        if (str_starts_with($scope, 'bank:')) {
            $bankId = (int) substr($scope, 5);
            $bank = DB::table('bank_accounts as ba')
                ->leftJoin('branches as b', 'b.id', '=', 'ba.branch_id')
                ->where('ba.id', $bankId)
                ->when($branchScope['ids'] !== null, fn ($q) => $q->whereIn('ba.branch_id', $branchScope['ids'] ?: [-1]))
                ->select('ba.*', 'b.name as branch_name')
                ->first();

            abort_if(!$bank, 404, 'Bank account not found or branch access denied.');

            $txns = DB::table('bank_transactions')
                ->where('bank_account_id', $bankId)
                ->whereDate('created_at', '<=', $endDate)
                ->orderBy('created_at')
                ->orderBy('id')
                ->get();

            $openingCents = 0;
            $rawRows = [];
            foreach ($txns as $tx) {
                $date = substr((string) $tx->created_at, 0, 10);
                $amtCents = $this->toCents($tx->amount);
                $isInflow = in_array(strtolower((string) $tx->type), ['opening_balance', 'deposit', 'transfer_in', 'collection', 'interest_income'], true);
                $dr = $isInflow ? $amtCents : 0;
                $cr = $isInflow ? 0 : $amtCents;

                if ($date < $startDate) {
                    $openingCents += $dr - $cr;
                    continue;
                }

                $rawRows[] = [
                    'id' => 'bnk-' . $tx->id,
                    'date' => $date,
                    'reference' => (string) ($tx->reference ?: ('BNK-' . $tx->id)),
                    'source' => ucwords(str_replace('_', ' ', (string) $tx->type)),
                    'entity' => "{$bank->bank_name} ({$bank->account_number})",
                    'counterparty' => (string) ($bank->branch_name ?: $bank->branch),
                    'description' => (string) ($tx->description ?: ucfirst((string) $tx->type)),
                    'debit_cents' => $dr,
                    'credit_cents' => $cr,
                ];
            }

            $rawRows = $this->filterBySearch($rawRows, $search, ['reference', 'source', 'entity', 'counterparty', 'description']);

            return [
                'entity_label' => "{$bank->bank_name} — {$bank->account_number}",
                ...$this->finalizeRunningLedger($rawRows, $openingCents, 'Dr'),
            ];
        }

        // Otherwise query GL cash/bank/card/clearing accounts
        $targetCodes = match ($scope) {
            'cash_till' => ['1010', '1015'],
            'bank_all' => ['1020', '1025'],
            'card' => ['1030'],
            'field_transit' => ['1050'],
            default => ['1010', '1015', '1020', '1025', '1030', '1050'],
        };

        $entityLabel = match ($scope) {
            'cash_till' => 'Cash on Hand (Showroom Tills & Vault)',
            'bank_all' => 'All Bank Accounts (GL 1020 / 1025)',
            'card' => 'Credit Card Clearing (GL 1030)',
            'field_transit' => 'Field In-Transit Cash Clearing (GL 1050)',
            default => 'All Cash, Vault, Card & Bank Accounts',
        };

        $preEnd = $this->prePeriodEnd($startDate);
        $openingCents = 0;
        if ($preEnd !== null) {
            foreach ($this->collectJournalEntriesForBranches('1970-01-01', $preEnd, $branchScope) as $e) {
                if (in_array((string) $e['account_code'], $targetCodes, true)) {
                    $openingCents += $this->toCents($e['debit']) - $this->toCents($e['credit']);
                }
            }
        }

        $rawRows = [];
        foreach ($this->collectJournalEntriesForBranches($startDate, $endDate, $branchScope) as $idx => $e) {
            if (!in_array((string) $e['account_code'], $targetCodes, true)) {
                continue;
            }
            $rawRows[] = [
                'id' => 'cb-' . $idx . '-' . ($e['journal_id'] ?? $idx),
                'seq' => $idx,
                'date' => (string) $e['date'],
                'reference' => (string) ($e['reference'] ?: $e['journal_id']),
                'source' => (string) $e['source'],
                'entity' => $e['account_code'] . ' — ' . $e['account_name'],
                'counterparty' => (string) ($e['contact'] ?: 'Treasury'),
                'description' => (string) $e['description'],
                'debit_cents' => $this->toCents($e['debit']),
                'credit_cents' => $this->toCents($e['credit']),
            ];
        }

        $rawRows = $this->filterBySearch($rawRows, $search, ['reference', 'source', 'entity', 'counterparty', 'description']);
        usort($rawRows, static fn (array $a, array $b): int => [$a['date'], $a['seq']] <=> [$b['date'], $b['seq']]);

        return [
            'entity_label' => $entityLabel,
            ...$this->finalizeRunningLedger($rawRows, $openingCents, 'Dr'),
        ];
    }

    // ------------------------------------------------------------------
    // 6. Inventory Stock Valuation Ledger
    // ------------------------------------------------------------------
    private function buildInventoryLedger(string $startDate, string $endDate, array $branchScope, array $filters, string $search): array
    {
        $productId = isset($filters['product_id']) && $filters['product_id'] !== '' ? (int) $filters['product_id'] : null;
        $locationId = isset($filters['location_id']) && $filters['location_id'] !== '' ? (int) $filters['location_id'] : null;
        $movementType = trim((string) ($filters['movement_type'] ?? ''));
        $facilityRoleFilter = trim((string) ($filters['facility_role'] ?? ''));

        $movements = DB::table('stock_movements as sm')
            ->join('products as p', 'p.id', '=', 'sm.product_id')
            ->join('inventory_locations as il', 'il.id', '=', 'sm.inventory_location_id')
            ->leftJoin('warehouses as w', 'w.id', '=', 'il.warehouse_id')
            ->leftJoin('branches as b', 'b.id', '=', 'il.branch_id')
            ->leftJoin('users as u', 'u.id', '=', 'sm.actor_id')
            ->whereDate('sm.created_at', '<=', $endDate)
            ->when($productId !== null, fn ($q) => $q->where('sm.product_id', $productId))
            ->when($locationId !== null, fn ($q) => $q->where('sm.inventory_location_id', $locationId))
            ->when($movementType !== '', fn ($q) => $q->where('sm.type', $movementType))
            ->when($branchScope['ids'] !== null, fn ($q) => $q->whereIn('il.branch_id', $branchScope['ids'] ?: [-1]))
            ->select(
                'sm.id', 'sm.reference', 'sm.quantity', 'sm.unit_cost', 'sm.type', 'sm.reason', 'sm.created_at',
                'p.name as product_name', 'p.sku', 'p.cost_price as product_cost',
                'il.name as location_name', 'il.type as location_type', 'il.branch_id', 'w.warehouse_type',
                'b.name as branch_name', 'u.name as actor_name'
            )
            ->orderBy('sm.created_at')
            ->orderBy('sm.id')
            ->get();

        $showroomBranchIds = DB::table('warehouses')
            ->whereIn('warehouse_type', ['showroom', 'branch_store'])
            ->pluck('branch_id')
            ->flip()
            ->all();

        $resolveRole = static function ($row) use ($showroomBranchIds): string {
            if ($row->location_type === 'vehicle') {
                return 'vehicle';
            }
            if (in_array($row->warehouse_type, ['warehouse', 'central_hub'], true)) {
                return 'warehouse';
            }
            if (in_array($row->warehouse_type, ['showroom', 'branch_store'], true) || str_contains(strtolower((string) $row->location_name), 'showroom')) {
                return 'showroom';
            }
            return isset($showroomBranchIds[$row->branch_id]) ? 'warehouse' : 'showroom';
        };

        $openingQty = 0.0;
        $openingValCents = 0;
        $roleClosingQty = ['showroom' => 0.0, 'warehouse' => 0.0, 'vehicle' => 0.0];
        $roleClosingCents = ['showroom' => 0, 'warehouse' => 0, 'vehicle' => 0];
        $filteredPre = [];

        foreach ($movements as $m) {
            $role = $resolveRole($m);
            $qty = (float) $m->quantity;
            $unitCost = (float) $m->unit_cost > 0 ? (float) $m->unit_cost : (float) $m->product_cost;
            $valueCents = $this->toCents(abs($qty) * $unitCost);
            $dr = $qty > 0 ? $valueCents : 0;
            $cr = $qty < 0 ? $valueCents : 0;

            $roleClosingQty[$role] += $qty;
            $roleClosingCents[$role] += $dr - $cr;

            if ($facilityRoleFilter !== '' && $role !== $facilityRoleFilter) {
                continue;
            }

            $date = substr((string) $m->created_at, 0, 10);
            if ($date < $startDate) {
                $openingQty += $qty;
                $openingValCents += $dr - $cr;
                continue;
            }

            $roleTag = match ($role) {
                'showroom' => 'Showroom',
                'warehouse' => 'Warehouse',
                'vehicle' => 'Vehicle',
            };
            $sourceLabel = ucwords(str_replace('_', ' ', (string) $m->type));
            if ($m->type === 'transfer') {
                $sourceLabel = $qty > 0 ? "Transfer In ({$roleTag})" : "Transfer Out ({$roleTag})";
            }

            $filteredPre[] = [
                'id' => 'inv-' . $m->id,
                'date' => $date,
                'reference' => strtoupper(substr((string) $m->reference, 0, 12)),
                'source' => $sourceLabel,
                'entity' => "{$m->product_name} ({$m->sku})",
                'sku' => (string) $m->sku,
                'facility_role' => $role,
                'counterparty' => "[{$roleTag}] {$m->location_name}" . ($m->branch_name ? " — {$m->branch_name}" : ''),
                'description' => (string) ($m->reason ?: ucfirst((string) $m->type)) . ($m->actor_name ? " [{$m->actor_name}]" : ''),
                'qty_in' => $qty > 0 ? round($qty, 3) : 0.0,
                'qty_out' => $qty < 0 ? round(abs($qty), 3) : 0.0,
                'unit_cost' => round($unitCost, 2),
                'debit_cents' => $dr,
                'credit_cents' => $cr,
            ];
        }

        $filteredPre = $this->filterBySearch($filteredPre, $search, ['reference', 'source', 'entity', 'sku', 'counterparty', 'description']);

        $runningQty = $openingQty;
        $runningCents = $openingValCents;
        $totQtyIn = 0.0;
        $totQtyOut = 0.0;
        $totDr = 0;
        $totCr = 0;
        $rows = [];

        foreach ($filteredPre as $r) {
            $runningQty += $r['qty_in'] - $r['qty_out'];
            $runningCents += $r['debit_cents'] - $r['credit_cents'];
            $totQtyIn += $r['qty_in'];
            $totQtyOut += $r['qty_out'];
            $totDr += $r['debit_cents'];
            $totCr += $r['credit_cents'];

            $rows[] = [
                'id' => $r['id'],
                'date' => $r['date'],
                'reference' => $r['reference'],
                'source' => $r['source'],
                'entity' => $r['entity'],
                'sku' => $r['sku'],
                'facility_role' => $r['facility_role'],
                'counterparty' => $r['counterparty'],
                'description' => $r['description'],
                'qty_in' => $r['qty_in'],
                'qty_out' => $r['qty_out'],
                'running_qty' => round($runningQty, 3),
                'unit_cost' => $r['unit_cost'],
                'debit' => $this->fromCents($r['debit_cents']),
                'credit' => $this->fromCents($r['credit_cents']),
                'running_balance' => $this->fromCents(abs($runningCents)),
                'balance_side' => $runningCents >= 0 ? 'Dr' : 'Cr',
            ];
        }

        $labelParts = [];
        if ($productId !== null) {
            $p = DB::table('products')->where('id', $productId)->first(['name', 'sku']);
            $labelParts[] = $p ? "{$p->name} ({$p->sku})" : "Product #{$productId}";
        } else {
            $labelParts[] = 'All Inventory SKUs';
        }
        if ($locationId !== null) {
            $locName = DB::table('inventory_locations')
                ->where('id', $locationId)
                ->when($branchScope['ids'] !== null, fn ($q) => $q->whereIn('branch_id', $branchScope['ids'] ?: [-1]))
                ->value('name');
            abort_if(! $locName, 404, 'Location not found or branch access denied.');
            $labelParts[] = $locName;
        }

        if ($facilityRoleFilter !== '') {
            $roleName = ucfirst($facilityRoleFilter) . ' Facilities';
            $labelParts[] = $roleName;
        }

        return [
            'entity_label' => implode(' @ ', $labelParts),
            'summary' => [
                'opening_balance' => $this->fromCents(abs($openingValCents)),
                'opening_side' => $openingValCents >= 0 ? 'Dr' : 'Cr',
                'opening_qty' => round($openingQty, 3),
                'total_qty_in' => round($totQtyIn, 3),
                'total_qty_out' => round($totQtyOut, 3),
                'closing_qty' => round($runningQty, 3),
                'showroom_closing_qty' => round($roleClosingQty['showroom'], 3),
                'warehouse_closing_qty' => round($roleClosingQty['warehouse'], 3),
                'vehicle_closing_qty' => round($roleClosingQty['vehicle'], 3),
                'showroom_closing_value' => $this->fromCents(max(0, $roleClosingCents['showroom'])),
                'warehouse_closing_value' => $this->fromCents(max(0, $roleClosingCents['warehouse'])),
                'vehicle_closing_value' => $this->fromCents(max(0, $roleClosingCents['vehicle'])),
                'total_debit' => $this->fromCents($totDr),
                'total_credit' => $this->fromCents($totCr),
                'closing_balance' => $this->fromCents(abs($runningCents)),
                'closing_side' => $runningCents >= 0 ? 'Dr' : 'Cr',
                'balanced' => true,
                'variance' => 0.0,
                'row_count' => count($rows),
            ],
            'rows' => $rows,
        ];
    }

    // ------------------------------------------------------------------
    // 7. Staff Payroll, Advances & Wallet Ledger
    // ------------------------------------------------------------------
    private function buildStaffLedger(string $startDate, string $endDate, array $branchScope, array $filters, string $search): array
    {
        $staffId = isset($filters['staff_id']) && $filters['staff_id'] !== '' ? (int) $filters['staff_id'] : null;

        $entries = DB::table('staff_wallet_entries as swe')
            ->join('staff as st', 'st.id', '=', 'swe.staff_id')
            ->leftJoin('staff_wallet_requests as swr', 'swr.id', '=', 'swe.staff_wallet_request_id')
            ->leftJoin('branches as b', 'b.id', '=', 'st.branch_id')
            ->whereDate('swe.created_at', '<=', $endDate)
            ->when($staffId !== null, fn ($q) => $q->where('swe.staff_id', $staffId))
            ->when($branchScope['ids'] !== null, fn ($q) => $q->whereIn('st.branch_id', $branchScope['ids'] ?: [-1]))
            ->select(
                'swe.id', 'swe.staff_wallet_request_id', 'swe.debit', 'swe.credit', 'swe.created_at',
                'st.code as staff_code', 'st.name as staff_name', 'st.designation',
                'swr.type as req_type', 'swr.reason', 'b.name as branch_name'
            )
            ->orderBy('swe.created_at')
            ->orderBy('swe.id')
            ->get();

        $openingCents = 0;
        $rawRows = [];
        foreach ($entries as $e) {
            $date = substr((string) $e->created_at, 0, 10);
            $dr = $this->toCents($e->debit);
            $cr = $this->toCents($e->credit);
            if ($date < $startDate) {
                $openingCents += $dr - $cr;
                continue;
            }
            $ref = 'STF-' . ($e->staff_wallet_request_id ?: $e->id);
            $rawRows[] = [
                'id' => 'stf-' . $e->id,
                'date' => $date,
                'reference' => $ref,
                'source' => ucfirst((string) ($e->req_type ?: ($dr > 0 ? 'advance' : 'payroll'))),
                'entity' => "{$e->staff_name} ({$e->staff_code})",
                'counterparty' => (string) ($e->branch_name ?: $e->designation),
                'description' => (string) ($e->reason ?: ucfirst((string) ($e->req_type ?: 'Wallet entry'))),
                'debit_cents' => $dr,
                'credit_cents' => $cr,
            ];
        }

        $rawRows = $this->filterBySearch($rawRows, $search, ['reference', 'source', 'entity', 'counterparty', 'description']);

        $entityLabel = 'All Staff Wallets & Payroll';
        if ($staffId !== null) {
            $st = DB::table('staff')
                ->where('id', $staffId)
                ->when($branchScope['ids'] !== null, fn ($q) => $q->whereIn('branch_id', $branchScope['ids'] ?: [-1]))
                ->first(['name', 'code']);
            abort_if(! $st, 404, 'Staff member not found or branch access denied.');
            $entityLabel = "{$st->name} ({$st->code})";
        }

        return [
            'entity_label' => $entityLabel,
            ...$this->finalizeRunningLedger($rawRows, $openingCents, 'Cr'),
        ];
    }

    // ------------------------------------------------------------------
    // 8. Operating Expense & Fleet Spend Ledger
    // ------------------------------------------------------------------
    private function buildExpenseLedger(string $startDate, string $endDate, array $branchScope, array $filters, string $search): array
    {
        $categoryId = isset($filters['category_id']) && $filters['category_id'] !== '' ? $filters['category_id'] : null;

        $events = [];

        if ($categoryId !== 'fleet') {
            $expRows = DB::table('expenses as e')
                ->leftJoin('expense_categories as ec', 'ec.id', '=', 'e.expense_category_id')
                ->leftJoin('branches as b', 'b.id', '=', 'e.branch_id')
                ->where('e.status', 'approved')
                ->whereDate('e.expense_date', '<=', $endDate)
                ->when($categoryId !== null && is_numeric($categoryId), fn ($q) => $q->where('e.expense_category_id', (int) $categoryId))
                ->when($branchScope['ids'] !== null, fn ($q) => $q->whereIn('e.branch_id', $branchScope['ids'] ?: [-1]))
                ->select(
                    'e.id', 'e.reference', 'e.expense_date', 'e.amount', 'e.payee', 'e.description', 'e.method',
                    'ec.name as category_name', 'ec.gl_code', 'b.name as branch_name'
                )
                ->get();

            foreach ($expRows as $exp) {
                $events[] = [
                    'date' => (string) $exp->expense_date,
                    'sort_ts' => (string) $exp->expense_date . '-1',
                    'reference' => (string) $exp->reference,
                    'source' => ($exp->gl_code ? "{$exp->gl_code} — " : '') . ($exp->category_name ?: 'Operating Expense'),
                    'entity' => (string) ($exp->payee ?: 'Vendor / Beneficiary'),
                    'counterparty' => (string) ($exp->branch_name ?: 'Branch') . " ({$exp->method})",
                    'description' => (string) $exp->description,
                    'debit_cents' => $this->toCents($exp->amount),
                    'credit_cents' => 0,
                ];
            }
        }

        if ($categoryId === null || $categoryId === 'fleet') {
            $fleetRows = DB::table('vehicle_maintenance_logs as vml')
                ->join('vehicles as v', 'v.id', '=', 'vml.vehicle_id')
                ->leftJoin('branches as b', 'b.id', '=', 'vml.branch_id')
                ->where('vml.cost_lkr', '>', 0)
                ->whereDate('vml.service_date', '<=', $endDate)
                ->when($branchScope['ids'] !== null, fn ($q) => $q->whereIn('vml.branch_id', $branchScope['ids'] ?: [-1]))
                ->select('vml.id', 'vml.invoice_ref', 'vml.service_date', 'vml.cost_lkr', 'vml.service_type', 'vml.workshop_name', 'vml.notes', 'v.registration_number', 'b.name as branch_name')
                ->get();

            foreach ($fleetRows as $vm) {
                $ref = (string) ($vm->invoice_ref ?: ('VM-' . $vm->id));
                $events[] = [
                    'date' => (string) $vm->service_date,
                    'sort_ts' => (string) $vm->service_date . '-2',
                    'reference' => $ref,
                    'source' => '6600 — Fleet Maintenance',
                    'entity' => (string) ($vm->workshop_name ?: $vm->registration_number),
                    'counterparty' => (string) ($vm->branch_name ?: 'Fleet') . " ({$vm->registration_number})",
                    'description' => "{$vm->service_type}" . ($vm->notes ? " — {$vm->notes}" : ''),
                    'debit_cents' => $this->toCents($vm->cost_lkr),
                    'credit_cents' => 0,
                ];
            }
        }

        $openingCents = 0;
        $rawRows = [];
        foreach ($events as $idx => $ev) {
            if ($ev['date'] < $startDate) {
                $openingCents += $ev['debit_cents'] - $ev['credit_cents'];
                continue;
            }
            $rawRows[] = $ev + ['id' => 'exp-' . $idx];
        }

        $rawRows = $this->filterBySearch($rawRows, $search, ['reference', 'source', 'entity', 'counterparty', 'description']);
        usort($rawRows, static fn (array $a, array $b): int => [$a['date'], $a['sort_ts'], $a['id']] <=> [$b['date'], $b['sort_ts'], $b['id']]);

        $entityLabel = 'All Approved Expenses & Fleet Maintenance';
        if ($categoryId === 'fleet') {
            $entityLabel = '6600 — Fleet & Vehicle Maintenance';
        } elseif ($categoryId !== null && is_numeric($categoryId)) {
            $cat = DB::table('expense_categories')->where('id', (int) $categoryId)->first(['name', 'gl_code']);
            $entityLabel = $cat ? (($cat->gl_code ? "{$cat->gl_code} — " : '') . $cat->name) : "Category #{$categoryId}";
        }

        return [
            'entity_label' => $entityLabel,
            ...$this->finalizeRunningLedger($rawRows, $openingCents, 'Dr'),
        ];
    }

    // ------------------------------------------------------------------
    // Shared Financial Helpers
    // ------------------------------------------------------------------
    private function resolveBranchScope(?int $branchId, User $actor): array
    {
        $isSuper = $actor->hasRole('Super Administrator');
        if ($branchId !== null) {
            BranchAccess::ensure($actor, $branchId);
            return [
                'is_super' => $isSuper,
                'selected_id' => $branchId,
                'ids' => [$branchId],
            ];
        }

        if ($isSuper) {
            return [
                'is_super' => true,
                'selected_id' => null,
                'ids' => null,
            ];
        }

        $allowed = $actor->branches()->pluck('branches.id')->map(fn ($id) => (int) $id)->all();

        return [
            'is_super' => false,
            'selected_id' => null,
            'ids' => $allowed,
        ];
    }

    private function collectJournalEntriesForBranches(string $startDate, string $endDate, array $branchScope): array
    {
        if ($branchScope['ids'] === null) {
            return AccountingIntegrationController::buildJournalEntries($startDate, $endDate, null);
        }

        if ($branchScope['ids'] === []) {
            return [];
        }

        $all = [];
        foreach ($branchScope['ids'] as $bid) {
            foreach (AccountingIntegrationController::buildJournalEntries($startDate, $endDate, $bid) as $line) {
                $all[] = $line;
            }
        }

        return $all;
    }

    private function finalizeRunningLedger(array $rawRows, int $openingCents, string $zeroDefaultSide): array
    {
        $running = $openingCents;
        $totDebitCents = 0;
        $totCreditCents = 0;
        $rows = [];

        foreach ($rawRows as $r) {
            $dr = (int) $r['debit_cents'];
            $cr = (int) $r['credit_cents'];
            $running += $dr - $cr;
            $totDebitCents += $dr;
            $totCreditCents += $cr;

            $side = $running === 0 ? $zeroDefaultSide : ($running > 0 ? 'Dr' : 'Cr');

            $rows[] = [
                'id' => $r['id'],
                'date' => $r['date'],
                'reference' => $r['reference'],
                'source' => $r['source'],
                'entity' => $r['entity'],
                'counterparty' => $r['counterparty'],
                'description' => $r['description'],
                'debit' => $this->fromCents($dr),
                'credit' => $this->fromCents($cr),
                'running_balance' => $this->fromCents(abs($running)),
                'balance_side' => $side,
            ];
        }

        $openingSide = $openingCents === 0 ? $zeroDefaultSide : ($openingCents > 0 ? 'Dr' : 'Cr');
        $closingSide = $running === 0 ? $zeroDefaultSide : ($running > 0 ? 'Dr' : 'Cr');

        return [
            'summary' => [
                'opening_balance' => $this->fromCents(abs($openingCents)),
                'opening_side' => $openingSide,
                'total_debit' => $this->fromCents($totDebitCents),
                'total_credit' => $this->fromCents($totCreditCents),
                'closing_balance' => $this->fromCents(abs($running)),
                'closing_side' => $closingSide,
                'balanced' => $totDebitCents === $totCreditCents,
                'variance' => $this->fromCents(abs($totDebitCents - $totCreditCents)),
                'row_count' => count($rows),
            ],
            'rows' => $rows,
        ];
    }

    private function filterBySearch(array $rows, string $search, array $keys): array
    {
        if ($search === '') {
            return $rows;
        }

        return array_values(array_filter($rows, static function (array $row) use ($search, $keys): bool {
            foreach ($keys as $key) {
                if (isset($row[$key]) && str_contains(strtolower((string) $row[$key]), $search)) {
                    return true;
                }
            }

            return false;
        }));
    }

    private function sanitizeDate(?string $input, string $fallback): string
    {
        if (!$input || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $input)) {
            return $fallback;
        }

        return $input;
    }

    private function prePeriodEnd(string $startDate): ?string
    {
        if ($startDate <= '1970-01-01') {
            return null;
        }

        return Carbon::parse($startDate)->subDay()->toDateString();
    }

    private function toCents(float|int|string|null $value): int
    {
        return (int) round(((float) ($value ?? 0)) * 100);
    }

    private function fromCents(int $cents): float
    {
        return round($cents / 100, 2);
    }

    private function fmtCsv(float|int $value): string
    {
        return number_format((float) $value, 2, '.', '');
    }
}
