<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Staff;
use App\Models\Trip;
use App\Models\Vehicle;
use App\Services\AuditService;
use App\Services\IdempotencyService;
use App\Support\BranchAccess;
use App\Support\Decimal;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class OperationsController extends Controller
{
    private function scoped(Request $r, string $table)
    {
        $query = DB::table($table);
        if (! $r->user()->hasRole('Super Administrator')) {
            $query->whereIn('branch_id', $r->user()->branches()->select('branches.id'));
        }

        return $query;
    }

    public function expenses(Request $r)
    {
        Gate::authorize('expenses.view');

        $query = DB::table('expenses as e')
            ->leftJoin('expense_categories as ec', 'ec.id', '=', 'e.expense_category_id')
            ->leftJoin('branches as b', 'b.id', '=', 'e.branch_id')
            ->leftJoin('trips as t', 't.id', '=', 'e.trip_id')
            ->leftJoin('vehicles as vt', 'vt.id', '=', 't.vehicle_id')
            ->leftJoin('vehicles as ve', 've.id', '=', 'e.vehicle_id')
            ->leftJoin('users as u_creator', 'u_creator.id', '=', 'e.created_by')
            ->leftJoin('users as u_approver', 'u_approver.id', '=', 'e.approved_by');

        if (! $r->user()->hasRole('Super Administrator')) {
            $query->whereIn('e.branch_id', $r->user()->branches()->select('branches.id'));
        }

        if ($r->filled('status')) {
            $query->where('e.status', $r->input('status'));
        }

        if ($r->filled('category_id') || $r->filled('expense_category_id')) {
            $catId = $r->input('category_id') ?: $r->input('expense_category_id');
            $query->where('e.expense_category_id', $catId);
        }

        if ($r->filled('branch_id')) {
            $bId = (int) $r->input('branch_id');
            BranchAccess::ensure($r->user(), $bId);
            $query->where('e.branch_id', $bId);
        }

        if ($r->filled('search')) {
            $search = '%' . $r->input('search') . '%';
            $query->where(function ($q) use ($search) {
                $q->where('e.reference', 'like', $search)
                  ->orWhere('e.description', 'like', $search)
                  ->orWhere('e.payee', 'like', $search)
                  ->orWhere('ec.name', 'like', $search)
                  ->orWhere('ec.code', 'like', $search);
            });
        }

        if ($r->filled('start_date')) {
            $query->whereDate('e.expense_date', '>=', $r->input('start_date'));
        }
        if ($r->filled('end_date')) {
            $query->whereDate('e.expense_date', '<=', $r->input('end_date'));
        }

        $records = $query->select(
            'e.*',
            'ec.name as category_name',
            'ec.code as category_code',
            'ec.gl_code as gl_code',
            'ec.monthly_budget_cap as monthly_budget_cap',
            'b.name as branch_name',
            't.reference as trip_number',
            DB::raw('COALESCE(ve.registration_number, vt.registration_number) as vehicle_reg'),
            'u_creator.name as created_by_name',
            'u_approver.name as approved_by_name'
        )->latest('e.id')->paginate($r->integer('per_page', 50));

        $records->getCollection()->transform(function ($item) {
            $item->category = $item->category_name ?? 'General Expense';
            $item->date = $item->expense_date;
            return $item;
        });

        return response()->json($records);
    }

    public function showExpense(Request $r, int $id)
    {
        Gate::authorize('expenses.view');

        $expense = DB::table('expenses as e')
            ->leftJoin('expense_categories as ec', 'ec.id', '=', 'e.expense_category_id')
            ->leftJoin('branches as b', 'b.id', '=', 'e.branch_id')
            ->leftJoin('trips as t', 't.id', '=', 'e.trip_id')
            ->leftJoin('vehicles as vt', 'vt.id', '=', 't.vehicle_id')
            ->leftJoin('vehicles as ve', 've.id', '=', 'e.vehicle_id')
            ->leftJoin('users as u_creator', 'u_creator.id', '=', 'e.created_by')
            ->leftJoin('users as u_approver', 'u_approver.id', '=', 'e.approved_by')
            ->where('e.id', $id)
            ->select(
                'e.*',
                'ec.name as category_name',
                'ec.code as category_code',
                'ec.gl_code as gl_code',
                'ec.monthly_budget_cap as monthly_budget_cap',
                'b.name as branch_name',
                't.reference as trip_number',
                DB::raw('COALESCE(ve.registration_number, vt.registration_number) as vehicle_reg'),
                'u_creator.name as created_by_name',
                'u_approver.name as approved_by_name'
            )
            ->first();

        abort_unless($expense, 404, 'Expense voucher not found.');
        BranchAccess::ensure($r->user(), $expense->branch_id);

        $expense->category = $expense->category_name ?? 'General Expense';
        $expense->date = $expense->expense_date;

        return response()->json($expense);
    }

    public function expense(Request $r, IdempotencyService $keys)
    {
        Gate::authorize('expenses.create');

        // Resolve branch_id if missing
        if (!$r->has('branch_id')) {
            if ($r->filled('branch_name')) {
                $b = DB::table('branches')->where('name', 'like', '%' . $r->input('branch_name') . '%')->first();
                if ($b) $r->merge(['branch_id' => $b->id]);
            }
            if (!$r->has('branch_id')) {
                $b = $r->user()->branches()->first() ?? DB::table('branches')->first();
                if ($b) $r->merge(['branch_id' => $b->id]);
            }
        }

        // Support category_id param as expense_category_id
        if ($r->filled('category_id') && !$r->has('expense_category_id')) {
            $r->merge(['expense_category_id' => (int) $r->input('category_id')]);
        }

        // Resolve expense_category_id if missing
        if (!$r->has('expense_category_id')) {
            $catName = $r->input('category', 'Vehicle Fuel & Tolls');
            $c = DB::table('expense_categories')->where('name', 'like', '%' . $catName . '%')->first();
            if (!$c) {
                $catId = DB::table('expense_categories')->insertGetId([
                    'name' => $catName,
                    'code' => 'EXP-' . Str::upper(Str::slug(substr($catName, 0, 8))),
                    'monthly_budget_cap' => 100000.00,
                    'active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $r->merge(['expense_category_id' => $catId]);
            } else {
                $r->merge(['expense_category_id' => $c->id]);
            }
        }

        // Resolve vehicle_id from vehicle_reg or vehicle string if provided (scoped to branch when supplied)
        if (!$r->has('vehicle_id')) {
            $vReg = $r->input('vehicle_reg') ?: $r->input('vehicle');
            if ($vReg) {
                $vehQuery = DB::table('vehicles')->where('registration_number', 'like', '%' . trim($vReg) . '%');
                if ($r->filled('branch_id')) {
                    $vehQuery->where('branch_id', (int) $r->input('branch_id'));
                }
                $veh = $vehQuery->first();
                if ($veh) $r->merge(['vehicle_id' => $veh->id]);
            }
        }

        // Resolve receipt file upload privately if present
        $receiptUrl = $r->input('receipt_url');
        if ($r->hasFile('receipt')) {
            $r->validate(['receipt' => 'file|mimes:jpg,jpeg,png,webp,pdf|max:10240']);
            $file = $r->file('receipt');
            $ext = strtolower($file->extension() ?: $file->getClientOriginalExtension() ?: 'bin');
            $filename = 'receipt_' . time() . '_' . Str::random(8) . '.' . $ext;
            Storage::disk('local')->putFileAs('expense-receipts', $file, $filename);
            $receiptUrl = '/api/v1/expenses/receipts/' . $filename;
            $r->merge(['receipt_url' => $receiptUrl]);
        }

        if (!$r->has('idempotency_key')) {
            $r->merge(['idempotency_key' => (string) Str::uuid()]);
        }
        if (!$r->has('method')) {
            $r->merge(['method' => 'cash']);
        }
        if (!$r->has('expense_date')) {
            $r->merge(['expense_date' => $r->input('date', now()->toDateString())]);
        }

        $data = $r->validate([
            'branch_id' => 'required|integer|exists:branches,id',
            'expense_category_id' => 'required|integer|exists:expense_categories,id',
            'trip_id' => 'nullable|integer|exists:trips,id',
            'vehicle_id' => 'nullable|integer|exists:vehicles,id',
            'amount' => 'required|numeric|gt:0|max:99999999|decimal:0,2',
            'method' => 'required|in:cash,card,bank_transfer,cheque,petty_cash',
            'expense_date' => 'required|date_format:Y-m-d|before_or_equal:today',
            'payee' => 'nullable|string|max:255',
            'receipt_url' => 'nullable|string|max:500',
            'description' => 'required|string|min:3|max:2000',
            'idempotency_key' => 'required|uuid',
        ]);

        BranchAccess::ensure($r->user(), $data['branch_id']);
        if (! empty($data['trip_id'])) {
            abort_unless(Trip::findOrFail($data['trip_id'])->branch_id === (int) $data['branch_id'], 422, 'Trip belongs to another branch.');
        }
        if (! empty($data['vehicle_id'])) {
            abort_unless(Vehicle::findOrFail($data['vehicle_id'])->branch_id === (int) $data['branch_id'], 422, 'Vehicle belongs to another branch.');
        }

        return response()->json($keys->run($r->user(), 'expenses.create', $data['idempotency_key'], $data, function () use ($r, $data) {
            $row = collect($data)->except('idempotency_key')->all();
            $row['amount'] = Decimal::format(Decimal::scaled((string) $row['amount']));
            $id = DB::table('expenses')->insertGetId($row + [
                'reference' => 'EXP-' . date('Ymd') . '-' . Str::upper(Str::random(4)),
                'created_by' => $r->user()->id,
                'status' => 'pending',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            app(AuditService::class)->record($r->user()->id, $data['branch_id'], 'expenses.create', 'expense', $id);

            return (array) DB::table('expenses')->find($id);
        }), 201);
    }

    public function updateExpense(Request $r, int $id)
    {
        Gate::authorize('expenses.update');
        $expense = DB::table('expenses')->where('id', $id)->first();
        abort_unless($expense, 404, 'Expense not found');
        BranchAccess::ensure($r->user(), $expense->branch_id);
        abort_unless($expense->status === 'pending', 409, 'Approved expenses are immutable; use a reversal workflow.');

        $validated = $r->validate([
            'branch_id' => 'sometimes|integer|exists:branches,id',
            'expense_category_id' => 'sometimes|integer|exists:expense_categories,id',
            'category_id' => 'sometimes|integer|exists:expense_categories,id',
            'category' => 'sometimes|string|max:255',
            'trip_id' => 'nullable|integer|exists:trips,id',
            'vehicle_id' => 'nullable|integer|exists:vehicles,id',
            'vehicle_reg' => 'nullable|string|max:60',
            'vehicle' => 'nullable|string|max:60',
            'amount' => 'sometimes|numeric|gt:0|max:99999999|decimal:0,2',
            'method' => 'sometimes|in:cash,card,bank_transfer,cheque,petty_cash',
            'expense_date' => 'sometimes|date_format:Y-m-d|before_or_equal:today',
            'date' => 'sometimes|date_format:Y-m-d|before_or_equal:today',
            'payee' => 'nullable|string|max:255',
            'receipt_url' => 'nullable|string|max:500',
            'description' => 'sometimes|string|min:3|max:2000',
        ]);

        if (isset($validated['branch_id'])) {
            BranchAccess::ensure($r->user(), (int) $validated['branch_id']);
        }
        $targetBranchId = (int) ($validated['branch_id'] ?? $expense->branch_id);
        if (! empty($validated['trip_id'])) {
            abort_unless(Trip::findOrFail($validated['trip_id'])->branch_id === $targetBranchId, 422, 'Trip belongs to another branch.');
        }
        if (! empty($validated['vehicle_id'])) {
            abort_unless(Vehicle::findOrFail($validated['vehicle_id'])->branch_id === $targetBranchId, 422, 'Vehicle belongs to another branch.');
        }

        $updates = [];
        if (isset($validated['amount'])) {
            $updates['amount'] = Decimal::format(Decimal::scaled((string) $validated['amount']));
        }
        if (array_key_exists('description', $validated)) {
            $updates['description'] = $validated['description'];
        }
        if (array_key_exists('payee', $validated)) {
            $updates['payee'] = $validated['payee'];
        }
        if (isset($validated['method'])) {
            $updates['method'] = $validated['method'];
        }
        if (! empty($validated['expense_date']) || ! empty($validated['date'])) {
            $updates['expense_date'] = $validated['expense_date'] ?? $validated['date'];
        }
        if (isset($validated['branch_id'])) {
            $updates['branch_id'] = (int) $validated['branch_id'];
        }
        if (! empty($validated['category_id']) || ! empty($validated['expense_category_id'])) {
            $updates['expense_category_id'] = (int) ($validated['category_id'] ?? $validated['expense_category_id']);
        } elseif (! empty($validated['category'])) {
            $cat = DB::table('expense_categories')->where('name', $validated['category'])->first();
            if ($cat) {
                $updates['expense_category_id'] = $cat->id;
            }
        }

        if (array_key_exists('vehicle_id', $validated)) {
            $updates['vehicle_id'] = $validated['vehicle_id'] ? (int) $validated['vehicle_id'] : null;
        } elseif (! empty($validated['vehicle_reg']) || ! empty($validated['vehicle'])) {
            $vReg = $validated['vehicle_reg'] ?? $validated['vehicle'];
            $veh = DB::table('vehicles')->where('branch_id', $targetBranchId)->where('registration_number', 'like', '%' . trim($vReg) . '%')->first();
            if ($veh) {
                $updates['vehicle_id'] = $veh->id;
            }
        }

        if ($r->hasFile('receipt')) {
            $r->validate(['receipt' => 'file|mimes:jpg,jpeg,png,webp,pdf|max:10240']);
            $this->deleteStoredReceipt($expense->receipt_url ?? null);
            $file = $r->file('receipt');
            $ext = strtolower($file->extension() ?: $file->getClientOriginalExtension() ?: 'bin');
            $filename = 'receipt_' . time() . '_' . Str::random(8) . '.' . $ext;
            Storage::disk('local')->putFileAs('expense-receipts', $file, $filename);
            $updates['receipt_url'] = '/api/v1/expenses/receipts/' . $filename;
        } elseif ($r->has('receipt_url')) {
            $nextUrl = $validated['receipt_url'] ?? null;
            if ($nextUrl !== ($expense->receipt_url ?? null)) {
                $this->deleteStoredReceipt($expense->receipt_url ?? null);
            }
            $updates['receipt_url'] = $nextUrl;
        }

        if (! empty($updates)) {
            $updates['updated_at'] = now();
            DB::table('expenses')->where('id', $id)->update($updates);
        }

        return response()->json(DB::table('expenses')->find($id));
    }

    public function uploadReceipt(Request $r)
    {
        Gate::authorize('expenses.create');
        $r->validate([
            'receipt' => 'required|file|mimes:jpg,jpeg,png,webp,pdf|max:10240',
        ]);

        $file = $r->file('receipt');
        $ext = strtolower($file->extension() ?: $file->getClientOriginalExtension() ?: 'bin');
        $filename = 'receipt_' . time() . '_' . Str::random(8) . '.' . $ext;
        Storage::disk('local')->putFileAs('expense-receipts', $file, $filename);

        return response()->json([
            'url' => '/api/v1/expenses/receipts/' . $filename,
            'filename' => $file->getClientOriginalName(),
        ], 201);
    }

    public function showReceipt(Request $r, string $filename)
    {
        Gate::authorize('expenses.view');
        if (! preg_match('/^[A-Za-z0-9_]+\.(png|jpe?g|webp|pdf)$/i', $filename)) {
            abort(404);
        }

        $relativePath = 'expense-receipts/' . $filename;
        if (Storage::disk('local')->exists($relativePath)) {
            return Storage::disk('local')->response($relativePath, $filename);
        }

        $legacyPath = public_path('receipts/' . $filename);
        if (is_file($legacyPath)) {
            return response()->file($legacyPath);
        }

        abort(404);
    }

    private function deleteStoredReceipt(?string $receiptUrl): void
    {
        if (! $receiptUrl) {
            return;
        }
        $apiPrefix = '/api/v1/expenses/receipts/';
        if (str_starts_with($receiptUrl, $apiPrefix)) {
            $name = basename(substr($receiptUrl, strlen($apiPrefix)));
            if (preg_match('/^[A-Za-z0-9_]+\.(png|jpe?g|webp|pdf)$/i', $name)) {
                Storage::disk('local')->delete('expense-receipts/' . $name);
            }
            return;
        }
        if (str_starts_with($receiptUrl, '/receipts/')) {
            $name = basename($receiptUrl);
            $path = public_path('receipts/' . $name);
            if (preg_match('/^[A-Za-z0-9_]+\.(png|jpe?g|webp|pdf)$/i', $name) && is_file($path)) {
                @unlink($path);
            }
        }
    }

    public function deleteExpense(Request $r, int $id)
    {
        Gate::authorize('expenses.update');
        $expense = DB::table('expenses')->where('id', $id)->first();
        abort_unless($expense, 404, 'Expense not found');
        BranchAccess::ensure($r->user(), $expense->branch_id);
        abort_unless($expense->status === 'pending', 409, 'Approved expenses are immutable; use a reversal workflow.');

        $this->deleteStoredReceipt($expense->receipt_url ?? null);
        DB::table('expenses')->where('id', $id)->delete();
        return response()->json(['message' => 'Expense deleted successfully']);
    }

    public function reverseExpense(Request $r, int $id)
    {
        Gate::authorize('expenses.approve');
        $data = $r->validate(['reason' => 'required|string|min:3|max:1000']);

        return DB::transaction(function () use ($r, $id, $data) {
            $row = $this->scoped($r, 'expenses')->where('id', $id)->lockForUpdate()->first();
            abort_unless($row, 404, 'Expense not found');
            abort_unless($row->status === 'approved', 409, 'Only approved expenses can be reversed.');

            DB::table('expenses')->where('id', $id)->update([
                'status' => 'reversed',
                'reversed_by' => $r->user()->id,
                'reversed_at' => now(),
                'reversal_reason' => $data['reason'],
                'updated_at' => now(),
            ]);
            app(AuditService::class)->record($r->user()->id, $row->branch_id, 'expenses.reverse', 'expense', $id, ['reason' => $data['reason']]);

            return response()->json(DB::table('expenses')->find($id));
        });
    }

    public function approveExpense(Request $r, int $id, IdempotencyService $keys)
    {
        Gate::authorize('expenses.approve');
        if (!$r->has('idempotency_key')) {
            $r->merge(['idempotency_key' => (string) Str::uuid()]);
        }
        $data = $r->validate(['idempotency_key' => 'required|uuid']);

        return $keys->run($r->user(), 'expenses.approve', $data['idempotency_key'], ['expense_id' => $id], function () use ($r, $id) {
            $row = $this->scoped($r, 'expenses')->where('id', $id)->lockForUpdate()->first();
            abort_unless($row, 404);
            abort_if($row->created_by === $r->user()->id, 403, 'Maker cannot approve their own expense.');
            abort_unless($row->status === 'pending', 409, 'Expense already processed.');
            DB::table('expenses')->where('id', $id)->update(['status' => 'approved', 'approved_by' => $r->user()->id, 'updated_at' => now()]);
            app(AuditService::class)->record($r->user()->id, $row->branch_id, 'expenses.approve', 'expense', $id);

            return ['id' => $id, 'status' => 'approved'];
        });
    }

    private function assetBaseQuery(Request $r)
    {
        $query = DB::table('assets as a')
            ->leftJoin('branches as b', 'b.id', '=', 'a.branch_id')
            ->leftJoin('staff as s', 's.id', '=', 'a.staff_id')
            ->select(
                'a.*',
                'b.name as branch_name',
                'b.code as branch_code',
                's.name as staff_name',
                's.code as staff_code',
                's.designation as staff_designation'
            );

        if (! $r->user()->hasRole('Super Administrator')) {
            $query->whereIn('a.branch_id', $r->user()->branches()->select('branches.id'));
        }
        if ($r->filled('branch_id')) {
            $bId = $r->integer('branch_id');
            BranchAccess::ensure($r->user(), $bId);
            $query->where('a.branch_id', $bId);
        }

        return $query;
    }

    public function assets(Request $r)
    {
        Gate::authorize('assets.view');

        return $this->assetBaseQuery($r)->orderByDesc('a.id')->paginate(25);
    }

    public function assetShow(Request $r, int $id)
    {
        Gate::authorize('assets.view');
        $asset = $this->assetBaseQuery($r)->where('a.id', $id)->first();
        abort_unless($asset, 404, 'Asset not found.');

        $asset->events = DB::table('asset_events as ae')
            ->leftJoin('users as u', 'u.id', '=', 'ae.actor_id')
            ->where('ae.asset_id', $id)
            ->select('ae.*', 'u.name as actor_name')
            ->orderByDesc('ae.id')
            ->get();

        return response()->json($asset);
    }

    public function assetUpdate(Request $r, int $id)
    {
        Gate::authorize('assets.update');
        $asset = $this->scoped($r, 'assets')->where('id', $id)->first();
        abort_unless($asset, 404, 'Asset not found.');
        abort_if($asset->status === 'disposed', 409, 'Disposed assets cannot be edited.');
        $data = $r->validate([
            'code' => 'sometimes|string|max:40|unique:assets,code,'.$id,
            'name' => 'sometimes|string|max:255',
            'category' => 'nullable|string|max:120',
            'serial_number' => 'nullable|string|max:120',
            'location_detail' => 'nullable|string|max:255',
            'purchased_on' => 'sometimes|date_format:Y-m-d|before_or_equal:today',
            'purchase_cost' => 'sometimes|numeric|min:0|max:99999999|decimal:0,2',
            'useful_life_months' => 'nullable|integer|min:1|max:600',
            'notes' => 'nullable|string|max:4000',
            'staff_id' => 'nullable|integer|exists:staff,id',
            'branch_id' => 'sometimes|integer|exists:branches,id',
        ]);
        if (isset($data['branch_id'])) {
            BranchAccess::ensure($r->user(), (int) $data['branch_id']);
        }
        $targetBranch = (int) ($data['branch_id'] ?? $asset->branch_id);
        if (! empty($data['staff_id'])) {
            abort_unless(Staff::findOrFail($data['staff_id'])->branch_id === $targetBranch, 422, 'Staff belongs to another branch.');
        }
        DB::table('assets')->where('id', $id)->update($data + ['updated_at' => now()]);
        app(AuditService::class)->record($r->user()->id, $targetBranch, 'assets.update', 'asset', $id);

        return response()->json($this->assetBaseQuery($r)->where('a.id', $id)->first());
    }

    public function asset(Request $r)
    {
        Gate::authorize('assets.create');
        $data = $r->validate([
            'branch_id' => 'required|integer|exists:branches,id',
            'code' => 'required|string|max:40|unique:assets,code',
            'name' => 'required|string|max:255',
            'category' => 'nullable|string|max:120',
            'serial_number' => 'nullable|string|max:120',
            'location_detail' => 'nullable|string|max:255',
            'purchased_on' => 'required|date_format:Y-m-d|before_or_equal:today',
            'purchase_cost' => 'required|numeric|min:0|max:99999999|decimal:0,2',
            'useful_life_months' => 'nullable|integer|min:1|max:600',
            'notes' => 'nullable|string|max:4000',
            'staff_id' => 'nullable|integer|exists:staff,id',
            'status' => 'sometimes|in:active,maintenance',
        ]);
        BranchAccess::ensure($r->user(), $data['branch_id']);
        if (! empty($data['staff_id'])) {
            abort_unless(Staff::findOrFail($data['staff_id'])->branch_id === (int) $data['branch_id'], 422, 'Staff belongs to another branch.');
        }

        return DB::transaction(function () use ($r, $data) {
            $status = $data['status'] ?? 'active';
            unset($data['status']);
            $id = DB::table('assets')->insertGetId($data + ['status' => $status, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('asset_events')->insert(['asset_id' => $id, 'actor_id' => $r->user()->id, 'type' => 'registered', 'note' => 'Asset registered', 'created_at' => now()]);
            app(AuditService::class)->record($r->user()->id, $data['branch_id'], 'assets.create', 'asset', $id);

            return response()->json($this->assetBaseQuery($r)->where('a.id', $id)->first(), 201);
        });
    }

    public function assetStatus(Request $r, int $id)
    {
        Gate::authorize('assets.update');
        $data = $r->validate(['status' => 'required|in:active,maintenance,disposed', 'note' => 'required|string|min:5|max:2000']);

        return DB::transaction(function () use ($r, $id, $data) {
            $asset = $this->scoped($r, 'assets')->where('id', $id)->lockForUpdate()->first();
            abort_unless($asset, 404);
            abort_if($asset->status === 'disposed', 409, 'Disposed assets cannot be reopened.');
            DB::table('assets')->where('id', $id)->update(['status' => $data['status'], 'updated_at' => now()]);
            DB::table('asset_events')->insert(['asset_id' => $id, 'actor_id' => $r->user()->id, 'type' => $data['status'], 'note' => $data['note'], 'created_at' => now()]);
            app(AuditService::class)->record($r->user()->id, $asset->branch_id, 'assets.status', 'asset', $id, $data);

            return response()->noContent();
        });
    }
}
