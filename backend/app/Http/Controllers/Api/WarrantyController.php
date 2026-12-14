<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Services\AuditService;
use App\Services\DocumentNumberService;
use App\Support\BranchAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

class WarrantyController extends Controller
{
    private function saleForWarranty(Request $r, int $id)
    {
        $warranty = DB::table('warranties')->find($id);
        abort_unless($warranty, 404);
        $item = SaleItem::findOrFail($warranty->sale_item_id);
        $sale = Sale::findOrFail($item->sale_id);
        BranchAccess::ensure($r->user(), $sale->branch_id);

        return [$warranty, $sale];
    }

    public function index(Request $r)
    {
        Gate::authorize('warranties.view');
        $query = DB::table('warranties as w')
            ->join('sale_items as si', 'si.id', '=', 'w.sale_item_id')
            ->join('sales as s', 's.id', '=', 'si.sale_id')
            ->leftJoin('customers as c', 'c.id', '=', 's.customer_id')
            ->join('products as p', 'p.id', '=', 'si.product_id')
            ->leftJoin('brands as b', 'b.id', '=', 'p.brand_id')
            ->leftJoin('categories as cat', 'cat.id', '=', 'p.category_id')
            ->leftJoin('branches as br', 'br.id', '=', 's.branch_id');

        if (! $r->user()->hasRole('Super Administrator')) {
            $query->whereIn('s.branch_id', $r->user()->branches()->select('branches.id'));
        }
        if ($r->filled('branch_id')) {
            $bId = $r->integer('branch_id');
            BranchAccess::ensure($r->user(), $bId);
            $query->where('s.branch_id', $bId);
        }

        $records = $query->select(
            'w.id',
            'w.document_number',
            'w.serial_number',
            'w.starts_on as start_date',
            'w.ends_on as expiry_date',
            'w.terms as special_terms',
            'w.duration_months',
            'w.coverage_type',
            'w.covered_parts',
            'w.extended_warranty',
            'w.extended_fee',
            'w.created_at',
            's.id as sale_id',
            's.document_number as invoice_number',
            's.created_at as purchase_date',
            'c.id as customer_id',
            'c.name as customer_name',
            'c.phone as customer_phone',
            'c.identity_number as customer_nic',
            'c.address as customer_address',
            'p.id as product_id',
            'p.name as product_name',
            'p.sku',
            'b.name as brand_name',
            'cat.name as category_name',
            'br.name as branch_name'
        )->latest('w.id')->get();

        $today = now()->toDateString();
        $formatted = $records->map(function ($rec) use ($today) {
            $exp = $rec->expiry_date;
            $status = 'active';
            if ($rec->start_date > $today) {
                $status = 'pending';
            } elseif ($exp < $today) {
                $status = 'expired';
            } elseif ($exp <= now()->addDays(60)->toDateString()) {
                $status = 'expiring_soon';
            }

            $coveredParts = $rec->covered_parts;
            if (is_string($coveredParts)) {
                $coveredParts = json_decode($coveredParts, true);
            }
            if (empty($coveredParts)) {
                $coveredParts = [];
            }

            return [
                'id' => $rec->id,
                'warranty_number' => $rec->document_number,
                'serial_number' => $rec->serial_number,
                'customer_id' => $rec->customer_id,
                'customer_name' => $rec->customer_name ?? 'Walk-in Customer',
                'customer_phone' => $rec->customer_phone ?? '—',
                'customer_nic' => $rec->customer_nic ?? '—',
                'customer_address' => $rec->customer_address ?? '—',
                'invoice_number' => $rec->invoice_number,
                'purchase_date' => substr($rec->purchase_date, 0, 10),
                'branch_name' => $rec->branch_name ?? 'Main Branch',
                'product_id' => $rec->product_id,
                'product_name' => $rec->product_name,
                'brand_name' => $rec->brand_name ?? 'OEM',
                'category_name' => $rec->category_name ?? 'General',
                'sku' => $rec->sku,
                'duration_months' => (int) ($rec->duration_months ?? 24),
                'start_date' => $rec->start_date,
                'expiry_date' => $rec->expiry_date,
                'coverage_type' => $rec->coverage_type ?? 'comprehensive',
                'covered_parts' => $coveredParts,
                'extended_warranty' => (bool) ($rec->extended_warranty ?? false),
                'extended_fee' => (float) ($rec->extended_fee ?? 0),
                'special_terms' => $rec->special_terms,
                'registered_by' => 'Staff Officer',
                'status' => $status,
                'created_at' => $rec->created_at,
            ];
        });

        return response()->json($formatted);
    }

