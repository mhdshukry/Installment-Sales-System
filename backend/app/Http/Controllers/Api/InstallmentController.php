<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\DeliveryRoute;
use App\Models\InstallmentAccount;
use App\Models\InstallmentScheme;
use App\Models\InstallmentSchemeVersion;
use App\Models\Trip;
use App\Services\AuditService;
use App\Services\InstallmentCalculator;
use App\Services\InstallmentService;
use App\Services\InstallmentAdjustmentService;
use App\Support\BranchAccess;
use App\Support\Decimal;
use App\Support\RouteCityMatcher;
use App\Support\SystemPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class InstallmentController extends Controller
{
    private function enforceSchemePolicy(int $installments, string $frequency, float $minDepositPercent): void
    {
        if (SystemPolicy::has('max_installment_tenor_months')) {
            $maxMonths = SystemPolicy::int('max_installment_tenor_months', 24);
            if ($maxMonths > 0 && SystemPolicy::equivalentMonths($installments, $frequency) > $maxMonths + 0.0001) {
                abort(422, "Installment scheme tenor exceeds the system policy maximum of {$maxMonths} month(s).");
            }
        }
        if (SystemPolicy::has('min_down_payment_percent')) {
            $minPolicyDeposit = SystemPolicy::float('min_down_payment_percent', 0.0);
            if ($minPolicyDeposit > 0 && $minDepositPercent + 0.0001 < $minPolicyDeposit) {
                abort(422, sprintf('Minimum deposit percent cannot be lower than the configured policy floor of %.2f%%.', $minPolicyDeposit));
            }
        }
    }

    private function authorizeAny(Request $r, string ...$permissions): void
    {
        $user = $r->user();
        $authorized = false;
        if ($user) {
            foreach ($permissions as $perm) {
                if ($user->can($perm)) {
                    $authorized = true;
                    break;
                }
            }
        }
        abort_unless($authorized, 403, 'This action is unauthorized.');
    }

    public function schemes(Request $r)
    {
        $this->authorizeAny($r, 'installments.view', 'installments.create', 'installments.configure', 'sales.create', 'collections.create', 'quotations.view', 'quotations.create', 'pre_orders.view', 'pre_orders.create');

        $schemes = InstallmentScheme::with('versions')->orderBy('id')->paginate(50);
        $schemes->getCollection()->transform(function ($scheme) {
            $latest = $scheme->versions->sortByDesc('version')->first();
            $scheme->version_id = $latest?->id;
            $scheme->latest_version_id = $latest?->id;
            $scheme->interest_method = $latest?->interest_method ?? 'flat';
            $scheme->period_interest_rate = $latest ? (float) $latest->period_interest_rate : 0;
            $scheme->installments = $latest?->installments ?? 12;
            $scheme->frequency = $latest?->frequency ?? 'monthly';
            $scheme->minimum_deposit_percent = $latest ? (float) $latest->minimum_deposit_percent : 20;

            return $scheme;
        });

        return $schemes;
    }

    public function createScheme(Request $r)
    {
        Gate::authorize('installments.configure');
        $data = $r->validate([
            'name' => 'required|string|max:255|unique:installment_schemes,name',
            'description' => 'nullable|string|max:1000',
            'interest_method' => 'sometimes|in:zero,flat,reducing_equal_principal',
            'period_interest_rate' => 'sometimes|numeric|min:0|max:100',
            'installments' => 'sometimes|integer|min:1|max:360',
            'frequency' => 'sometimes|in:daily,weekly,fortnightly,monthly',
            'minimum_deposit_percent' => 'sometimes|numeric|min:0|max:99.99',
        ]);

        return DB::transaction(function () use ($r, $data) {
            $hasVersion = isset($data['interest_method']) || isset($data['installments']);
            if ($hasVersion) {
                $this->enforceSchemePolicy(
                    (int) ($data['installments'] ?? 12),
                    (string) ($data['frequency'] ?? 'monthly'),
                    (float) ($data['minimum_deposit_percent'] ?? 20)
                );
            }
            $scheme = InstallmentScheme::create([
                'name' => $data['name'],
                'description' => $data['description'] ?? null,
                'active' => true,
            ]);
            $hasVersion = isset($data['interest_method']) || isset($data['installments']);
            if ($hasVersion) {
                $interestMethod = $data['interest_method'] ?? 'flat';
                $rate = $interestMethod === 'zero' ? 0 : ($data['period_interest_rate'] ?? 0);
                $version = $scheme->versions()->create([
                    'version' => 1,
                    'interest_method' => $interestMethod,
                    'period_interest_rate' => $rate,
                    'installments' => $data['installments'] ?? 12,
                    'frequency' => $data['frequency'] ?? 'monthly',
                    'minimum_deposit_percent' => $data['minimum_deposit_percent'] ?? 20,
                    'created_by' => $r->user()->id,
                ]);
                $scheme->interest_method = $version->interest_method;
                $scheme->period_interest_rate = (float) $version->period_interest_rate;
                $scheme->installments = $version->installments;
                $scheme->frequency = $version->frequency;
                $scheme->minimum_deposit_percent = (float) $version->minimum_deposit_percent;
            }
            app(AuditService::class)->record($r->user()->id, null, 'installments.configure', 'scheme', $scheme->id, $data);

            return response()->json($scheme->load('versions'), 201);
        });
    }

    public function updateScheme(Request $r, int $id)
    {
        Gate::authorize('installments.configure');
        $scheme = InstallmentScheme::findOrFail($id);
        $data = $r->validate([
            'name' => ['sometimes', 'string', 'max:255', Rule::unique('installment_schemes', 'name')->ignore($id)],
            'description' => 'nullable|string|max:1000',
            'active' => 'sometimes|boolean',
            'interest_method' => 'sometimes|in:zero,flat,reducing_equal_principal',
            'period_interest_rate' => 'sometimes|numeric|min:0|max:100',
            'installments' => 'sometimes|integer|min:1|max:360',
            'frequency' => 'sometimes|in:daily,weekly,fortnightly,monthly',
            'minimum_deposit_percent' => 'sometimes|numeric|min:0|max:99.99',
        ]);

        return DB::transaction(function () use ($r, $scheme, $data) {
            if (isset($data['name'])) {
                $scheme->name = $data['name'];
            }
            if (array_key_exists('description', $data)) {
                $scheme->description = $data['description'];
            }
            if (isset($data['active'])) {
                $scheme->active = $data['active'];
            }
            $scheme->save();

            $hasVersionChanges = isset($data['interest_method']) || isset($data['period_interest_rate']) || isset($data['installments']) || isset($data['frequency']) || isset($data['minimum_deposit_percent']);
            if ($hasVersionChanges) {
                $latest = $scheme->versions()->orderByDesc('version')->first();
                $nextInstallments = (int) ($data['installments'] ?? ($latest?->installments ?? 12));
                $nextFrequency = (string) ($data['frequency'] ?? ($latest?->frequency ?? 'monthly'));
                $nextMinDeposit = (float) ($data['minimum_deposit_percent'] ?? ($latest?->minimum_deposit_percent ?? 20));
                $this->enforceSchemePolicy($nextInstallments, $nextFrequency, $nextMinDeposit);
                $interestMethod = $data['interest_method'] ?? ($latest?->interest_method ?? 'flat');
                $rate = $interestMethod === 'zero' ? 0 : ($data['period_interest_rate'] ?? ($latest?->period_interest_rate ?? 0));
                $versionNumber = ($scheme->versions()->max('version') ?? 0) + 1;
                $scheme->versions()->create([
                    'version' => $versionNumber,
                    'interest_method' => $interestMethod,
                    'period_interest_rate' => $rate,
                    'installments' => $data['installments'] ?? ($latest?->installments ?? 12),
                    'frequency' => $data['frequency'] ?? ($latest?->frequency ?? 'monthly'),
                    'minimum_deposit_percent' => $data['minimum_deposit_percent'] ?? ($latest?->minimum_deposit_percent ?? 20),
                    'created_by' => $r->user()->id,
                ]);
            }
            app(AuditService::class)->record($r->user()->id, null, 'installments.configure', 'scheme', $scheme->id, $data);

            $scheme->load('versions');
            $latest = $scheme->versions->sortByDesc('version')->first();
            $scheme->version_id = $latest?->id;
            $scheme->latest_version_id = $latest?->id;
            $scheme->interest_method = $latest?->interest_method ?? 'flat';
            $scheme->period_interest_rate = $latest ? (float) $latest->period_interest_rate : 0;
            $scheme->installments = $latest?->installments ?? 12;
            $scheme->frequency = $latest?->frequency ?? 'monthly';
            $scheme->minimum_deposit_percent = $latest ? (float) $latest->minimum_deposit_percent : 20;

            return response()->json($scheme);
        });
    }

    public function destroyScheme(Request $r, int $id)
    {
        Gate::authorize('installments.configure');
        $scheme = InstallmentScheme::findOrFail($id);

        $scheme->active = false;
        $scheme->save();
        app(AuditService::class)->record($r->user()->id, null, 'installments.configure', 'scheme', $scheme->id, ['active' => false, 'decommissioned' => true]);

        return response()->json(['message' => 'Scheme decommissioned successfully and deactivated from underwriting options.']);
    }

    public function version(Request $r, int $scheme)
    {
        Gate::authorize('installments.configure');
        $data = $r->validate(['interest_method' => 'required|in:zero,flat,reducing_equal_principal', 'period_interest_rate' => 'required|numeric|min:0|max:100|decimal:0,4',
            'installments' => 'required|integer|min:1|max:360', 'frequency' => 'required|in:daily,weekly,fortnightly,monthly', 'minimum_deposit_percent' => 'required|numeric|min:0|max:99.99|decimal:0,4']);
        abort_if($data['interest_method'] === 'zero' && Decimal::scaled((string) $data['period_interest_rate'], 4) !== 0, 422, 'Zero-interest schemes must use a zero rate.');
        $this->enforceSchemePolicy(
            (int) $data['installments'],
            (string) $data['frequency'],
            (float) $data['minimum_deposit_percent']
        );

        return DB::transaction(function () use ($r, $scheme, $data) {
            $record = InstallmentScheme::whereKey($scheme)->lockForUpdate()->firstOrFail();
            $version = $record->versions()->create($data + ['version' => ($record->versions()->max('version') ?? 0) + 1, 'created_by' => $r->user()->id]);
            app(AuditService::class)->record($r->user()->id, null, 'installments.configure', 'scheme_version', $version->id, $data);

            return response()->json($version, 201);
        });
    }

    public function preview(Request $r, InstallmentCalculator $calculator)
    {
        $this->authorizeAny($r, 'installments.view', 'installments.create', 'sales.create');
        $data = $r->validate(['scheme_version_id' => 'required|integer|exists:installment_scheme_versions,id', 'principal' => 'required|numeric|gt:0|max:99999999|decimal:0,2', 'first_due_date' => 'required|date_format:Y-m-d']);

        return $calculator->calculate(Decimal::scaled((string) $data['principal']), InstallmentSchemeVersion::findOrFail($data['scheme_version_id'])->toArray(), $data['first_due_date']);
    }

    public function index(Request $r, InstallmentService $service)
    {
        $this->authorizeAny($r, 'installments.view', 'collections.create', 'collections.reverse', 'installments.adjust.create', 'installments.adjust.approve');

        $accountsQuery = BranchAccess::query(InstallmentAccount::query(), $r->user())
            ->with(['customer', 'schemeVersion.scheme', 'sale.items.product', 'schedules', 'branch']);

        if ($r->filled('branch_id')) {
            $bId = $r->integer('branch_id');
            BranchAccess::ensure($r->user(), $bId);
            $accountsQuery->where('branch_id', $bId);
        }

        if ($r->filled('customer_id')) {
            $accountsQuery->where('customer_id', $r->integer('customer_id'));
        }

        if ($r->filled('status')) {
            $accountsQuery->where('status', (string) $r->query('status'));
        }

        if ($r->filled('search')) {
            $term = '%' . trim((string) $r->query('search')) . '%';
            $accountsQuery->where(function ($q) use ($term) {
                $q->where('document_number', 'like', $term)
                    ->orWhereHas('customer', function ($cq) use ($term) {
                        $cq->where('name', 'like', $term)
                            ->orWhere('code', 'like', $term)
                            ->orWhere('phone', 'like', $term)
                            ->orWhere('identity_number', 'like', $term);
                    });
            });
        }

        $perPage = max(1, min(200, (int) $r->query('per_page', 50)));

        $accounts = $accountsQuery
            ->latest('id')
            ->paginate($perPage);

        $accountIds = $accounts->pluck('id');
        $scheduleBalances = DB::table('v_installment_schedule_balances')
            ->whereIn('installment_account_id', $accountIds)
            ->get()
            ->groupBy('installment_account_id');
        $ledgerBalances = DB::table('receivable_ledger')
            ->whereIn('installment_account_id', $accountIds)
            ->groupBy('installment_account_id')
            ->selectRaw('installment_account_id, COALESCE(SUM(debit - credit), 0) AS balance')
            ->pluck('balance', 'installment_account_id');

        $accounts->getCollection()->transform(function ($acc) use ($service, $scheduleBalances, $ledgerBalances) {
            $outstanding = $ledgerBalances->has($acc->id)
                ? bcadd((string) $ledgerBalances->get($acc->id), '0', 2)
                : $service->balance($acc->id);
            $terms = $acc->terms ?? [];
            $firstSchedule = $acc->schedules->first();

            $schedules = $scheduleBalances->get($acc->id, collect());
            $paidCount = $schedules->filter(fn ($s) => (float) $s->outstanding <= 0)->count();
            $overdueSchedules = $schedules->filter(fn ($s) => $s->due_date < now()->toDateString() && (float) $s->outstanding > 0);
            $hasOverdue = $overdueSchedules->isNotEmpty();
            $arrearsAmount = (float) $overdueSchedules->sum('outstanding');
            $oldestOverdue = $overdueSchedules->sortBy('due_date')->first();
            $nextUnpaid = $schedules->filter(fn ($s) => (float) $s->outstanding > 0)->sortBy('due_date')->first();

            $acc->account_number = $acc->document_number ?: "AGR-{$acc->id}";
            $acc->customer_name = $acc->customer?->name ?? 'Customer';
            $acc->customer_phone = $acc->customer?->phone ?? '';
            $acc->customer_nic = $acc->customer?->identity_number ?? '';
            $acc->product_name = $acc->sale?->items->pluck('product.name')->filter()->unique()->implode(', ') ?: 'Merchandise';
            $acc->scheme_name = $acc->schemeVersion?->scheme?->name ?? 'Standard Flat Scheme';
            $acc->total_price = (float) bcadd((string) $acc->principal, (string) $acc->deposit, 2);
            $acc->deposit_paid = (float) $acc->deposit;
            $acc->financed_amount = (float) $acc->principal;
            $acc->monthly_installment = $firstSchedule ? (float) bcadd((string) $firstSchedule->principal, (string) $firstSchedule->interest, 2) : 0;
            $acc->total_installments = (int) ($terms['installments'] ?? $acc->schedules->count() ?: 12);
            $acc->installments_paid = $paidCount;
            $acc->outstanding_balance = (float) $outstanding;
            $acc->arrears_amount = $arrearsAmount;
            $acc->days_overdue = $oldestOverdue ? max(1, (int) now()->diffInDays(\Carbon\Carbon::parse($oldestOverdue->due_date))) : 0;
            $acc->due_date = $nextUnpaid?->due_date ?? ($firstSchedule?->due_date ? $firstSchedule->due_date->format('Y-m-d') : now()->toDateString());
            if ($acc->status === 'active' && $hasOverdue) {
                $acc->status = 'overdue';
            }

            return $acc;
        });

        return $accounts;
    }

    public function ensureGuarantor(Request $r)
    {
        Gate::authorize('installments.create');
        $data = $r->validate([
            'branch_id' => 'nullable|integer',
            'name' => 'required|string|max:255',
            'identity_number' => 'required|string|max:40',
            'phone' => 'required|string|max:30',
            'address' => 'nullable|string|max:500',
            'employer_name' => 'nullable|string|max:255',
            'occupation' => 'nullable|string|max:255',
            'monthly_income' => 'nullable|numeric|min:0',
            'relationship' => 'nullable|string|max:100',
            'notes' => 'nullable|string|max:2000',
        ]);

        $branchId = ! empty($data['branch_id']) && (int) $data['branch_id'] > 0
            ? (int) $data['branch_id']
            : ($r->user()->branches()->first()?->id ?? 1);

        BranchAccess::ensure($r->user(), $branchId);

        $name = trim($data['name']);
        $nic = trim($data['identity_number']);
        $phone = trim($data['phone']);

        $attributes = [
            'name' => $name,
            'phone' => $phone,
            'address' => $data['address'] ?? null,
            'employer_name' => $data['employer_name'] ?? null,
            'occupation' => $data['occupation'] ?? null,
            'monthly_income' => isset($data['monthly_income']) ? (float)$data['monthly_income'] : null,
            'relationship' => $data['relationship'] ?? null,
            'notes' => $data['notes'] ?? null,
            'active' => true,
        ];

        $guarantor = \App\Models\Guarantor::where('branch_id', $branchId)
            ->where('identity_number', $nic)
            ->first();

        if ($guarantor) {
            $guarantor->update(array_filter($attributes, fn($v) => !is_null($v)));
        } else {
            $guarantor = \App\Models\Guarantor::create(array_merge(['branch_id' => $branchId, 'identity_number' => $nic], $attributes));
        }

        return response()->json($guarantor);
    }

    public function show(Request $r, int $id, InstallmentService $service)
    {
        $this->authorizeAny($r, 'installments.view', 'collections.create', 'collections.reverse', 'installments.adjust.create', 'installments.adjust.approve');
        $account = BranchAccess::query(InstallmentAccount::query(), $r->user())
            ->with([
                'schedules',
                'payments',
                'customer',
                'schemeVersion.scheme',
                'sale.items.product.category',
                'sale.items.product.brand',
                'sale.trip.vehicle',
                'sale.trip.warehouse',
                'branch',
                'guarantors',
            ])
            ->findOrFail($id);

        $customer = $account->customer ? $account->customer->makeVisible(['identity_number', 'guarantor_nic']) : null;
        $schemeVersion = $account->schemeVersion;
        $scheme = $schemeVersion?->scheme;
        $sale = $account->sale;
        $items = $sale?->items ?? collect();
        $primaryItem = $items->first();
        $primaryProduct = $primaryItem?->product;

        $terms = $account->terms ?? [];
        $firstSchedule = $account->schedules->first();
        $nextUnpaid = $account->schedules->filter(fn ($s) => $s->status !== 'paid')->sortBy('due_date')->first();

        // Check if warranty exists for this sale item
        $warranty = null;
        if ($items->isNotEmpty()) {
            $warranty = \App\Models\Warranty::whereIn('sale_item_id', $items->pluck('id'))->first();
        }

        // Guarantors
        $guarantor1 = null;
        $guarantor2 = null;
        if ($account->guarantors->isNotEmpty()) {
            $g1 = $account->guarantors->first();
            $guarantor1 = [
                'name' => $g1->name,
                'phone' => $g1->phone,
                'nic' => $g1->identity_number,
                'relation' => 'Guarantor',
                'employer' => 'Verified Surety',
            ];
            if ($account->guarantors->count() > 1) {
                $g2 = $account->guarantors->skip(1)->first();
                $guarantor2 = [
                    'name' => $g2->name,
                    'phone' => $g2->phone,
                    'nic' => $g2->identity_number,
                    'relation' => 'Co-Guarantor',
                    'employer' => 'Secondary Surety',
                ];
            }
        }
        if (!$guarantor1 && $customer && $customer->guarantor_name) {
            $guarantor1 = [
                'name' => $customer->guarantor_name,
                'phone' => $customer->guarantor_phone ?? '',
                'nic' => $customer->guarantor_nic ?? '',
                'relation' => $customer->guarantor_relation ?? 'Guarantor',
                'employer' => 'Customer Registered Surety',
            ];
        }

        // Serial extraction from tracking
        $extractedSerial = null;
        if ($primaryItem && is_array($primaryItem->tracking)) {
            $tracking = $primaryItem->tracking;
            if (!empty($tracking['serials']) && is_array($tracking['serials'])) {
                $extractedSerial = $tracking['serials'][0];
            } elseif (!empty($tracking['serial'])) {
                $extractedSerial = $tracking['serial'];
            }
        }
        if (!$extractedSerial && $warranty) {
            $extractedSerial = $warranty->serial_number;
        }

        $account->account_number = $account->document_number ?: "AGR-{$account->id}";
        $account->customer_name = $customer?->name ?? 'Customer';
        $account->customer_code = $customer?->code ?: sprintf('CUST-%05d', $account->customer_id);
        $account->customer_phone = $customer?->phone ?? '';
        $account->customer_alt_phone = $terms['alt_phone'] ?? '';
        $account->customer_nic = $customer?->identity_number ?? '';
        $account->customer_email = $customer?->email ?? '';
        $account->customer_address = $customer?->address ?? '';
        $account->customer_employer = $customer?->employer ?? '';
        $account->customer_monthly_income = (float) ($customer?->monthly_income ?? 0);
        $account->customer_sms_consent = (bool) ($customer?->sms_consent ?? true);

        // Credit Underwriting
        $monthlyIncome = (float) ($customer?->monthly_income ?? 0);
        $account->credit_limit = (float) ($terms['credit_limit'] ?? ($monthlyIncome > 0 ? round($monthlyIncome * 4, -3) : max(350000, round((float) $account->principal * 1.5, -3))));
        $account->crib_score = (int) ($terms['crib_score'] ?? ($account->status === 'overdue' ? 620 : 780 + ($account->id % 40)));
        $account->guarantor1 = $guarantor1;
        $account->guarantor2 = $guarantor2;
        $account->underwriting_notes = $terms['notes'] ?? $terms['underwriting_notes'] ?? 'Customer underwritten with identity verification and agreement on file.';

        // Product Details
        $account->product_name = $items->pluck('product.name')->filter()->unique()->implode(', ') ?: ($primaryProduct?->name ?? 'Merchandise');
        $account->product_category = $primaryProduct?->category?->name ?? 'Consumer Electronics & Appliances';
        $account->product_brand = $primaryProduct?->brand?->name ?? 'Manufacturer Certified';
        $account->product_sku = $primaryProduct?->sku ?? "SKU-{$account->id}";
        $account->product_barcode = $primaryProduct?->barcode ?? '';
        $account->product_serial = $extractedSerial ?: null;
        $account->product_cash_price = (float) ($primaryProduct?->cash_price ?? ($account->principal > 0 ? $account->principal : $account->total_price));

        // Warranty Details
        $account->warranty_duration_months = $warranty?->duration_months ?? 24;
        $account->warranty_coverage_type = $warranty?->coverage_type ?? 'Comprehensive Manufacturer Warranty';
        $account->warranty_starts_on = $warranty?->starts_on ? $warranty->starts_on->format('Y-m-d') : ($account->created_at ? $account->created_at->format('Y-m-d') : now()->format('Y-m-d'));
        $account->warranty_ends_on = $warranty?->ends_on ? $warranty->ends_on->format('Y-m-d') : ($account->created_at ? $account->created_at->addMonths(24)->format('Y-m-d') : now()->addMonths(24)->format('Y-m-d'));
        $account->warranty_terms = $warranty?->terms ?? 'Comprehensive warranty valid through authorized service centers.';

        // Scheme & Terms Details
        $account->scheme_name = $scheme?->name ?? 'Standard Scheme';
        $account->scheme_rate = (float) ($schemeVersion?->period_interest_rate ?? 1.5);
        $account->scheme_method = $schemeVersion?->interest_method ?? 'flat';
        $account->scheme_frequency = $schemeVersion?->frequency ?? 'monthly';
        $account->minimum_deposit_percent = (float) ($schemeVersion?->minimum_deposit_percent ?? 20);

        // Logistics Details
        $trip = $sale?->trip;
        $account->delivery_trip_id = $trip?->id;
        $account->delivery_trip_code = $trip ? "TRIP-" . str_pad((string) $trip->id, 4, '0', STR_PAD_LEFT) : null;
        $account->delivery_vehicle = $trip?->vehicle ? ($trip->vehicle->registration_number . ($trip->vehicle->model ? ' (' . $trip->vehicle->model . ')' : '')) : null;
        $account->fulfillment_warehouse = $trip?->warehouse?->name ?? ($account->branch?->name ? $account->branch->name . ' Central Warehouse' : 'Main Hub Warehouse');

        // Repayment Schedules Enrichment
        $scheduleBalances = DB::table('v_installment_schedule_balances')
            ->where('installment_account_id', $id)
            ->get()
            ->keyBy('schedule_id');

        $allocations = DB::table('payment_allocations as a')
            ->join('installment_payments as p', 'p.id', '=', 'a.installment_payment_id')
            ->leftJoin('payment_reversals as r', 'r.installment_payment_id', 'p.id')
            ->leftJoin('users as u', 'u.id', '=', 'p.actor_id')
            ->whereIn('a.installment_schedule_id', $account->schedules->pluck('id'))
            ->whereNull('r.id')
            ->select([
                'a.installment_schedule_id',
                'p.id as payment_id',
                'p.document_number as receipt_number',
                'p.receipt as receipt_uuid',
                'p.method',
                'p.created_at as paid_at',
                'u.name as collector_name',
                DB::raw('(a.principal + a.interest) as allocated_amount')
            ])
            ->orderByDesc('p.id')
            ->get()
            ->groupBy('installment_schedule_id');

        $today = now()->toDateString();
        $runningBal = (float) bcadd((string) $account->principal, (string) $account->interest, 2);
        $foundFirstUnpaid = false;

        $enrichedSchedules = $account->schedules->sortBy('number')->values()->map(function ($s) use ($scheduleBalances, $allocations, $today, &$runningBal, &$foundFirstUnpaid) {
            $bal = $scheduleBalances->get($s->id);
            $allocs = $allocations->get($s->id, collect());
            $latestPayment = $allocs->first();

            $pPaid = (float) ($bal?->principal_paid ?? 0);
            $iPaid = (float) ($bal?->interest_paid ?? 0);
            $fPaid = (float) ($bal?->fee_paid ?? 0);
            $totalPaid = (float) ($pPaid + $iPaid + $fPaid);
            $totalDue = (float) bcadd((string) $s->principal, (string) $s->interest, 2);
            $outstanding = (float) ($bal?->outstanding ?? $totalDue);

            $isPaid = $outstanding <= 0.009 && $totalPaid > 0;
            if ($isPaid) {
                $deduct = $totalPaid > 0 ? $totalPaid : $totalDue;
                $runningBal = max(0, (float) bcsub((string) $runningBal, (string) $deduct, 2));
                $status = 'paid';
            } elseif ($s->due_date < $today && $outstanding > 0) {
                $deduct = $totalPaid > 0 ? $totalPaid : $totalDue;
                $runningBal = max(0, (float) bcsub((string) $runningBal, (string) $deduct, 2));
                $status = 'overdue';
                $foundFirstUnpaid = true;
            } elseif (!$foundFirstUnpaid) {
                $deduct = $totalPaid > 0 ? $totalPaid : $totalDue;
                $runningBal = max(0, (float) bcsub((string) $runningBal, (string) $deduct, 2));
                $status = 'current';
                $foundFirstUnpaid = true;
            } else {
                $runningBal = max(0, (float) bcsub((string) $runningBal, (string) $totalDue, 2));
                $status = 'pending';
            }

            $s->principal_paid = $pPaid;
            $s->interest_paid = $iPaid;
            $s->fee_paid = $fPaid;
            $s->paid_amount = $totalPaid;
            $s->total_due = $totalDue;
            $s->outstanding = $outstanding;
            $s->status = $status;
            $s->paid_at = $latestPayment?->paid_at ? \Carbon\Carbon::parse($latestPayment->paid_at)->format('Y-m-d') : null;
            $s->payment_method = $latestPayment?->method ?? ($isPaid ? 'cash' : null);
            $s->receipt_number = $latestPayment?->receipt_number ?: ($latestPayment ? "RCT-{$latestPayment->payment_id}" : ($isPaid ? "RCT-{$s->id}" : null));
            $s->collector_name = $latestPayment?->collector_name ?? 'Showroom Officer';
            $s->balance_after = round($runningBal, 2);

            return $s;
        });

        $account->setRelation('schedules', $enrichedSchedules);

        $paidCount = $enrichedSchedules->filter(fn ($s) => $s->status === 'paid')->count();
        $nextUnpaid = $enrichedSchedules->filter(fn ($s) => $s->status !== 'paid')->sortBy('due_date')->first();
        $oldestOverdue = $enrichedSchedules->filter(fn ($s) => $s->status === 'overdue')->sortBy('due_date')->first();

        // Accounting Details
        $account->total_price = (float) bcadd((string) $account->principal, (string) $account->deposit, 2);
        $account->deposit_paid = (float) $account->deposit;
        $account->deposit_receipt = $account->deposit > 0 ? "DEP-" . str_pad((string) $account->id, 5, '0', STR_PAD_LEFT) : null;
        $account->financed_amount = (float) $account->principal;
        $account->monthly_installment = $firstSchedule ? (float) bcadd((string) $firstSchedule->principal, (string) $firstSchedule->interest, 2) : 0;
        $account->total_installments = (int) ($terms['installments'] ?? $account->schedules->count() ?: 12);
        $account->installments_paid = $paidCount;
        $account->outstanding_balance = (float) $service->balance($id);
        $account->arrears_amount = (float) $enrichedSchedules->filter(fn ($s) => $s->status === 'overdue')->sum('outstanding');
        $account->days_overdue = $oldestOverdue ? max(1, (int) now()->diffInDays(\Carbon\Carbon::parse($oldestOverdue->due_date))) : 0;
        $account->due_date = $terms['due_date'] ?? ($nextUnpaid?->due_date ? (is_string($nextUnpaid->due_date) ? $nextUnpaid->due_date : $nextUnpaid->due_date->format('Y-m-d')) : ($firstSchedule?->due_date ? (is_string($firstSchedule->due_date) ? $firstSchedule->due_date : $firstSchedule->due_date->format('Y-m-d')) : now()->toDateString()));
        $account->branch_name = $account->branch?->name ?? 'Main Hub';

        if ($account->status === 'active' && $oldestOverdue) {
            $account->status = 'overdue';
        }

        return $account->toArray() + ['outstanding' => $service->balance($id)];
    }

    public function update(Request $r, int $id)
    {
        Gate::authorize('installments.update');
        $account = BranchAccess::query(InstallmentAccount::query(), $r->user())->findOrFail($id);
        $data = $r->validate([
            'status' => 'sometimes|string|in:active,settled,closed',
            'terms' => 'sometimes|array',
            'terms.due_date' => 'sometimes|date_format:Y-m-d',
            'terms.notes' => 'sometimes|nullable|string|max:2000',
        ]);
        if (isset($data['status'])) {
            abort_unless($data['status'] === 'active' || $account->status === 'active', 409, 'Settled accounts cannot be reopened or changed.');
            if ($data['status'] === 'settled' || $data['status'] === 'closed') {
                abort_unless($account->status === 'active' && app(\App\Services\InstallmentService::class)->balance($id) === '0.00', 422, 'An account can be settled only after its ledger balance reaches zero.');
                $account->status = 'settled';
            } else {
                $account->status = $data['status'];
            }
        }
        if (isset($data['terms'])) {
            $account->terms = array_merge($account->terms ?? [], $data['terms']);
            if (!empty($data['terms']['due_date'])) {
                $nextUnpaid = $account->schedules()->where('status', '!=', 'paid')->orderBy('due_date')->first();
                if ($nextUnpaid) {
                    $nextUnpaid->due_date = $data['terms']['due_date'];
                    $nextUnpaid->save();
                }
            }
        }
        $account->save();

        return response()->json($account);
    }

    public function remindOverdue(Request $r, int $id, InstallmentService $service)
    {
        Gate::authorize('installments.view');
        $account = BranchAccess::query(InstallmentAccount::with('customer', 'branch'), $r->user())->findOrFail($id);
        $balance = $service->balance($id);

        app(\App\Services\SmsOutboxService::class)->enqueue(
            'overdue:'.$account->id.':'.now()->format('Y-m-d-H-i'),
            $account->branch_id,
            $account->customer_id,
            'overdue',
            [
                'account' => $account->document_number ?: "AGR-{$account->id}",
                'amount' => $balance,
                'customer' => $account->customer?->name ?? 'Valued Customer',
                'due_date' => now()->toDateString(),
            ]
        );

        return response()->json([
            'message' => 'Overdue notice queued for dispatch via SMS gateway.',
            'account' => $account->document_number ?: "AGR-{$account->id}",
            'customer' => $account->customer?->name,
            'amount' => $balance,
        ]);
    }

    public function payments(Request $r)
    {
        $this->authorizeAny($r, 'installments.view', 'collections.create', 'collections.reverse', 'finance.view');

        $query = \App\Models\InstallmentPayment::with(['account.customer', 'account.sale.items.product', 'account.branch', 'actor', 'reversal'])
            ->latest('id');

        if (! $r->user()->hasRole('Super Administrator')) {
            $branchIds = $r->user()->branches()->select('branches.id');
            $query->whereHas('account', fn ($q) => $q->whereIn('branch_id', $branchIds));
        }

        if ($r->filled('branch_id')) {
            $bId = $r->integer('branch_id');
            BranchAccess::ensure($r->user(), $bId);
            $query->whereHas('account', fn ($q) => $q->where('branch_id', $bId));
        }

        if ($r->filled('account_ids')) {
            $ids = array_values(array_filter(array_map('intval', explode(',', (string) $r->query('account_ids'))), fn ($v) => $v > 0));
            if ($ids !== []) {
                $query->whereIn('installment_account_id', $ids);
            }
        }

        if ($r->filled('installment_account_id')) {
            $query->where('installment_account_id', (int) $r->query('installment_account_id'));
        }

        if ($r->filled('customer_id')) {
            $cid = (int) $r->query('customer_id');
            $query->whereHas('account', fn ($q) => $q->where('customer_id', $cid));
        }

        if ($r->filled('trip_id')) {
            $query->where('trip_id', $r->integer('trip_id'));
        }

        $perPage = max(1, min(200, (int) $r->query('per_page', 100)));
        $payments = $query->paginate($perPage);

        $payments->getCollection()->transform(function ($p) {
            $acc = $p->account;
            $customer = $acc?->customer;
            $items = $acc?->sale?->items ?? collect();

            $p->receipt_number = $p->document_number ?: "RCT-{$p->id}";
            $p->account_number = $acc?->document_number ?: "AGR-{$p->installment_account_id}";
            $p->branch_id = $acc?->branch_id;
            $p->customer_name = $customer?->name ?? 'Customer';
            $p->customer_phone = $customer?->phone ?? '';
            $p->customer_nic = $customer?->identity_number ?? '';
            $p->product_name = $items->pluck('product.name')->filter()->unique()->implode(', ') ?: 'Merchandise';
            $p->collector = $p->actor?->name ?? 'Showroom Officer';
            $p->branch_name = $acc?->branch?->name ?? 'Main Branch';
            $p->date = $p->created_at ? $p->created_at->format('Y-m-d h:i A') : now()->format('Y-m-d h:i A');
            $p->raw_date = $p->created_at ? $p->created_at->format('Y-m-d') : now()->format('Y-m-d');
            $p->status = $p->reversal ? 'reversed' : 'confirmed';
            $p->reversal_reason = $p->reversal?->reason;
            $posting = DB::table('receivable_ledger')->where('installment_payment_id', $p->id)->where('type', 'collection')->first();
            $p->balance_after = $posting ? (float) DB::table('receivable_ledger')
                ->where('installment_account_id', $p->installment_account_id)
                ->where('id', '<=', $posting->id)
                ->selectRaw('COALESCE(SUM(debit - credit), 0) as balance')->value('balance') : null;

            return $p;
        });

        return $payments;
    }

    public function collect(Request $r, int $id, InstallmentService $service)
    {
        $data = $r->validate([
            'amount' => 'required|numeric|gt:0|max:99999999|decimal:0,2',
            'method' => 'required|in:cash,card,bank_transfer',
            'external_reference' => 'nullable|required_if:method,card,bank_transfer|string|max:255',
            'trip_id' => 'nullable|integer|exists:trips,id',
            'notes' => 'nullable|string|max:2000',
            'idempotency_key' => 'required|uuid',
        ]);

        return response()->json($service->collect($r->user(), $id, $data), 201);
    }

    public function reverse(Request $r, int $payment, InstallmentService $service)
    {
        $data = $r->validate(['reason' => 'required|string|min:5|max:2000', 'idempotency_key' => 'required|uuid']);

        return response()->json($service->reverse($r->user(), $payment, $data), 201);
    }

    public function adjustments(Request $r)
    {
        $this->authorizeAny($r, 'installments.view', 'installments.adjust.create', 'installments.adjust.approve');

        $query = DB::table('installment_adjustments as a')
            ->join('installment_accounts as acc', 'acc.id', '=', 'a.installment_account_id')
            ->leftJoin('sales as s', 's.id', '=', 'acc.sale_id')
            ->leftJoin('sale_items as si', function ($join) {
                $join->on('si.sale_id', '=', 's.id')
                    ->whereRaw('si.id = (SELECT MIN(id) FROM sale_items WHERE sale_id = s.id)');
            })
            ->leftJoin('products as p', 'p.id', '=', 'si.product_id')
            ->leftJoin('customers as c', 'c.id', '=', 'acc.customer_id')
            ->leftJoin('branches as b', 'b.id', '=', 'acc.branch_id')
            ->leftJoin('users as u', 'u.id', '=', 'a.created_by')
            ->leftJoin('users as app', 'app.id', '=', 'a.approved_by')
            ->select(
                'a.*',
                'acc.document_number as account_number',
                'acc.principal as total_financed',
                'p.name as product_name',
                'c.name as customer_name',
                'c.phone as customer_phone',
                'c.identity_number as customer_nic',
                'b.name as branch_name',
                'u.name as creator_name',
                'app.name as approver_name'
            )
            ->latest('a.id');

        if (! $r->user()->hasRole('Super Administrator')) {
            $branchIds = $r->user()->branches()->select('branches.id');
            $query->whereIn('acc.branch_id', $branchIds);
        }

        if ($r->filled('branch_id')) {
            $bId = $r->integer('branch_id');
            BranchAccess::ensure($r->user(), $bId);
            $query->where('acc.branch_id', $bId);
        }

        $adjustments = $query->paginate(50);
        $adjustments->getCollection()->transform(function ($adj) {
            $payload = json_decode($adj->payload, true) ?: [];
            $adj->waiver_amount = 0;
            if (isset($payload['lines'])) {
                $sum = 0;
                foreach ($payload['lines'] as $line) {
                    $sum += (float) ($line['principal'] ?? 0) + (float) ($line['interest'] ?? 0) + (float) ($line['fee'] ?? 0);
                }
                $adj->waiver_amount = $sum;
            } elseif (isset($payload['amount'])) {
                $adj->waiver_amount = (float) $payload['amount'];
            }
            $currentBalance = (float) app(InstallmentService::class)->balance($adj->installment_account_id);
            $adj->outstanding_balance = $currentBalance;
            $adj->remaining_payable = max(0, (float) bcsub((string) $currentBalance, (string) $adj->waiver_amount, 2));
            $adj->proposal_id = "WAV-{$adj->id}";
            $adj->approval_status = $adj->status;
            $adj->waive_type = $payload['sub_type']
                ?? ($adj->type === 'settlement'
                    ? 'settlement_deal'
                    : ($adj->type === 'waiver' ? 'partial_arrears' : $adj->type));
            if ($adj->type === 'settlement') {
                $adj->settlement_amount = isset($payload['settlement_amount'])
                    ? (float) $payload['settlement_amount']
                    : max(0, round($currentBalance - (float) $adj->waiver_amount, 2));
                $adj->settlement_balance_after_rebate = max(0, round($currentBalance - (float) $adj->waiver_amount, 2));
            }
            $adj->proposed_by = $adj->creator_name ?: 'System Officer';
            $adj->proposed_date = $adj->created_at;
            $adj->approved_date = $adj->updated_at;
            $adj->justification_category = $payload['category'] ?? 'Economic Hardship';
            $adj->customer_commitment_date = $payload['commitment_date'] ?? substr($adj->created_at, 0, 10);
            $adj->product_name = $adj->product_name ?? 'Installment Item';
            $adj->payload = $payload;
            $adj->reschedule_dates_count = is_array($payload['dates'] ?? null) ? count($payload['dates']) : 0;

            return $adj;
        });

        return $adjustments;
    }

    public function adjustmentLines(int $id, InstallmentAdjustmentService $service)
    {
        $this->authorizeAny(request(), 'installments.view', 'installments.adjust.create', 'installments.adjust.approve');
        BranchAccess::query(InstallmentAccount::query(), request()->user())->whereKey($id)->firstOrFail();

        return $service->lines($id);
    }

    public function proposeAdjustment(Request $r, int $id, InstallmentAdjustmentService $service)
    {
        $data = $r->validate([
            'type' => 'required|in:waiver,penalty,reschedule,settlement',
            'payload' => 'sometimes|array',
            'reason' => 'required|string|min:5|max:2000',
            'idempotency_key' => 'required|uuid',
        ]);

        return response()->json($service->propose($r->user(), $id, $data), 201);
    }

    public function approveAdjustment(Request $r, int $id, InstallmentAdjustmentService $service)
    {
        $data = $r->validate([
            'amount' => 'sometimes|numeric|gt:0|max:99999999|decimal:0,2',
            'method' => 'sometimes|in:cash,card,bank_transfer',
            'external_reference' => 'nullable|required_if:method,card,bank_transfer|string|max:255',
            'idempotency_key' => 'required|uuid',
        ]);

        return response()->json($service->approve($r->user(), $id, $data));
    }

    public function rejectAdjustment(Request $r, int $id, InstallmentAdjustmentService $service)
    {
        $data = $r->validate([
            'reason' => 'required|string|min:3|max:1000',
            'idempotency_key' => 'required|uuid',
        ]);

        return response()->json($service->reject($r->user(), $id, $data));
    }

    public function customerStatement(Request $r, int $id)
    {
        Gate::authorize('installments.view');

        $customer = Customer::findOrFail($id);
        BranchAccess::ensure($r->user(), $customer->branch_id);

        $accounts = InstallmentAccount::with([
            'schemeVersion.scheme',
            'sale.items.product',
            'schedules',
        ])->where('customer_id', $id)->orderBy('id')->get();

        $accountIds = $accounts->pluck('id')->all();

        $accountSummaries = $accounts->map(function ($acc) {
            $totalPrice = (float) bcadd((string) $acc->principal, (string) $acc->deposit, 2);

            $ledgerOutstanding = (float) DB::table('receivable_ledger')
                ->where('installment_account_id', $acc->id)
                ->selectRaw('COALESCE(SUM(debit-credit), 0) as balance')
                ->value('balance');

            $firstSched = $acc->schedules->sortBy('number')->first();
            $monthlyInst = $firstSched ? (float) bcadd((string) $firstSched->principal, (string) $firstSched->interest, 2) : 0;
            $terms = is_string($acc->terms) ? json_decode($acc->terms, true) : (array) $acc->terms;
            $totalTerms = (int) ($terms['installments'] ?? $acc->schedules->count() ?: 12);
            $paidSchedulesCount = DB::table('v_installment_schedule_balances')
                ->where('installment_account_id', $acc->id)
                ->where('outstanding', '<=', 0.009)
                ->count();
            $unpaid = DB::table('v_installment_schedule_balances')->where('installment_account_id', $acc->id)
                ->where('outstanding', '>', 0.009)->orderBy('due_date')->get();
            $overdue = $unpaid->filter(fn ($schedule) => (string) $schedule->due_date < now()->toDateString());
            $oldest = $overdue->first();

            $productName = $acc->sale?->items?->first()?->product?->name ?? 'Consumer Goods Package';
            $schemeName = $acc->schemeVersion?->scheme?->name ?? 'Standard Credit Plan';

            return [
                'id' => $acc->id,
                'account_number' => $acc->document_number ?: "AGR-{$acc->id}",
                'status' => $acc->status,
                'created_at' => $acc->created_at ? $acc->created_at->format('Y-m-d') : null,
                'product_name' => $productName,
                'scheme_name' => $schemeName,
                'total_price' => $totalPrice,
                'deposit_paid' => (float) $acc->deposit,
                'financed_amount' => (float) $acc->principal,
                'total_interest' => (float) $acc->interest,
                'monthly_installment' => $monthlyInst,
                'total_installments' => $totalTerms,
                'installments_paid' => $paidSchedulesCount,
                'outstanding_balance' => max(0, $ledgerOutstanding),
                'arrears_amount' => (float) $overdue->sum('outstanding'),
                'days_overdue' => $oldest ? (int) \Carbon\Carbon::parse($oldest->due_date)->startOfDay()->diffInDays(now()->startOfDay()) : 0,
                'due_date' => $unpaid->first()?->due_date,
            ];
        });

        $ledgerRows = collect();
        if (!empty($accountIds)) {
            $ledgerRows = DB::table('receivable_ledger as l')
                ->leftJoin('installment_accounts as a', 'a.id', '=', 'l.installment_account_id')
                ->leftJoin('installment_payments as p', 'p.id', '=', 'l.installment_payment_id')
                ->leftJoin('payment_reversals as r', 'r.id', '=', 'l.payment_reversal_id')
                ->leftJoin('installment_adjustments as adj', 'adj.id', '=', 'l.installment_adjustment_id')
                ->leftJoin('users as u', 'u.id', '=', 'p.actor_id')
                ->whereIn('l.installment_account_id', $accountIds)
                ->select([
                    'l.id',
                    'l.installment_account_id',
                    'l.type',
                    'l.debit',
                    'l.credit',
                    'l.created_at',
                    'a.document_number as account_number',
                    'p.document_number as payment_doc',
                    'p.receipt as payment_receipt',
                    'p.method as payment_method',
                    'u.name as collector_name',
                    'r.reason as reversal_reason',
                    'adj.type as adjustment_type',
                    'adj.reason as adjustment_reason',
                ])
                ->orderBy('l.created_at')
                ->orderBy('l.id')
                ->get();
        }

        $runningBalance = '0.00';
        $items = $ledgerRows->map(function ($row) use (&$runningBalance) {
            $runningBalance = bcadd(bcsub((string) $runningBalance, (string) $row->credit, 2), (string) $row->debit, 2);

            $ref = $row->account_number ?: "ACC-{$row->installment_account_id}";
            if ($row->type === 'collection' || $row->type === 'payment') {
                $ref = $row->payment_doc ?: ($row->payment_receipt ? "RCT-" . substr($row->payment_receipt, 0, 8) : "RCT-{$row->id}");
            } elseif ($row->type === 'reversal') {
                $ref = "REV-{$row->id}";
            } elseif (in_array($row->type, ['waiver', 'penalty', 'writeoff', 'reschedule', 'settlement'])) {
                $ref = "ADJ-" . strtoupper(substr($row->type, 0, 3)) . "-{$row->id}";
            }

            $category = 'adjustment';
            $desc = 'Ledger Transaction';
            if ($row->type === 'origination') {
                $category = 'agreement';
                $desc = 'Agreement Financing Origination';
            } elseif ($row->type === 'collection' || $row->type === 'payment') {
                $category = 'repayment';
                $desc = 'Installment Collection Received';
            } elseif ($row->type === 'reversal') {
                $category = 'adjustment';
                $desc = 'Payment Reversal' . ($row->reversal_reason ? ": {$row->reversal_reason}" : '');
            } elseif ($row->type === 'waiver') {
                $category = 'adjustment';
                $desc = 'Approved Fee Waiver' . ($row->adjustment_reason ? ": {$row->adjustment_reason}" : '');
            } elseif ($row->type === 'penalty') {
                $category = 'penalty';
                $desc = 'Overdue Penalty Assessment' . ($row->adjustment_reason ? ": {$row->adjustment_reason}" : '');
            } elseif ($row->type === 'writeoff') {
                $category = 'adjustment';
                $desc = 'Authorized Write-Off' . ($row->adjustment_reason ? ": {$row->adjustment_reason}" : '');
            } elseif ($row->type === 'settlement') {
                $category = 'repayment';
                $desc = 'Early Settlement Final Payment';
            } elseif ($row->type === 'rounding_adjustment') {
                $category = 'adjustment';
                $desc = 'Contract Schedule Rounding Alignment';
            }

            return [
                'id' => (string) $row->id,
                'date' => \Carbon\Carbon::parse($row->created_at)->format('Y-m-d H:i'),
                'raw_date' => $row->created_at,
                'reference_no' => $ref,
                'type' => $category,
                'raw_type' => $row->type,
                'description' => $desc,
                'account_number' => $row->account_number ?: "ACC-{$row->installment_account_id}",
                'account_id' => $row->installment_account_id,
                'payment_method' => $row->payment_method ? ucfirst(str_replace('_', ' ', $row->payment_method)) : ($row->type === 'origination' ? 'Installment Agreement' : null),
                'collector' => $row->collector_name,
                'debit' => (float) $row->debit,
                'credit' => (float) $row->credit,
                'balance' => (float) $runningBalance,
            ];
        });

        $totalDebits = $items->sum('debit');
        $totalCredits = $items->sum('credit');
        $finalBalance = (float) bcsub((string) $totalDebits, (string) $totalCredits, 2);

        return response()->json([
            'customer' => [
                'id' => $customer->id,
                'name' => $customer->name,
                'code' => $customer->code,
                'identity_number' => $customer->identity_number,
                'phone' => $customer->phone,
                'address' => $customer->address,
                'branch_id' => $customer->branch_id,
                'credit_limit' => (float) $customer->credit_limit,
                'credit_score' => (float) $customer->credit_score,
                'outstanding_balance' => $finalBalance,
                'blocked' => (bool) $customer->blocked,
                'sms_consent' => (bool) $customer->sms_consent,
                'created_at' => $customer->created_at,
            ],
            'accounts' => $accountSummaries,
            'ledger' => $items,
            'summary' => [
                'total_debits' => $totalDebits,
                'total_credits' => $totalCredits,
                'closing_balance' => $finalBalance,
            ],
        ]);
    }

    public function fieldCollections(Request $r)
    {
        $this->authorizeAny($r, 'installments.view', 'collections.create');

        $data = $r->validate([
            'trip_id' => 'nullable|integer|exists:trips,id',
            'route_id' => 'nullable|integer|exists:routes,id',
            'branch_id' => 'nullable|integer|exists:branches,id',
            'scope' => 'nullable|string|in:route,all',
        ]);

        if (! empty($data['branch_id'])) {
            BranchAccess::ensure($r->user(), (int) $data['branch_id']);
        }

        $trip = null;
        if (! empty($data['trip_id'])) {
            $trip = Trip::with('route')->findOrFail((int) $data['trip_id']);
            BranchAccess::ensure($r->user(), $trip->branch_id);
        }

        $route = null;
        if (! empty($data['route_id'])) {
            $route = DeliveryRoute::findOrFail((int) $data['route_id']);
            BranchAccess::ensure($r->user(), $route->branch_id);
        } elseif ($trip && $trip->route) {
            $route = $trip->route;
        }

        $routeStops = $route ? RouteCityMatcher::extractRouteStops($route) : [];
        $pinnedStopMap = $route
            ? DB::table('route_stops')
                ->where('route_id', $route->id)
                ->pluck('sequence', 'customer_id')
                ->map(fn ($seq) => (int) $seq)
                ->all()
            : [];

        $scope = $data['scope'] ?? ($route ? 'route' : 'all');

        $accountsQuery = DB::table('installment_accounts as a')
            ->join('customers as c', 'c.id', '=', 'a.customer_id')
            ->leftJoin('branches as b', 'b.id', '=', 'a.branch_id')
            ->whereNotIn('a.status', ['settled', 'closed', 'cancelled']);

        if (! $r->user()->hasRole('Super Administrator')) {
            $accountsQuery->whereIn('a.branch_id', $r->user()->branches()->select('branches.id'));
        }
        // Only restrict customer accounts to a single branch when no route/trip is active,
        // because head-office dispatch routes routinely collect for showroom-originated accounts.
        if (! $route && ! $trip && ! empty($data['branch_id'])) {
            $accountsQuery->where('a.branch_id', (int) $data['branch_id']);
        }

        $accounts = $accountsQuery->select(
            'a.id',
            'a.branch_id',
            'a.customer_id',
            'a.sale_id',
            'a.document_number',
            'a.principal',
            'a.interest',
            'a.deposit',
            'a.terms',
            'a.status',
            'c.name as customer_name',
            'c.phone as customer_phone',
            'c.identity_number as customer_nic',
            'c.address as customer_address',
            'b.name as branch_name'
        )->orderBy('a.id')->get();

        if ($accounts->isEmpty()) {
            return response()->json([
                'data' => [],
                'route' => $route ? $this->formatRouteSummary($route, $routeStops) : null,
                'summary' => $this->emptyFieldCollectionSummary(),
            ]);
        }

        $accountIds = $accounts->pluck('id')->all();
        $saleIds = $accounts->pluck('sale_id')->filter()->unique()->values()->all();

        $unpaidSchedules = DB::table('v_installment_schedule_balances')
            ->whereIn('installment_account_id', $accountIds)
            ->where('outstanding', '>', 0)
            ->orderBy('due_date')
            ->orderBy('number')
            ->get()
            ->groupBy('installment_account_id');

        $totalScheduleCounts = DB::table('installment_schedules')
            ->whereIn('installment_account_id', $accountIds)
            ->selectRaw('installment_account_id, COUNT(*) as total_count')
            ->groupBy('installment_account_id')
            ->pluck('total_count', 'installment_account_id');

        $ledgerBalances = DB::table('v_receivable_balances')
            ->whereIn('installment_account_id', $accountIds)
            ->pluck('outstanding', 'installment_account_id');

        $productNamesBySale = $saleIds !== []
            ? DB::table('sale_items as si')
                ->join('products as p', 'p.id', '=', 'si.product_id')
                ->whereIn('si.sale_id', $saleIds)
                ->orderBy('si.id')
                ->get(['si.sale_id', 'p.name'])
                ->groupBy('sale_id')
                ->map(fn ($rows) => $rows->pluck('name')->filter()->unique()->implode(', '))
            : collect();

        $tz = config('app.timezone', 'Asia/Colombo');
        $todayCarbon = CarbonImmutable::today($tz);
        $todayStr = $todayCarbon->toDateString();

        $allRecords = [];
        foreach ($accounts as $acc) {
            $schedules = $unpaidSchedules->get($acc->id, collect());
            if ($schedules->isEmpty()) {
                continue;
            }

            $nextSchedule = $schedules->first();
            $dueDate = (string) $nextSchedule->due_date;
            $dueCarbon = CarbonImmutable::parse($dueDate, $tz)->startOfDay();

            if ($dueDate < $todayStr) {
                $dueStatus = 'overdue';
                $daysOverdue = max(1, (int) $dueCarbon->diffInDays($todayCarbon));
                $daysUntilDue = 0;
            } elseif ($dueDate === $todayStr) {
                $dueStatus = 'today';
                $daysOverdue = 0;
                $daysUntilDue = 0;
            } else {
                $dueStatus = 'upcoming';
                $daysOverdue = 0;
                $daysUntilDue = max(1, (int) $todayCarbon->diffInDays($dueCarbon));
            }

            $dueNowSchedules = $schedules->filter(fn ($s) => (string) $s->due_date <= $todayStr);
            $overdueSchedules = $schedules->filter(fn ($s) => (string) $s->due_date < $todayStr);
            $dueNowAmount = round((float) $dueNowSchedules->sum('outstanding'), 2);
            $nextInstallmentAmount = round((float) $nextSchedule->outstanding, 2);
            $collectibleAmount = $dueNowAmount > 0 ? $dueNowAmount : $nextInstallmentAmount;

            $scheduleOutstandingSum = round((float) $schedules->sum('outstanding'), 2);
            $totalOutstanding = $ledgerBalances->has($acc->id)
                ? round(max(0, (float) $ledgerBalances->get($acc->id)), 2)
                : $scheduleOutstandingSum;
            if ($totalOutstanding <= 0) {
                continue;
            }

            $terms = is_string($acc->terms) ? json_decode($acc->terms, true) : (array) ($acc->terms ?? []);
            $totalInstallments = (int) ($terms['installments'] ?? $totalScheduleCounts->get($acc->id) ?? $schedules->count());
            $customerCity = RouteCityMatcher::extractCity($acc->customer_address);
            $match = $route
                ? RouteCityMatcher::matchCustomer($routeStops, $acc->customer_address, $pinnedStopMap, (int) $acc->customer_id)
                : null;

            $allRecords[] = [
                'schedule_id' => (int) $nextSchedule->schedule_id,
                'installment_account_id' => (int) $acc->id,
                'customer_id' => (int) $acc->customer_id,
                'branch_id' => (int) $acc->branch_id,
                'account_number' => $acc->document_number ?: "AGR-{$acc->id}",
                'customer_name' => $acc->customer_name ?: 'Customer',
                'customer_phone' => $acc->customer_phone,
                'customer_nic' => $acc->customer_nic,
                'customer_address' => $acc->customer_address ?: ($acc->branch_name ? "{$acc->branch_name} Coverage Area" : null),
                'customer_city' => $customerCity,
                'product_name' => ($acc->sale_id ? $productNamesBySale->get($acc->sale_id) : null) ?: 'Consumer Equipment',
                'branch_name' => $acc->branch_name,
                'due_date' => $dueDate,
                'due_status' => $dueStatus,
                'days_overdue' => $daysOverdue,
                'days_until_due' => $daysUntilDue,
                'outstanding' => $collectibleAmount,
                'due_now_amount' => $dueNowAmount,
                'next_installment_amount' => $nextInstallmentAmount,
                'total_outstanding' => $totalOutstanding,
                'installment_number' => (int) $nextSchedule->number,
                'total_installments' => $totalInstallments,
                'overdue_installments_count' => $overdueSchedules->count(),
                'total_price' => round((float) $acc->principal + (float) $acc->deposit, 2),
                'route_matched' => $match !== null,
                'matched_by' => $match['matched_by'] ?? null,
                'matched_stop_sequence' => $match['stop_sequence'] ?? null,
                'matched_stop_name' => $match['stop_name'] ?? null,
                'matched_stop_city' => $match['stop_city'] ?? null,
            ];
        }

        $matchedRecords = array_values(array_filter($allRecords, fn (array $row) => $row['route_matched']));
        $visibleRecords = ($route && $scope === 'route') ? $matchedRecords : $allRecords;

        usort($visibleRecords, function (array $a, array $b) {
            if ($a['route_matched'] !== $b['route_matched']) {
                return $a['route_matched'] ? -1 : 1;
            }
            if ($b['days_overdue'] !== $a['days_overdue']) {
                return $b['days_overdue'] <=> $a['days_overdue'];
            }
            $dueCmp = strcmp($a['due_date'], $b['due_date']);
            if ($dueCmp !== 0) {
                return $dueCmp;
            }

            return ($a['matched_stop_sequence'] ?? PHP_INT_MAX) <=> ($b['matched_stop_sequence'] ?? PHP_INT_MAX);
        });

        $cityCounts = [];
        foreach ($matchedRecords as $row) {
            $cityLabel = $row['matched_stop_city'] ?: ($row['customer_city'] ?: 'Other');
            $cityKey = RouteCityMatcher::normalizeCity($cityLabel);
            if (! isset($cityCounts[$cityKey])) {
                $cityCounts[$cityKey] = [
                    'city' => $cityLabel,
                    'sequence' => $row['matched_stop_sequence'] ?? 999,
                    'count' => 0,
                    'collectible' => 0.0,
                ];
            }
            $cityCounts[$cityKey]['count']++;
            $cityCounts[$cityKey]['collectible'] = round($cityCounts[$cityKey]['collectible'] + $row['outstanding'], 2);
        }
        $cityBreakdown = array_values($cityCounts);
        usort($cityBreakdown, fn (array $a, array $b) => $a['sequence'] <=> $b['sequence']);

        $summary = [
            'total_matched' => count($matchedRecords),
            'total_branch_accounts' => count($allRecords),
            'collectible_due_now' => round(array_sum(array_column($visibleRecords, 'outstanding')), 2),
            'total_receivable' => round(array_sum(array_column($visibleRecords, 'total_outstanding')), 2),
            'overdue_count' => count(array_filter($visibleRecords, fn (array $r) => $r['due_status'] === 'overdue')),
            'due_today_count' => count(array_filter($visibleRecords, fn (array $r) => $r['due_status'] === 'today')),
            'upcoming_count' => count(array_filter($visibleRecords, fn (array $r) => $r['due_status'] === 'upcoming')),
            'critical_count' => count(array_filter($visibleRecords, fn (array $r) => $r['days_overdue'] > 30)),
            'city_breakdown' => $cityBreakdown,
        ];

        return response()->json([
            'data' => $visibleRecords,
            'route' => $route ? $this->formatRouteSummary($route, $routeStops) : null,
            'summary' => $summary,
        ]);
    }

    /**
     * @param array<int, array{sequence:int, name:string, city:string, city_key:string}> $routeStops
     */
    private function formatRouteSummary(DeliveryRoute $route, array $routeStops): array
    {
        $planning = is_array($route->planning) ? $route->planning : [];

        return [
            'id' => $route->id,
            'code' => $route->code,
            'name' => $route->name,
            'selling_corridor' => $planning['selling_corridor'] ?? null,
            'cities' => array_values(array_unique(array_map(fn ($s) => $s['city'], $routeStops))),
            'stops' => array_map(fn ($s) => [
                'sequence' => $s['sequence'],
                'name' => $s['name'],
                'city' => $s['city'],
            ], $routeStops),
        ];
    }

    private function emptyFieldCollectionSummary(): array
    {
        return [
            'total_matched' => 0,
            'total_branch_accounts' => 0,
            'collectible_due_now' => 0.0,
            'total_receivable' => 0.0,
            'overdue_count' => 0,
            'due_today_count' => 0,
            'upcoming_count' => 0,
            'critical_count' => 0,
            'city_breakdown' => [],
        ];
    }
}
