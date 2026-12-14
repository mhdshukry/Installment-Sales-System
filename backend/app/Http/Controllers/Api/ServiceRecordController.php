<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use App\Support\BranchAccess;
use App\Services\DocumentNumberService;
use App\Services\StockService;
use App\Support\Decimal;
use Carbon\Carbon;
use Illuminate\Validation\ValidationException;

class ServiceRecordController extends Controller
{
    public function index(Request $request)
    {
        Gate::authorize('service.view');
        $query = $this->scopedQuery($request);

        if ($request->filled('search')) {
            $search = '%' . trim($request->input('search')) . '%';
            $query->where(function ($q) use ($search) {
                $q->where('service_job_number', 'like', $search)
                  ->orWhere('customer_name', 'like', $search)
                  ->orWhere('customer_phone', 'like', $search)
                  ->orWhere('customer_nic', 'like', $search)
                  ->orWhere('serial_number', 'like', $search)
                  ->orWhere('product_name', 'like', $search)
                  ->orWhere('technician', 'like', $search);
            });
        }

        if ($request->filled('status') && $request->input('status') !== 'all') {
            $query->where('status', $request->input('status'));
        }

        if ($request->filled('service_type')) {
            $query->where('service_type', $request->input('service_type'));
        }

        $records = $query->orderByDesc('id')->paginate($request->integer('per_page', 50));

        // Format parts_replaced JSON
        $records->getCollection()->transform(function ($item) {
            if ($item->parts_replaced && is_string($item->parts_replaced)) {
                $item->parts_replaced = json_decode($item->parts_replaced, true);
            }
            return $item;
        });

        return response()->json($records);
    }

    public function show(Request $request, int $id)
    {
        Gate::authorize('service.view');
        $record = $this->scopedQuery($request)->where('id', $id)->first();
        if (!$record) {
            return response()->json(['message' => 'Service record not found'], 404);
        }

        if ($record->parts_replaced && is_string($record->parts_replaced)) {
            $record->parts_replaced = json_decode($record->parts_replaced, true);
        }

        return response()->json($record);
    }