    public function show(Request $r, int $id)
    {
        Gate::authorize('warranties.view');
        [$warranty, $sale] = $this->saleForWarranty($r, $id);

        $item = SaleItem::with('product.brand', 'product.category')->findOrFail($warranty->sale_item_id);
        $customer = $sale->customer_id ? DB::table('customers')->find($sale->customer_id) : null;
        $branch = DB::table('branches')->find($sale->branch_id);

        $today = now()->toDateString();
        $status = 'active';
        if ($warranty->starts_on > $today) {
            $status = 'pending';
        } elseif ($warranty->ends_on < $today) {
            $status = 'expired';
        } elseif ($warranty->ends_on <= now()->addDays(60)->toDateString()) {
            $status = 'expiring_soon';
        }

        return response()->json([
            'id' => $warranty->id,
            'warranty_number' => $warranty->document_number,
            'serial_number' => $warranty->serial_number,
            'customer_id' => $customer?->id,
            'customer_name' => $customer?->name ?? 'Walk-in Customer',
            'customer_phone' => $customer?->phone ?? '—',
            'customer_nic' => $customer?->identity_number ?? '—',
            'customer_address' => $customer?->address ?? '—',
            'invoice_number' => $sale->document_number,
            'purchase_date' => substr($sale->created_at, 0, 10),
            'branch_name' => $branch?->name ?? 'Main Branch',
            'product_id' => $item->product_id,
            'product_name' => $item->product?->name ?? 'Product',
            'brand_name' => $item->product?->brand?->name ?? 'OEM',
            'category_name' => $item->product?->category?->name ?? 'General',
            'sku' => $item->product?->sku ?? '',
            'duration_months' => (int) $warranty->duration_months,
            'start_date' => $warranty->starts_on,
            'expiry_date' => $warranty->ends_on,
            'coverage_type' => $warranty->coverage_type,
            'covered_parts' => json_decode($warranty->covered_parts ?? '[]', true) ?: [],
            'extended_warranty' => (bool) $warranty->extended_warranty,
            'extended_fee' => (float) $warranty->extended_fee,
            'special_terms' => $warranty->terms,
            'registered_by' => 'Staff Officer',
            'status' => $status,
            'created_at' => $warranty->created_at,
        ]);
    }

    public function register(Request $r)
    {
        Gate::authorize('warranties.create');
        if (!$r->has('terms')) {
            $r->merge(['terms' => $r->input('special_terms', 'Standard official manufacturer warranty terms')]);
        }

        $data = $r->validate([
            'sale_item_id' => 'required|integer|exists:sale_items,id',
            'serial_number' => 'required|string|max:100|unique:warranties,serial_number',
            'starts_on' => 'required|date_format:Y-m-d',
            'ends_on' => 'required|date_format:Y-m-d|after_or_equal:starts_on',
            'terms' => 'required|string|min:3|max:4000',
            'duration_months' => 'sometimes|integer|min:1|max:65535',
            'coverage_type' => 'sometimes|string|max:50',
            'covered_parts' => 'sometimes|nullable|array|max:100',
            'covered_parts.*' => 'string|max:255',
            'extended_warranty' => 'sometimes|boolean',
            'extended_fee' => 'sometimes|numeric|min:0|max:99999999|decimal:0,2',
        ]);
        if (array_key_exists('covered_parts', $data)) $data['covered_parts'] = json_encode($data['covered_parts']);
        $item = SaleItem::findOrFail($data['sale_item_id']);
        $sale = Sale::findOrFail($item->sale_id);
        BranchAccess::ensure($r->user(), $sale->branch_id);
        if ($item->product->serial_tracked) {
            abort_unless(DB::table('product_serials')->where('number', $data['serial_number'])->where('product_id', $item->product_id)->where('sale_id', $sale->id)->where('status', 'sold')->exists(), 422, 'Serial number must belong to the selected sale.');
        }

        return DB::transaction(function () use ($r, $data, $sale) {
            $id = DB::table('warranties')->insertGetId($data + ['document_number' => app(DocumentNumberService::class)->next($sale->branch_id, 'WAR'), 'created_at' => now(), 'updated_at' => now()]);
            app(AuditService::class)->record($r->user()->id, $sale->branch_id, 'warranties.register', 'warranty', $id);

            return response()->json(['id' => $id], 201);
        });
    }

