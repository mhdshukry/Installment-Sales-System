<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Purchase;
use App\Models\Staff;
use App\Services\AuditService;
use App\Services\IdempotencyService;
use App\Support\BranchAccess;
use App\Support\Decimal;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

class FinanceController extends Controller
{
    public function walletRequests(Request $r)
    {
        Gate::authorize('wallets.view');
        $data = $r->validate(['type' => 'sometimes|in:salary,advance,reimbursement,repayment,commission', 'per_page' => 'sometimes|integer|min:1|max:100']);
        $query = DB::table('staff_wallet_requests as w')->join('staff as s', 's.id', '=', 'w.staff_id')
            ->leftJoin('users as creator', 'creator.id', '=', 'w.created_by')
            ->leftJoin('users as approver', 'approver.id', '=', 'w.approved_by')
            ->select('w.*', 's.name as staff_name', 's.code as staff_code', 's.branch_id', 'creator.name as requester_name', 'approver.name as approver_name');
        if (! $r->user()->hasRole('Super Administrator')) $query->whereIn('s.branch_id', $r->user()->branches()->select('branches.id'));
        if ($r->filled('branch_id')) {
            $bId = $r->integer('branch_id');
            BranchAccess::ensure($r->user(), $bId);
            $query->where('s.branch_id', $bId);
        }
        if (isset($data['type'])) $query->where('w.type', $data['type']);
        return $query->orderByDesc('w.id')->paginate($data['per_page'] ?? 50);
    }

    public function showWalletRequest(Request $r, int $id)
    {
        Gate::authorize('wallets.view');
        $row = DB::table('staff_wallet_requests as w')
            ->join('staff as s', 's.id', '=', 'w.staff_id')
            ->leftJoin('branches as b', 'b.id', '=', 's.branch_id')
            ->leftJoin('users as creator', 'creator.id', '=', 'w.created_by')
            ->leftJoin('users as approver', 'approver.id', '=', 'w.approved_by')
            ->where('w.id', $id)
            ->select(
                'w.*',
                's.name as staff_name',
                's.code as staff_code',
                's.designation as staff_designation',
                's.branch_id',
                's.active as staff_active',
                'b.name as branch_name',
                'creator.name as requester_name',
                'approver.name as approver_name'
            )
            ->first();
        abort_unless($row, 404, 'Wallet request not found.');
        BranchAccess::ensure($r->user(), (int) $row->branch_id);

        $balance = DB::table('v_staff_wallet_balances')->where('staff_id', $row->staff_id)->value('balance');
        $row->staff_wallet_balance = bcadd((string) ($balance ?? '0'), '0', 2);

        return response()->json($row);
    }

    public function updateWalletRequest(Request $r, int $id)
    {
        Gate::authorize('wallets.create');
        $data = $r->validate([
            'type' => 'sometimes|required|in:salary,advance,reimbursement,repayment,commission',
            'amount' => 'required|numeric|gt:0|max:99999999|decimal:0,2',
            'reason' => 'required|string|min:5|max:2000',
        ]);
        return DB::transaction(function () use ($r, $id, $data) {
            $row = DB::table('staff_wallet_requests')->where('id', $id)->lockForUpdate()->first();
            abort_unless($row, 404);
            $staff = Staff::findOrFail($row->staff_id);
            BranchAccess::ensure($r->user(), $staff->branch_id);
            abort_unless($row->created_by === $r->user()->id, 403, 'Only the requester can edit this request.');
            abort_unless($row->status === 'pending', 409, 'Only pending requests can be edited.');
            DB::table('staff_wallet_requests')->where('id', $id)->update($data + ['updated_at' => now()]);
            app(AuditService::class)->record($r->user()->id, $staff->branch_id, 'wallets.update', 'staff_wallet_request', $id, $data);
            return ['id' => $id, 'status' => 'pending'];
        });
    }

