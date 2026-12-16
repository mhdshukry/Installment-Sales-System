<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Guarantor;
use App\Models\InstallmentScheme;
use App\Models\InstallmentSchemeVersion;
use App\Models\InventoryLocation;
use App\Models\PendingInstallmentSale;
use App\Services\AuditService;
use App\Services\DocumentNumberService;
use App\Services\OrderService;
use App\Services\SaleService;
use App\Support\BranchAccess;
use App\Support\Decimal;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class PendingInstallmentSaleController extends Controller
{
    private function canViewCustomerNic(Request $r): bool
    {
        $user = $r->user();

        return $user && (
            $user->hasAnyRole(['Super Administrator', 'Company Administrator', 'Branch Manager', 'Credit Analyst'])
            || $user->can('customers.view_identity_number')
            || $user->can('customers.update')
            || $user->can('installments.create')
            || $user->can('installments.view')
        );
    }

    private function resolveSchemeVersionId(int $inputId, int $userId): int
    {
        if (DB::table('installment_scheme_versions')->where('id', $inputId)->exists()) {
            return $inputId;
        }

        $latest = DB::table('installment_scheme_versions')
            ->where('installment_scheme_id', $inputId)
            ->orderByDesc('version')
            ->first();

        if ($latest) {
            return (int) $latest->id;
        }

        $scheme = InstallmentScheme::findOrFail($inputId);
        $version = InstallmentSchemeVersion::create([
            'installment_scheme_id' => $scheme->id,
            'version' => 1,
            'interest_method' => 'flat',
            'period_interest_rate' => '1.50',
            'installments' => 12,
            'frequency' => 'monthly',
            'minimum_deposit_percent' => '20.00',
            'created_by' => $userId,
        ]);

        return (int) $version->id;
    }

    private function authorizeRead(Request $r): void
    {
        $user = $r->user();
        abort_unless(
            $user && ($user->can('sales.view') || $user->can('sales.create')),
            403,
            'This action is unauthorized.'
        );
    }

    public function index(Request $r)
    {
        $this->authorizeRead($r);

        $perPage = max(1, min(100, (int) $r->query('per_page', 25)));
        $query = BranchAccess::query(PendingInstallmentSale::query(), $r->user())
            ->with([
                'customer',
                'branch',
                'inventoryLocation',
                'creator:id,name,email',
                'schemeVersion.scheme',
            ]);

        if ($r->filled('branch_id')) {
            $bId = $r->integer('branch_id');
            BranchAccess::ensure($r->user(), $bId);
            $query->where('branch_id', $bId);
        }

        if ($r->filled('search')) {
            $term = '%'.trim((string) $r->query('search')).'%';
            $query->where(function ($sub) use ($term) {
                $sub->where('reference', 'like', $term)
                    ->orWhereHas('customer', fn ($cq) => $cq
                        ->where('name', 'like', $term)
                        ->orWhere('phone', 'like', $term)
                        ->orWhere('identity_number', 'like', $term)
                    );
            });
        }

        $summaryRow = (clone $query)
            ->selectRaw('
                COUNT(*) as total_count,
                COALESCE(SUM(total_amount), 0) as total_amount,
                COALESCE(SUM(deposit_amount), 0) as total_deposit,
                SUM(CASE WHEN deposit_amount <= 0 THEN 1 ELSE 0 END) as zero_deposit_count
            ')
            ->first();

        $paginated = $query->latest('id')->paginate($perPage);
        if ($this->canViewCustomerNic($r)) {
            $paginated->getCollection()->each(function ($row) {
                $row->customer?->makeVisible(['identity_number', 'guarantor_nic']);
            });
        }

        $result = $paginated->toArray();
        $result['summary'] = [
            'total_count' => (int) ($summaryRow->total_count ?? 0),
            'total_amount' => (float) ($summaryRow->total_amount ?? 0),
            'total_deposit' => (float) ($summaryRow->total_deposit ?? 0),
            'zero_deposit_count' => (int) ($summaryRow->zero_deposit_count ?? 0),
        ];

        return $result;
    }

    public function show(Request $r, int $id)
    {
        $this->authorizeRead($r);

        $record = BranchAccess::query(PendingInstallmentSale::query(), $r->user())
            ->with([
                'customer',
                'branch',
                'inventoryLocation',
                'creator:id,name,email',
                'schemeVersion.scheme',
            ])
            ->findOrFail($id);

        if ($this->canViewCustomerNic($r)) {
            $record->customer?->makeVisible(['identity_number', 'guarantor_nic']);
        }

        return $record;
    }

    public function store(Request $r, AuditService $audit)
    {
        Gate::authorize('sales.create');
        Gate::authorize('installments.create');

        return $this->persist($r, null, $audit);
    }

    public function update(Request $r, int $id, AuditService $audit)
    {
        Gate::authorize('sales.create');
        Gate::authorize('installments.create');

        return $this->persist($r, $id, $audit);
    }

    private function persist(Request $r, ?int $id, AuditService $audit)
    {
        $data = $r->validate([
            'inventory_location_id' => 'required|integer|exists:inventory_locations,id',
            'customer_id' => 'required|integer|exists:customers,id',
            'quotation_id' => 'nullable|integer|exists:quotations,id',
            'installment_scheme_version_id' => 'required|integer|min:1',
            'first_due_date' => 'required|date_format:Y-m-d',
            'deposit_amount' => 'required|numeric|min:0|max:99999999|decimal:0,2',
            'order_discount' => 'sometimes|nullable|numeric|min:0|max:99999999|decimal:0,2',
            'tax_rate' => 'sometimes|nullable|numeric|min:0|max:1|decimal:0,4',
            'subtotal' => 'required|numeric|min:0|max:99999999|decimal:0,2',
            'total_amount' => 'required|numeric|min:0|max:99999999|decimal:0,2',
            'financed_amount' => 'required|numeric|min:0|max:99999999|decimal:0,2',
            'interest_amount' => 'required|numeric|min:0|max:99999999|decimal:0,2',
            'installment_amount' => 'required|numeric|min:0|max:99999999|decimal:0,2',
            'items' => 'required|array|min:1|max:100',
            'items.*.product_id' => 'required|integer|exists:products,id',
            'items.*.quantity' => 'required|numeric|gt:0|max:100000|decimal:0,3',
            'items.*.discount_percent' => 'sometimes|numeric|between:0,100|decimal:0,4',
            'items.*.is_free_gift' => 'sometimes|nullable|boolean',
            'items.*.promotion_id' => 'sometimes|nullable|integer',
            'items.*.promotion_code' => 'sometimes|nullable|string|max:50',
            'items.*.batch_id' => 'sometimes|nullable|integer|exists:product_batches,id',
            'items.*.batch_number' => 'sometimes|nullable|string|max:80',
            'guarantor_ids' => 'sometimes|array|max:2',
            'guarantor_ids.*' => 'integer|distinct|exists:guarantors,id',
            'payload' => 'required|array',
        ] + \App\Support\TrackingRules::for('items.*.tracking'));

        $user = $r->user();
        $location = InventoryLocation::with('warehouse')->findOrFail($data['inventory_location_id']);
        BranchAccess::ensure($user, (int) $location->branch_id);
        abort_if(
            $location->type !== 'warehouse' || ($location->warehouse && $location->warehouse->isReserveWarehouse()),
            422,
            'POS installment sales must be staged from a Showroom, not directly from a reserve Warehouse.'
        );

        $customer = Customer::findOrFail($data['customer_id']);
        abort_unless(
            BranchAccess::sameCompanyEligible($user, (int) $location->branch_id, (int) $customer->branch_id)
                && $customer->active
                && ! $customer->blocked,
            422,
            'Customer is not eligible at this branch.'
        );

        if (! empty($data['guarantor_ids'])) {
            $guarantorIds = array_values(array_unique(array_map('intval', $data['guarantor_ids'])));
            $guarantors = Guarantor::whereIn('id', $guarantorIds)->get(['id', 'branch_id']);
            $validCount = $guarantors->filter(
                fn ($g) => BranchAccess::sameCompanyEligible($user, (int) $location->branch_id, (int) $g->branch_id)
            )->count();
            abort_unless($validCount === count($guarantorIds), 422, 'Guarantor belongs to another branch.');
        }

        $schemeVersionId = $this->resolveSchemeVersionId((int) $data['installment_scheme_version_id'], $user->id);

        $mergedPayload = $data['payload'];
        $mergedPayload['items'] = $data['items'];
        $mergedPayload['guarantor_ids'] = $data['guarantor_ids'] ?? ($mergedPayload['guarantor_ids'] ?? []);

        return DB::transaction(function () use ($id, $user, $location, $data, $schemeVersionId, $mergedPayload, $audit) {
            if ($id !== null) {
                $record = PendingInstallmentSale::whereKey($id)->lockForUpdate()->firstOrFail();
                BranchAccess::ensure($user, (int) $record->branch_id);
                $record->update([
                    'branch_id' => $location->branch_id,
                    'inventory_location_id' => $location->id,
                    'customer_id' => $data['customer_id'],
                    'updated_by' => $user->id,
                    'quotation_id' => $data['quotation_id'] ?? $record->quotation_id,
                    'installment_scheme_version_id' => $schemeVersionId,
                    'first_due_date' => $data['first_due_date'],
                    'deposit_amount' => Decimal::format(Decimal::scaled((string) $data['deposit_amount'])),
                    'order_discount' => Decimal::format(Decimal::scaled((string) ($data['order_discount'] ?? '0'))),
                    'tax_rate' => $data['tax_rate'] ?? 0,
                    'subtotal' => Decimal::format(Decimal::scaled((string) $data['subtotal'])),
                    'total_amount' => Decimal::format(Decimal::scaled((string) $data['total_amount'])),
                    'financed_amount' => Decimal::format(Decimal::scaled((string) $data['financed_amount'])),
                    'interest_amount' => Decimal::format(Decimal::scaled((string) $data['interest_amount'])),
                    'installment_amount' => Decimal::format(Decimal::scaled((string) $data['installment_amount'])),
                    'payload' => $mergedPayload,
                ]);
                $audit->record($user->id, $location->branch_id, 'pending_installment_sales.update', 'pending_installment_sale', $record->id);

                return response()->json($record->load(['customer', 'branch', 'inventoryLocation', 'creator:id,name,email', 'schemeVersion.scheme']));
            }

            $reference = app(DocumentNumberService::class)->next($location->branch_id, 'PND');
            $record = PendingInstallmentSale::create([
                'reference' => $reference,
                'branch_id' => $location->branch_id,
                'inventory_location_id' => $location->id,
                'customer_id' => $data['customer_id'],
                'created_by' => $user->id,
                'quotation_id' => $data['quotation_id'] ?? null,
                'installment_scheme_version_id' => $schemeVersionId,
                'first_due_date' => $data['first_due_date'],
                'deposit_amount' => Decimal::format(Decimal::scaled((string) $data['deposit_amount'])),
                'order_discount' => Decimal::format(Decimal::scaled((string) ($data['order_discount'] ?? '0'))),
                'tax_rate' => $data['tax_rate'] ?? 0,
                'subtotal' => Decimal::format(Decimal::scaled((string) $data['subtotal'])),
                'total_amount' => Decimal::format(Decimal::scaled((string) $data['total_amount'])),
                'financed_amount' => Decimal::format(Decimal::scaled((string) $data['financed_amount'])),
                'interest_amount' => Decimal::format(Decimal::scaled((string) $data['interest_amount'])),
                'installment_amount' => Decimal::format(Decimal::scaled((string) $data['installment_amount'])),
                'payload' => $mergedPayload,
            ]);

            $audit->record($user->id, $location->branch_id, 'pending_installment_sales.create', 'pending_installment_sale', $record->id, [
                'reference' => $record->reference,
                'total_amount' => $record->total_amount,
                'deposit_amount' => $record->deposit_amount,
            ]);

            return response()->json($record->load(['customer', 'branch', 'inventoryLocation', 'creator:id,name,email', 'schemeVersion.scheme']), 201);
        });
    }

    public function destroy(Request $r, int $id, AuditService $audit)
    {
        Gate::authorize('sales.create');

        return DB::transaction(function () use ($r, $id, $audit) {
            $record = PendingInstallmentSale::whereKey($id)->lockForUpdate()->firstOrFail();
            BranchAccess::ensure($r->user(), (int) $record->branch_id);

            $audit->record($r->user()->id, $record->branch_id, 'pending_installment_sales.delete', 'pending_installment_sale', $record->id, [
                'reference' => $record->reference,
            ]);

            $record->delete();

            return response()->noContent();
        });
    }

    public function confirm(Request $r, int $id, SaleService $saleService, OrderService $orderService, AuditService $audit)
    {
        $actor = $r->user();
        abort_unless(
            $actor && ($actor->can('sales.create') || $actor->can('collections.create')),
            403,
            'This action is unauthorized.'
        );
        Gate::authorize('installments.create');

        $data = $r->validate([
            'idempotency_key' => 'required|uuid',
            'first_due_date' => 'nullable|date_format:Y-m-d|after_or_equal:today',
            'payments' => 'present|array|max:10',
            'payments.*.amount' => 'required|numeric|gt:0|max:99999999|decimal:0,2',
            'payments.*.method' => 'required|in:cash,card,bank_transfer,cheque',
            'payments.*.external_reference' => 'nullable|string|max:255',
        ]);

        return DB::transaction(function () use ($r, $id, $data, $saleService, $orderService, $audit) {
            $user = $r->user();
            $pending = PendingInstallmentSale::whereKey($id)->lockForUpdate()->firstOrFail();
            BranchAccess::ensure($user, (int) $pending->branch_id);

            $expectedDepositCents = Decimal::scaled((string) $pending->deposit_amount);
            $collectedCents = 0;
            foreach ($data['payments'] as $payment) {
                $collectedCents += Decimal::scaled((string) $payment['amount']);
            }
            if ($collectedCents !== $expectedDepositCents) {
                throw ValidationException::withMessages([
                    'payments' => 'Collected amount must match the staged deposit of '.Decimal::format($expectedDepositCents).'.',
                ]);
            }

            $payload = $pending->payload ?? [];
            $items = $payload['items'] ?? [];
            abort_if(empty($items), 422, 'Pending installment sale has no line items.');

            $storedDueDate = $pending->first_due_date?->format('Y-m-d') ?? now()->toDateString();
            $today = now()->toDateString();
            $effectiveDueDate = $data['first_due_date'] ?? ($storedDueDate < $today ? $today : $storedDueDate);

            $salePayload = [
                'inventory_location_id' => (int) $pending->inventory_location_id,
                'customer_id' => (int) $pending->customer_id,
                'sale_type' => 'installment',
                'installment_scheme_version_id' => (int) $pending->installment_scheme_version_id,
                'first_due_date' => $effectiveDueDate,
                'idempotency_key' => $data['idempotency_key'],
                'order_discount' => (string) $pending->order_discount,
                'tax_rate' => (string) $pending->tax_rate,
                'items' => $items,
                'guarantor_ids' => $payload['guarantor_ids'] ?? [],
                'payments' => $data['payments'],
            ];

            $result = null;
            if (! empty($pending->quotation_id)) {
                $quotation = DB::table('quotations')->where('id', $pending->quotation_id)->first();
                if ($quotation && in_array($quotation->status, ['issued', 'draft'], true)) {
                    $result = $orderService->convert($user, 'quotations', (int) $pending->quotation_id, $salePayload);
                }
            }
            if ($result === null) {
                $result = $saleService->post($user, $salePayload);
            }

            $audit->record($user->id, $pending->branch_id, 'pending_installment_sales.confirm', 'pending_installment_sale', $pending->id, [
                'pending_reference' => $pending->reference,
                'sale_id' => $result['id'] ?? null,
                'deposit_collected' => Decimal::format($collectedCents),
            ]);

            $pending->delete();

            return response()->json($result, 201);
        });
    }
}