    private function claimsBaseQuery(Request $r)
    {
        $query = DB::table('warranty_claims as c')
            ->join('warranties as w', 'w.id', '=', 'c.warranty_id')
            ->join('sale_items as i', 'i.id', '=', 'w.sale_item_id')
            ->join('sales as s', 's.id', '=', 'i.sale_id')
            ->leftJoin('customers as cust', 'cust.id', '=', 's.customer_id')
            ->join('products as p', 'p.id', '=', 'i.product_id')
            ->leftJoin('brands as b', 'b.id', '=', 'p.brand_id')
            ->leftJoin('branches as br', 'br.id', '=', 's.branch_id');

        if (! $r->user()->hasRole('Super Administrator')) {
            $query->whereIn('s.branch_id', $r->user()->branches()->select('branches.id'));
        }
        if ($r->filled('branch_id')) {
            $bId = $r->integer('branch_id');
            BranchAccess::ensure($r->user(), $bId);
            $query->where('s.branch_id', $bId);
        }

        return $query->select(
            'c.id',
            'c.document_number as claim_document_number',
            'w.document_number as warranty_document_number',
            'c.reference',
            'c.warranty_id',
            'c.complaint as customer_complaint',
            'c.defect_category',
            'c.intake_condition',
            'c.accessories_received',
            'c.technician_notes',
            'c.service_location',
            'c.service_center_name',
            'c.service_order_ref',
            'c.assigned_technician',
            'c.estimated_completion_days',
            'c.resolution_type',
            'c.resolution_notes',
            'c.parts_replaced',
            'c.service_cost_covered',
            'c.resolved_date',
            'c.resolved_by',
            'c.service_job_number',
            'c.converted_to_service',
            'c.rejection_reason',
            'c.status',
            'c.created_at',
            'w.serial_number',
            's.document_number as invoice_number',
            'cust.id as customer_id',
            'cust.name as customer_name',
            'cust.phone as customer_phone',
            'cust.identity_number as customer_nic',
            'cust.address as customer_address',
            'p.id as product_id',
            'p.name as product_name',
            'b.name as brand_name',
            'br.name as branch_name'
        );
    }

    private function formatClaimRecord($c): array
    {
        $frontendStatus = match ($c->status) {
            'submitted', 'inspecting' => 'in_progress',
            'sent_to_supplier' => 'sent_to_supplier',
            'repaired', 'replaced', 'closed' => 'resolved',
            'rejected' => 'rejected',
            default => 'received',
        };

        $partsReplaced = $c->parts_replaced;
        if (is_string($partsReplaced)) {
            $partsReplaced = json_decode($partsReplaced, true);
        }

        return [
            'id' => $c->id,
            'warranty_id' => $c->warranty_id,
            'claim_number' => $c->claim_document_number,
            'warranty_number' => $c->warranty_document_number,
            'customer_id' => $c->customer_id,
            'customer_name' => $c->customer_name ?? 'Walk-in Customer',
            'customer_phone' => $c->customer_phone ?? '—',
            'customer_nic' => $c->customer_nic ?? '—',
            'customer_address' => $c->customer_address ?? '—',
            'branch_name' => $c->branch_name ?? 'Main Hub',
            'product_id' => $c->product_id,
            'product_name' => $c->product_name,
            'brand_name' => $c->brand_name ?? 'OEM',
            'serial_number' => $c->serial_number,
            'defect_category' => $c->defect_category ?? 'general_fault',
            'customer_complaint' => $c->customer_complaint,
            'intake_condition' => $c->intake_condition ?? 'Unit received for inspection',
            'accessories_received' => $c->accessories_received ?? 'Power cable and unit',
            'technician_notes' => $c->technician_notes ?? 'Technical diagnosis pending.',
            'service_location' => $c->service_location ?? 'in_house_workshop',
            'service_center_name' => $c->service_center_name,
            'service_order_ref' => $c->service_order_ref,
            'assigned_technician' => $c->assigned_technician ?? 'Service Tech',
            'estimated_completion_days' => (int) ($c->estimated_completion_days ?? 3),
            'resolution_type' => $c->resolution_type,
            'resolution_notes' => $c->resolution_notes,
            'parts_replaced' => $partsReplaced ?? [],
            'service_cost_covered' => (float) ($c->service_cost_covered ?? 0),
            'resolved_date' => $c->resolved_date,
            'resolved_by' => $c->resolved_by,
            'service_job_number' => $c->service_job_number ?? null,
            'converted_to_service' => (bool) ($c->converted_to_service ?? false),
            'rejection_reason' => $c->rejection_reason ?? null,
            'claim_date' => substr($c->created_at, 0, 10),
            'created_at' => $c->created_at,
            'status' => $frontendStatus,
        ];
    }