    public function store(Request $request)
    {
        Gate::authorize('service.create');
        $data = $request->validate([
            'service_job_number' => 'nullable|string|max:50',
            'warranty_claim_number' => 'nullable|string|max:50',
            'warranty_number' => 'nullable|string|max:50',
            'warranty_id' => 'nullable|integer|exists:warranties,id',
            'customer_id' => 'nullable|integer',
            'installment_account_id' => 'nullable|integer|exists:installment_accounts,id',
            'sale_id' => 'nullable|integer|exists:sales,id',
            'inventory_location_id' => 'nullable|integer|exists:inventory_locations,id',
            'branch_id' => 'nullable|integer|exists:branches,id',
            'customer_name' => 'required|string|max:255',
            'customer_phone' => 'required|string|max:40',
            'customer_nic' => 'nullable|string|max:40',
            'customer_address' => 'nullable|string',
            'product_id' => 'nullable|integer',
            'product_name' => 'required|string|max:255',
            'brand_name' => 'nullable|string|max:255',
            'sku' => 'nullable|string|max:255',
            'serial_number' => 'required|string|max:100',
            'branch_name' => 'nullable|string|max:255',
            'service_type' => 'required|in:repair,maintenance,part_replacement,inspection_safety_check',
            'service_location' => 'required|in:in_house_workshop,customer_onsite,supplier_rma',
            'workshop_bay' => 'nullable|string|max:255',
            'technician' => 'required|string|max:255',
            'technician_phone' => 'nullable|string|max:255',
            'service_date' => 'required|date',
            'completed_date' => 'nullable|date',
            'customer_reported_issue' => 'required|string',
            'diagnostic_findings' => 'nullable|string',
            'action_taken' => 'nullable|string',
            'resolution' => 'nullable|string',
            'parts_replaced' => 'nullable|array',
            'labor_cost' => 'nullable|numeric|min:0|max:99999999|decimal:0,2',
            'parts_total_cost' => 'nullable|numeric|min:0|max:99999999|decimal:0,2',
            'discount_amount' => 'nullable|numeric|min:0|max:99999999|decimal:0,2',
            'net_total_cost' => 'nullable|numeric|min:0|max:99999999|decimal:0,2',
            'billing_type' => 'nullable|in:free_under_warranty,paid_by_customer,installment_billed',
            'payment_status' => 'nullable|in:settled,pending,waived',
            'status' => 'nullable|in:completed,in_progress,testing_bench,cancelled',
            'warranty_extended_months' => 'nullable|integer|min:0',
        ]);
        $branchId = $data['branch_id'] ?? $request->user()->branches()->value('branches.id');
        abort_unless($branchId, 422, 'A branch is required for a service record.');
        BranchAccess::ensure($request->user(), (int) $branchId);
        $data['branch_id'] = $branchId;
        $data = $this->calculateTotal($data);

        $parts = $data['parts_replaced'] ?? [];
        unset($data['parts_replaced']);

        $id = DB::transaction(function () use ($request, $data, $parts, $branchId) {
            $data['service_job_number'] = app(DocumentNumberService::class)->next((int) $branchId, 'SRV');
            $insertedId = DB::table('service_records')->insertGetId(array_merge($data, [
                'parts_replaced' => json_encode($parts),
                'customer_nic' => $data['customer_nic'] ?? 'N/A',
                'brand_name' => $data['brand_name'] ?? 'Generic',
                'sku' => $data['sku'] ?? 'SKU-SRV',
                'branch_name' => $data['branch_name'] ?? 'Colombo Main Hub',
                'billing_type' => $data['billing_type'] ?? 'free_under_warranty',
                'payment_status' => $data['payment_status'] ?? 'pending',
                'status' => $data['status'] ?? 'in_progress',
                'labor_cost' => $data['labor_cost'] ?? 0,
                'parts_total_cost' => $data['parts_total_cost'] ?? 0,
                'discount_amount' => $data['discount_amount'] ?? 0,
                'net_total_cost' => $data['net_total_cost'] ?? 0,
                'warranty_extended_months' => $data['warranty_extended_months'] ?? 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]));

            $record = DB::table('service_records')->where('id', $insertedId)->lockForUpdate()->first();
            if ($record) {
                $this->applyServiceSideEffects($request->user(), $record);
            }

            return $insertedId;
        }, 3);

        return response()->json($this->show($request, $id)->getData(), 201);
    }

    public function update(Request $request, int $id)
    {
        Gate::authorize('service.update');
        $existing = $this->scopedQuery($request)->where('id', $id)->first();
        if (!$existing) {
            return response()->json(['message' => 'Service record not found'], 404);
        }

        $data = $request->validate([
            'service_type' => 'sometimes|in:repair,maintenance,part_replacement,inspection_safety_check',
            'service_location' => 'sometimes|in:in_house_workshop,customer_onsite,supplier_rma',
            'workshop_bay' => 'nullable|string|max:255',
            'technician' => 'sometimes|string|max:255',
            'technician_phone' => 'nullable|string|max:255',
            'completed_date' => 'nullable|date',
            'customer_reported_issue' => 'sometimes|string',
            'diagnostic_findings' => 'nullable|string',
            'action_taken' => 'nullable|string',
            'resolution' => 'nullable|string',
            'parts_replaced' => 'nullable|array',
            'labor_cost' => 'nullable|numeric|min:0|max:99999999|decimal:0,2',
            'parts_total_cost' => 'nullable|numeric|min:0|max:99999999|decimal:0,2',
            'discount_amount' => 'nullable|numeric|min:0|max:99999999|decimal:0,2',
            'net_total_cost' => 'nullable|numeric|min:0|max:99999999|decimal:0,2',
            'billing_type' => 'sometimes|in:free_under_warranty,paid_by_customer,installment_billed',
            'payment_status' => 'sometimes|in:settled,pending,waived',
            'status' => 'sometimes|in:completed,in_progress,testing_bench,cancelled',
            'warranty_id' => 'nullable|integer|exists:warranties,id',
            'installment_account_id' => 'nullable|integer|exists:installment_accounts,id',
            'inventory_location_id' => 'nullable|integer|exists:inventory_locations,id',
            'warranty_extended_months' => 'nullable|integer|min:0',
        ]);

        $data = $this->calculateTotal($data, $existing);
        if (isset($data['parts_replaced'])) {
            $data['parts_replaced'] = json_encode($data['parts_replaced']);
        }
        $data['updated_at'] = now();

        DB::transaction(function () use ($request, $id, $data) {
            $this->scopedQuery($request)->where('id', $id)->update($data);
            $updated = DB::table('service_records')->where('id', $id)->lockForUpdate()->first();
            if ($updated) {
                $this->applyServiceSideEffects($request->user(), $updated);
            }
        }, 3);

        return response()->json($this->show($request, $id)->getData());
    }