    public function rejectWalletRequest(Request $r, int $id)
    {
        Gate::authorize('wallets.approve');
        $data = $r->validate(['reason' => 'required|string|min:5|max:2000']);
        return DB::transaction(function () use ($r, $id, $data) {
            $row = DB::table('staff_wallet_requests')->where('id', $id)->lockForUpdate()->first();
            abort_unless($row, 404);
            $staff = Staff::findOrFail($row->staff_id);
            BranchAccess::ensure($r->user(), $staff->branch_id);
            abort_if($row->created_by === $r->user()->id || $staff->user_id === $r->user()->id, 403, 'An independent approver is required.');
            abort_unless($row->status === 'pending', 409, 'Request already processed.');
            DB::table('staff_wallet_requests')->where('id', $id)->update(['status' => 'rejected', 'approved_by' => $r->user()->id, 'updated_at' => now()]);
            app(AuditService::class)->record($r->user()->id, $staff->branch_id, 'wallets.reject', 'staff_wallet_request', $id, $data);
            return ['id' => $id, 'status' => 'rejected'];
        });
    }

    public function supplierStatement(Request $r, int $id)
    {
        $user = $r->user();
        abort_unless(
            $user && (
                $user->can('purchases.view')
                || $user->can('suppliers.view')
                || $user->can('supplier_payments.create')
                || $user->can('supplier_payments.approve')
                || $user->can('finance.view')
            ),
            403,
            'This action is unauthorized.'
        );
        $purchase = Purchase::findOrFail($id);
        BranchAccess::ensure($r->user(), $purchase->branch_id);
        $paid = DB::table('supplier_payments')->where('purchase_id', $id)->where('status', 'approved')->sum('amount');
        $payableTotal = $purchase->payableTotal();

        return [
            'purchase_id' => $id,
            'status' => $purchase->status,
            'ordered_total' => $purchase->total,
            'total' => $payableTotal,
            'paid' => bcadd((string) $paid, '0', 2),
            'outstanding' => bcsub($payableTotal, (string) $paid, 2),
            'payments' => DB::table('supplier_payments')->where('purchase_id', $id)->orderBy('id')->get(),
        ];
    }