    public function claims(Request $r)
    {
        Gate::authorize('warranties.view');
        $records = $this->claimsBaseQuery($r)->orderByDesc('c.id')->get();

        return response()->json($records->map(fn ($c) => $this->formatClaimRecord($c)));
    }

    public function showClaim(Request $r, int $id)
    {
        Gate::authorize('warranties.view');
        $record = $this->claimsBaseQuery($r)->where('c.id', $id)->first();
        abort_unless($record, 404, 'Warranty claim not found.');

        return response()->json($this->formatClaimRecord($record));
    }

    public function claim(Request $r, int $id)
    {
        Gate::authorize('warranties.create');
        [$warranty, $sale] = $this->saleForWarranty($r, $id);
        abort_unless(now()->toDateString() >= $warranty->starts_on && now()->toDateString() <= $warranty->ends_on, 422, 'Warranty is outside its coverage period.');
        if (!$r->has('complaint')) {
            $r->merge(['complaint' => $r->input('customer_complaint', 'Customer reported issue')]);
        }
        $data = $r->validate(['complaint' => 'required|string|min:3|max:4000']);

        return DB::transaction(function () use ($r, $id, $sale, $data) {
            $claim = DB::table('warranty_claims')->insertGetId([
                'reference' => (string) Str::uuid(),
                'document_number' => app(DocumentNumberService::class)->next($sale->branch_id, 'CLM'),
                'warranty_id' => $id,
                'created_by' => $r->user()->id,
                'complaint' => $data['complaint'],
                'defect_category' => $r->input('defect_category', 'general_fault'),
                'intake_condition' => $r->input('intake_condition', 'Unit received for diagnosis'),
                'accessories_received' => $r->input('accessories_received', 'Unit and power accessories'),
                'technician_notes' => $r->input('technician_notes', 'Under active technical diagnosis.'),
                'service_location' => $r->input('service_location', 'in_house_workshop'),
                'service_center_name' => $r->input('service_center_name'),
                'service_order_ref' => $r->input('service_order_ref'),
                'assigned_technician' => $r->input('assigned_technician', 'Service Technician'),
                'estimated_completion_days' => (int) $r->input('estimated_completion_days', 3),
                'status' => 'submitted',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            app(AuditService::class)->record($r->user()->id, $sale->branch_id, 'warranties.claim', 'warranty_claim', $claim);

            return response()->json(['id' => $claim, 'status' => 'submitted'], 201);
        });
    }

    public function updateClaim(Request $r, int $id)
    {
        Gate::authorize('warranties.update');
        return DB::transaction(function () use ($r, $id) {
        $claim = DB::table('warranty_claims')->where('id', $id)->lockForUpdate()->first();
        abort_unless($claim, 404, 'Warranty claim not found');
        [, $sale] = $this->saleForWarranty($r, $claim->warranty_id);
        abort_if($claim->status === 'closed', 409, 'A closed claim cannot be edited.');
        $isRejectedConversionOnly = $claim->status === 'rejected'
            && $r->hasAny(['service_job_number', 'converted_to_service', 'resolution_notes', 'resolution_type', 'rejection_reason']);
        abort_if($claim->status === 'rejected' && ! $isRejectedConversionOnly, 409, 'A closed or rejected claim cannot be edited.');
        $data = $r->validate([
            'customer_complaint' => 'sometimes|string|min:3|max:4000', 'complaint' => 'sometimes|string|min:3|max:4000',
            'defect_category' => 'sometimes|nullable|string|max:255', 'intake_condition' => 'sometimes|nullable|string|max:4000',
            'accessories_received' => 'sometimes|nullable|string|max:4000', 'technician_notes' => 'sometimes|nullable|string|max:4000',
            'service_location' => 'sometimes|nullable|string|max:255', 'service_center_name' => 'sometimes|nullable|string|max:255',
            'service_order_ref' => 'sometimes|nullable|string|max:255', 'assigned_technician' => 'sometimes|nullable|string|max:255',
            'estimated_completion_days' => 'sometimes|nullable|integer|min:0|max:3650', 'resolution_type' => 'sometimes|nullable|string|max:255',
            'resolution_notes' => 'sometimes|nullable|string|max:4000', 'parts_replaced' => 'sometimes|nullable|array|max:100',
            'service_cost_covered' => 'sometimes|nullable|numeric|min:0|max:99999999|decimal:0,2',
            'resolved_date' => 'sometimes|nullable|date_format:Y-m-d', 'resolved_by' => 'sometimes|nullable|string|max:255',
            'service_job_number' => 'sometimes|nullable|string|max:64',
            'converted_to_service' => 'sometimes|boolean',
            'rejection_reason' => 'sometimes|nullable|string|max:4000',
        ]);
        if ($isRejectedConversionOnly) {
            $data = collect($data)->only(['service_job_number', 'converted_to_service', 'resolution_type', 'resolution_notes', 'rejection_reason'])->all();
        }
        $updateData = collect($data)->except(['customer_complaint', 'parts_replaced'])->all();
        if (array_key_exists('customer_complaint', $data)) $updateData['complaint'] = $data['customer_complaint'];
        if (array_key_exists('parts_replaced', $data)) $updateData['parts_replaced'] = json_encode($data['parts_replaced']);
        /* Previous direct assignments bypassed input validation.
        if ($r->has('customer_complaint') || $r->has('complaint')) {
            $updateData['complaint'] = $r->input('customer_complaint', $r->input('complaint'));
        }
        if ($r->has('defect_category')) $updateData['defect_category'] = $r->input('defect_category');
        if ($r->has('intake_condition')) $updateData['intake_condition'] = $r->input('intake_condition');
        if ($r->has('accessories_received')) $updateData['accessories_received'] = $r->input('accessories_received');
        if ($r->has('technician_notes')) $updateData['technician_notes'] = $r->input('technician_notes');
        if ($r->has('service_location')) $updateData['service_location'] = $r->input('service_location');
        if ($r->has('service_center_name')) $updateData['service_center_name'] = $r->input('service_center_name');
        if ($r->has('service_order_ref')) $updateData['service_order_ref'] = $r->input('service_order_ref');
        if ($r->has('assigned_technician')) $updateData['assigned_technician'] = $r->input('assigned_technician');
        if ($r->has('estimated_completion_days')) $updateData['estimated_completion_days'] = (int) $r->input('estimated_completion_days');
        if ($r->has('resolution_type')) $updateData['resolution_type'] = $r->input('resolution_type');
        if ($r->has('resolution_notes')) $updateData['resolution_notes'] = $r->input('resolution_notes');
        if ($r->has('parts_replaced')) $updateData['parts_replaced'] = is_array($r->input('parts_replaced')) ? json_encode($r->input('parts_replaced')) : $r->input('parts_replaced');
        if ($r->has('service_cost_covered')) $updateData['service_cost_covered'] = $r->input('service_cost_covered');
        if ($r->has('resolved_date')) $updateData['resolved_date'] = $r->input('resolved_date');
        if ($r->has('resolved_by')) $updateData['resolved_by'] = $r->input('resolved_by');

        */
        $updateData['updated_at'] = now();
        DB::table('warranty_claims')->where('id', $id)->update($updateData);
        app(AuditService::class)->record($r->user()->id, $sale->branch_id, 'warranties.claim_update', 'warranty_claim', $id, $data);

        return response()->json(['message' => 'Warranty claim updated successfully']);
        }, 3);
    }

    public function destroyClaim(Request $r, int $id)
    {
        Gate::authorize('warranties.update');
        $claim = DB::table('warranty_claims')->where('id', $id)->first();
        abort_unless($claim, 404, 'Warranty claim not found');
        $this->saleForWarranty($r, $claim->warranty_id);

        DB::transaction(function () use ($id) {
            DB::table('warranty_events')->where('warranty_claim_id', $id)->delete();
            DB::table('warranty_claims')->where('id', $id)->delete();
        });

        return response()->json(['message' => 'Warranty claim removed successfully']);
    }

    public function transition(Request $r, int $id)
    {
        Gate::authorize('warranties.update');

        $statusInput = $r->input('status');
        $status = match ($statusInput) {
            'in_progress' => 'inspecting',
            'resolved' => 'repaired',
            'received' => 'inspecting',
            default => $statusInput,
        };
        $r->merge(['status' => $status]);
        if (!$r->has('note') && $r->has('notes')) {
            $r->merge(['note' => $r->input('notes')]);
        }
        if (!$r->has('note') || empty($r->input('note'))) {
            $r->merge(['note' => 'Status updated to ' . $status]);
        }

        $data = $r->validate([
            'status' => 'required|in:inspecting,sent_to_supplier,repaired,replaced,rejected,closed',
            'note' => 'required|string|min:3|max:4000',
        ]);

        return DB::transaction(function () use ($r, $id, $data) {
            $claim = DB::table('warranty_claims')->where('id', $id)->lockForUpdate()->first();
            abort_unless($claim, 404);
            [, $sale] = $this->saleForWarranty($r, $claim->warranty_id);
            $next = [
                'submitted' => ['inspecting', 'sent_to_supplier', 'repaired', 'replaced', 'rejected'],
                'inspecting' => ['sent_to_supplier', 'repaired', 'replaced', 'rejected', 'closed'],
                'sent_to_supplier' => ['inspecting', 'repaired', 'replaced', 'rejected', 'closed'],
                'repaired' => ['closed', 'inspecting'],
                'replaced' => ['closed', 'inspecting'],
                'rejected' => ['closed', 'inspecting'],
                'closed' => ['inspecting'],
            ];
            abort_unless(in_array($data['status'], $next[$claim->status] ?? []), 409, 'Invalid warranty transition.');
            $claimUpdates = ['status' => $data['status'], 'updated_at' => now()];
            if ($data['status'] === 'rejected' && empty($claim->rejection_reason)) {
                $claimUpdates['rejection_reason'] = $r->input('rejection_reason', $data['note']);
            }
            if ($r->filled('service_job_number')) {
                $claimUpdates['service_job_number'] = (string) $r->input('service_job_number');
                $claimUpdates['converted_to_service'] = true;
            }
            DB::table('warranty_claims')->where('id', $id)->update($claimUpdates);
            DB::table('warranty_events')->insert(['warranty_claim_id' => $id, 'actor_id' => $r->user()->id, 'status' => $data['status'], 'note' => $data['note'], 'created_at' => now()]);
            app(AuditService::class)->record($r->user()->id, $sale->branch_id, 'warranties.status', 'warranty_claim', $id, $data);

            return response()->noContent();
        });
    }

    public function update(Request $r, int $id)
    {
        Gate::authorize('warranties.update');
        [$warranty, $sale] = $this->saleForWarranty($r, $id);
        $data = $r->validate([
            'serial_number' => 'sometimes|string|max:100',
            'starts_on' => 'sometimes|date_format:Y-m-d',
            'ends_on' => 'sometimes|date_format:Y-m-d|after_or_equal:starts_on',
            'terms' => 'sometimes|string|max:4000',
            'special_terms' => 'sometimes|nullable|string|max:4000',
            'duration_months' => 'sometimes|integer|min:1',
            'coverage_type' => 'sometimes|string|max:50',
            'covered_parts' => 'sometimes|nullable|array',
            'extended_warranty' => 'sometimes|boolean',
            'extended_fee' => 'sometimes|numeric|min:0',
        ]);
        abort_if(($data['ends_on'] ?? $warranty->ends_on) < ($data['starts_on'] ?? $warranty->starts_on), 422, 'Warranty end date cannot be before the start date.');
        if (isset($data['special_terms']) && !isset($data['terms'])) {
            $data['terms'] = $data['special_terms'];
        }
        unset($data['special_terms']);
        if (isset($data['covered_parts']) && is_array($data['covered_parts'])) {
            $data['covered_parts'] = json_encode($data['covered_parts']);
        }

        DB::table('warranties')->where('id', $id)->update($data + ['updated_at' => now()]);
        app(AuditService::class)->record($r->user()->id, $sale->branch_id, 'warranties.update', 'warranty', $id, $data);

        return response()->json(['message' => 'Warranty updated successfully']);
    }

    public function destroy(Request $r, int $id)
    {
        Gate::authorize('warranties.update');
        [$warranty, $sale] = $this->saleForWarranty($r, $id);
        DB::table('warranties')->where('id', $id)->delete();
        app(AuditService::class)->record($r->user()->id, $sale->branch_id, 'warranties.delete', 'warranty', $id);

        return response()->json(['message' => 'Warranty removed successfully']);
    }
}