    public function destroy(Request $request, int $id)
    {
        Gate::authorize('service.delete');
        $deleted = $this->scopedQuery($request)->where('id', $id)->delete();
        if (!$deleted) {
            return response()->json(['message' => 'Service record not found'], 404);
        }
        return response()->json(['message' => 'Service record deleted successfully']);
    }

    private function scopedQuery(Request $request)
    {
        $query = DB::table('service_records');
        if (! $request->user()->hasRole('Super Administrator')) {
            $query->whereIn('branch_id', $request->user()->branches()->select('branches.id'));
        }
        if ($request->filled('branch_id')) {
            $bId = $request->integer('branch_id');
            BranchAccess::ensure($request->user(), $bId);
            $query->where('branch_id', $bId);
        }
        return $query;
    }

    private function calculateTotal(array $data, ?object $existing = null): array
    {
        $labor = Decimal::scaled((string) ($data['labor_cost'] ?? $existing?->labor_cost ?? '0'));
        $parts = Decimal::scaled((string) ($data['parts_total_cost'] ?? $existing?->parts_total_cost ?? '0'));
        $discount = Decimal::scaled((string) ($data['discount_amount'] ?? $existing?->discount_amount ?? '0'));
        if ($discount > $labor + $parts) throw ValidationException::withMessages(['discount_amount' => 'Discount cannot exceed the service charges.']);
        $total = $labor + $parts - $discount;
        if (isset($data['net_total_cost']) && Decimal::scaled((string) $data['net_total_cost']) !== $total) {
            throw ValidationException::withMessages(['net_total_cost' => 'Total must equal labor plus parts minus discount.']);
        }
        $data['net_total_cost'] = Decimal::format($total);
        return $data;
    }