    public function supplierPayment(Request $r, int $id, IdempotencyService $keys)
    {
        Gate::authorize('supplier_payments.create');
        $data = $r->validate(['amount' => 'required|numeric|gt:0|max:99999999|decimal:0,2', 'method' => 'required|in:cash,card,bank_transfer',
            'external_reference' => 'nullable|required_unless:method,cash|string|max:255', 'idempotency_key' => 'required|uuid']);

        return response()->json($keys->run($r->user(), 'supplier_payments.create', $data['idempotency_key'], ['purchase_id' => $id] + $data, function () use ($r, $id, $data) {
            $purchase = Purchase::whereKey($id)->lockForUpdate()->firstOrFail();
            BranchAccess::ensure($r->user(), $purchase->branch_id);
            abort_unless(in_array($purchase->status, ['partial', 'received', 'short_closed'], true), 422, 'Receive goods before recording supplier payment.');
            $payableTotal = $purchase->payableTotal();
            $committed = DB::table('supplier_payments')->where('purchase_id', $id)->whereIn('status', ['pending', 'approved'])->sum('amount');
            abort_if(Decimal::scaled((string) $committed) + Decimal::scaled((string) $data['amount']) > Decimal::scaled($payableTotal), 422, 'Payment exceeds uncommitted received purchase balance.');
            $payment = DB::table('supplier_payments')->insertGetId(['receipt' => (string) Str::uuid(), 'purchase_id' => $id, 'created_by' => $r->user()->id, 'amount' => $data['amount'], 'method' => $data['method'],
                'external_reference' => $data['external_reference'] ?? null, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
            app(AuditService::class)->record($r->user()->id, $purchase->branch_id, 'supplier_payments.create', 'supplier_payment', $payment);

            return ['id' => $payment, 'status' => 'pending'];
        }), 201);
    }

    public function approveSupplierPayment(Request $r, int $id, IdempotencyService $keys)
    {
        Gate::authorize('supplier_payments.approve');
        $data = $r->validate(['idempotency_key' => 'required|uuid']);

        return $keys->run($r->user(), 'supplier_payments.approve', $data['idempotency_key'], ['payment_id' => $id], function () use ($r, $id) {
            $payment = DB::table('supplier_payments')->where('id', $id)->lockForUpdate()->first();
            abort_unless($payment, 404);
            $purchase = Purchase::whereKey($payment->purchase_id)->lockForUpdate()->firstOrFail();
            BranchAccess::ensure($r->user(), $purchase->branch_id);
            abort_if($payment->created_by === $r->user()->id, 403, 'Maker cannot approve their own supplier payment.');
            abort_unless($payment->status === 'pending', 409, 'Payment already processed.');
            $payableTotal = $purchase->payableTotal();
            $paid = DB::table('supplier_payments')->where('purchase_id', $purchase->id)->where('status', 'approved')->sum('amount');
            abort_if(Decimal::scaled((string) $paid) + Decimal::scaled($payment->amount) > Decimal::scaled($payableTotal), 422, 'Payment would exceed received purchase balance.');
            DB::table('supplier_payments')->where('id', $id)->update(['status' => 'approved', 'approved_by' => $r->user()->id, 'updated_at' => now()]);
            app(AuditService::class)->record($r->user()->id, $purchase->branch_id, 'supplier_payments.approve', 'supplier_payment', $id);

            return ['id' => $id, 'status' => 'approved'];
        });
    }

    public function wallet(Request $r, int $id)
    {
        Gate::authorize('wallets.view');
        $staff = Staff::findOrFail($id);
        BranchAccess::ensure($r->user(), $staff->branch_id);

        return ['staff_id' => $id, 'balance' => bcadd((string) DB::table('v_staff_wallet_balances')->where('staff_id', $id)->value('balance'), '0', 2),
            'requests' => DB::table('staff_wallet_requests')->where('staff_id', $id)->latest('id')->paginate(25)];
    }

    public function walletRequest(Request $r, int $id, IdempotencyService $keys)
    {
        Gate::authorize('wallets.create');
        $data = $r->validate(['type' => 'required|in:salary,advance,reimbursement,repayment,commission', 'amount' => 'required|numeric|gt:0|max:99999999|decimal:0,2', 'reason' => 'required|string|min:5|max:2000', 'idempotency_key' => 'required|uuid']);
        $staff = Staff::findOrFail($id);
        BranchAccess::ensure($r->user(), $staff->branch_id);
        abort_unless($staff->active, 422, 'Staff is inactive.');

        return response()->json($keys->run($r->user(), 'wallets.create', $data['idempotency_key'], ['staff_id' => $id] + $data, function () use ($r, $staff, $data) {
            $id = DB::table('staff_wallet_requests')->insertGetId(['staff_id' => $staff->id, 'created_by' => $r->user()->id, 'type' => $data['type'], 'amount' => $data['amount'], 'reason' => $data['reason'], 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
            app(AuditService::class)->record($r->user()->id, $staff->branch_id, 'wallets.create', 'staff_wallet_request', $id);

            return ['id' => $id, 'status' => 'pending'];
        }), 201);
    }

    public function approveWallet(Request $r, int $id, IdempotencyService $keys)
    {
        Gate::authorize('wallets.approve');
        $data = $r->validate(['idempotency_key' => 'required|uuid']);

        return $keys->run($r->user(), 'wallets.approve', $data['idempotency_key'], ['request_id' => $id], function () use ($r, $id) {
            $row = DB::table('staff_wallet_requests')->where('id', $id)->lockForUpdate()->first();
            abort_unless($row, 404);
            $staff = Staff::findOrFail($row->staff_id);
            BranchAccess::ensure($r->user(), $staff->branch_id);
            abort_if($row->created_by === $r->user()->id || $staff->user_id === $r->user()->id, 403, 'An independent approver is required.');
            abort_unless($row->status === 'pending', 409, 'Request already processed.');
            DB::table('staff_wallet_entries')->insert(['staff_wallet_request_id' => $id, 'staff_id' => $staff->id, 'credit' => $row->type === 'advance' ? '0.00' : $row->amount, 'debit' => $row->type === 'advance' ? $row->amount : '0.00', 'created_at' => now()]);
            DB::table('staff_wallet_requests')->where('id', $id)->update(['status' => 'approved', 'approved_by' => $r->user()->id, 'updated_at' => now()]);
            app(AuditService::class)->record($r->user()->id, $staff->branch_id, 'wallets.approve', 'staff_wallet_request', $id);

            return ['id' => $id, 'status' => 'approved'];
        });
    }
}