    private function applyServiceSideEffects($actor, object $record): void
    {
        if (! empty($record->warranty_claim_number)) {
            DB::table('warranty_claims')
                ->where('document_number', $record->warranty_claim_number)
                ->update([
                    'service_job_number' => $record->service_job_number,
                    'converted_to_service' => true,
                    'updated_at' => now(),
                ]);
        }

        if ($record->status !== 'completed') {
            return;
        }

        $updates = [];

        // 1. Deduct replacement parts from branch warehouse/showroom stock once
        if (! ($record->parts_deducted ?? false)) {
            $parts = is_string($record->parts_replaced)
                ? (json_decode($record->parts_replaced, true) ?: [])
                : (is_array($record->parts_replaced) ? $record->parts_replaced : []);

            $locationId = $record->inventory_location_id
                ?: DB::table('inventory_locations')
                    ->where('branch_id', $record->branch_id)
                    ->orderByRaw("CASE WHEN type = 'warehouse' THEN 0 ELSE 1 END")
                    ->value('id');

            $stockService = app(StockService::class);
            $deductedAny = false;

            foreach ($parts as $part) {
                if (! is_array($part)) {
                    continue;
                }
                $qty = (float) ($part['quantity'] ?? 0);
                if ($qty <= 0) {
                    continue;
                }
                $productId = isset($part['product_id']) ? (int) $part['product_id'] : null;
                if (! $productId && ! empty($part['part_code'])) {
                    $productId = DB::table('products')->where('sku', trim((string) $part['part_code']))->value('id');
                }
                if (! $productId) {
                    continue;
                }
                abort_unless($locationId, 422, 'An inventory location is required to deduct service parts.');
                $qtyScaled = Decimal::scaled((string) $qty, 3);
                $stockService->move(
                    $actor,
                    (int) $locationId,
                    (int) $productId,
                    -$qtyScaled,
                    'service',
                    'Service job ' . $record->service_job_number,
                    $record->service_job_number,
                    null,
                    (string) ($part['unit_cost'] ?? '0')
                );
                $deductedAny = true;
            }

            if ($deductedAny) {
                $updates['parts_deducted'] = true;
                if (! $record->inventory_location_id && $locationId) {
                    $updates['inventory_location_id'] = (int) $locationId;
                }
            }
        }

        // 2. Extend warranty expiry date when warranty_extended_months > 0 once
        $extendMonths = (int) ($record->warranty_extended_months ?? 0);
        if ($extendMonths > 0 && ! ($record->warranty_extended_applied ?? false)) {
            $warrantyQuery = DB::table('warranties as w')
                ->join('sale_items as si', 'si.id', '=', 'w.sale_item_id')
                ->join('sales as s', 's.id', '=', 'si.sale_id')
                ->where('s.branch_id', $record->branch_id)
                ->select('w.*');

            $warranty = null;
            if (! empty($record->warranty_id)) {
                $warranty = (clone $warrantyQuery)->where('w.id', $record->warranty_id)->first();
            }
            if (! $warranty && ! empty($record->warranty_number)) {
                $warranty = (clone $warrantyQuery)->where('w.document_number', $record->warranty_number)->first();
            }
            if (! $warranty && ! empty($record->serial_number)) {
                $warranty = (clone $warrantyQuery)->where('w.serial_number', $record->serial_number)->first();
            }

            if ($warranty) {
                $newEndsOn = Carbon::parse($warranty->ends_on)->addMonths($extendMonths)->toDateString();
                DB::table('warranties')->where('id', $warranty->id)->update([
                    'ends_on' => $newEndsOn,
                    'duration_months' => (int) ($warranty->duration_months ?? 12) + $extendMonths,
                    'extended_warranty' => true,
                    'updated_at' => now(),
                ]);
                $updates['warranty_extended_applied'] = true;
                if (! $record->warranty_id) {
                    $updates['warranty_id'] = $warranty->id;
                }
            }
        }

        // 3. Post installment_billed service charges onto receivable_ledger once
        $netScaled = Decimal::scaled((string) ($record->net_total_cost ?? '0'));
        if ($record->billing_type === 'installment_billed' && $netScaled > 0 && ! ($record->billing_posted ?? false)) {
            $accountId = $record->installment_account_id;
            if (! $accountId && ! empty($record->customer_id)) {
                $accountId = DB::table('installment_accounts')
                    ->where('customer_id', $record->customer_id)
                    ->where('branch_id', $record->branch_id)
                    ->whereIn('status', ['active', 'overdue'])
                    ->orderByDesc('id')
                    ->value('id');
            }
            abort_unless($accountId, 422, 'An active installment account is required for installment-billed service charges.');

            DB::table('receivable_ledger')->insert([
                'installment_account_id' => (int) $accountId,
                'debit' => Decimal::format($netScaled),
                'credit' => '0.00',
                'type' => 'service_charge',
                'created_at' => now(),
            ]);
            $updates['billing_posted'] = true;
            if (! $record->installment_account_id) {
                $updates['installment_account_id'] = (int) $accountId;
            }
        }

        if ($updates !== []) {
            $updates['updated_at'] = now();
            DB::table('service_records')->where('id', $record->id)->update($updates);
        }
    }
}
