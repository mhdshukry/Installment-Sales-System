<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use App\Support\BranchAccess;
use App\Services\IdempotencyService;
use App\Services\AuditService;
use App\Support\Decimal;

class BankAccountController extends Controller
{
    public function index(Request $request)
    {
        Gate::authorize('finance.view');
        $query = DB::table('bank_accounts')->orderBy('id');
        if (! $request->user()->hasRole('Super Administrator')) {
            $query->whereIn('branch_id', $request->user()->branches()->select('branches.id'));
        }
        $accounts = $query->get();
        return response()->json($accounts);
    }

    public function show(Request $request, int $id)
    {
        Gate::authorize('finance.view');
        $account = $this->scopedAccount($request, $id);
        abort_unless($account, 404, 'Bank account not found');
        $transactions = DB::table('bank_transactions')->where('bank_account_id', $id)->latest('id')->get();
        $account->transactions = $transactions;

        return response()->json($account);
    }

    public function store(Request $request)
    {
        Gate::authorize('finance.manage');
        $data = $request->validate([
            'bank_name' => 'required|string|max:255',
            'account_number' => 'required|string|max:100|unique:bank_accounts,account_number',
            'branch' => 'required|string|max:255',
            'account_type' => 'required|in:current,collection_escrow',
            'current_balance' => 'nullable|numeric|min:0|decimal:0,2',
            'branch_id' => 'required|integer|exists:branches,id',
        ]);
        BranchAccess::ensure($request->user(), (int) $data['branch_id']);

        $id = DB::transaction(function () use ($data, $request) {
        $id = DB::table('bank_accounts')->insertGetId([
            'bank_name' => $data['bank_name'],
            'account_number' => $data['account_number'],
            'branch' => $data['branch'],
            'account_type' => $data['account_type'],
            'branch_id' => $data['branch_id'],
            'current_balance' => $data['current_balance'] ?? 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        if (($data['current_balance'] ?? 0) > 0) {
            DB::table('bank_transactions')->insert(['bank_account_id' => $id, 'type' => 'opening_balance', 'amount' => $data['current_balance'], 'reference' => 'OPEN-'.$id, 'description' => 'Opening balance recorded at account creation', 'created_at' => now(), 'updated_at' => now()]);
        }
        app(AuditService::class)->record($request->user()->id, $data['branch_id'], 'bank_accounts.create', 'bank_account', $id, ['opening_balance' => $data['current_balance'] ?? 0]);
        return $id;
        });

        return response()->json(DB::table('bank_accounts')->find($id), 201);
    }

    public function update(Request $request, int $id)
    {
        Gate::authorize('finance.manage');
        $account = $this->scopedAccount($request, $id);
        abort_unless($account, 404, 'Bank account not found');

        $data = $request->validate([
            'bank_name' => 'sometimes|string|max:255',
            'account_number' => 'sometimes|string|max:100|unique:bank_accounts,account_number,' . $id,
            'branch' => 'sometimes|string|max:255',
            'account_type' => 'sometimes|in:current,collection_escrow',
            'current_balance' => 'prohibited',
            'branch_id' => 'sometimes|integer|exists:branches,id',
        ]);
        if (isset($data['branch_id'])) {
            BranchAccess::ensure($request->user(), (int) $data['branch_id']);
        }

        DB::table('bank_accounts')->where('id', $id)->update($data + ['updated_at' => now()]);
        app(AuditService::class)->record($request->user()->id, $account->branch_id, 'bank_accounts.update', 'bank_account', $id, $data);

        return response()->json(DB::table('bank_accounts')->find($id));
    }

    public function destroy(Request $request, int $id)
    {
        Gate::authorize('finance.manage');
        $account = $this->scopedAccount($request, $id);
        abort_unless($account, 404, 'Bank account not found');

        abort_if(DB::table('bank_transactions')->where('bank_account_id', $id)->exists() || (float) $account->current_balance !== 0.0, 422, 'Accounts with a balance or transaction history cannot be deleted.');
        DB::table('bank_accounts')->where('id', $id)->delete();
        app(AuditService::class)->record($request->user()->id, $account->branch_id, 'bank_accounts.delete', 'bank_account', $id);

        return response()->json(['message' => 'Bank account deleted']);
    }

    public function deposit(Request $request, int $id, IdempotencyService $keys)
    {
        Gate::authorize('finance.manage');
        $account = $this->scopedAccount($request, $id);
        abort_unless($account, 404, 'Bank account not found');

        $data = $request->validate([
            'amount' => 'required|numeric|gt:0|decimal:0,2',
            'reference' => 'nullable|string|max:255',
            'description' => 'nullable|string|max:1000',
            'idempotency_key' => 'required|uuid',
        ]);

        return $keys->run($request->user(), 'bank_accounts.deposit', $data['idempotency_key'], ['account_id' => $id] + $data, function () use ($account, $data, $request) {
            return DB::transaction(function () use ($account, $data, $request) {
            DB::table('bank_accounts')->where('id', $account->id)->increment('current_balance', $data['amount']);
            DB::table('bank_transactions')->insert([
                'bank_account_id' => $account->id,
                'type' => 'deposit',
                'amount' => $data['amount'],
                'reference' => $data['reference'] ?? ('DEP-' . date('Ymd') . '-' . rand(1000, 9999)),
                'description' => $data['description'] ?? 'Cash deposit to account',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            app(AuditService::class)->record($request->user()->id, $account->branch_id, 'bank_accounts.deposit', 'bank_account', $account->id, ['amount' => $data['amount']]);

            return (array) DB::table('bank_accounts')->find($account->id);
            });
        });
    }

    public function transfer(Request $request, int $id, IdempotencyService $keys)
    {
        Gate::authorize('finance.manage');
        $sourceAccount = $this->scopedAccount($request, $id);

        $data = $request->validate([
            'destination_bank_id' => 'required|integer|exists:bank_accounts,id',
            'amount' => 'required|numeric|gt:0|decimal:0,2',
            'reference' => 'nullable|string|max:255',
            'description' => 'nullable|string|max:1000',
            'idempotency_key' => 'required|uuid',
        ]);

        abort_if((int) $data['destination_bank_id'] === (int) $id, 422, 'Cannot transfer funds to the same bank account.');

        $targetAccount = $this->scopedAccount($request, (int) $data['destination_bank_id']);

        return $keys->run($request->user(), 'bank_accounts.transfer', $data['idempotency_key'], ['source_id' => $id] + $data, function () use ($sourceAccount, $targetAccount, $data, $request) {
            return DB::transaction(function () use ($sourceAccount, $targetAccount, $data, $request) {
                $locked = DB::table('bank_accounts')->whereIn('id', [$sourceAccount->id, $targetAccount->id])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
                $source = $locked->get($sourceAccount->id);
                $target = $locked->get($targetAccount->id);
                abort_unless($source && $target, 404, 'Bank account not found.');

                abort_if(Decimal::scaled((string) $source->current_balance) < Decimal::scaled((string) $data['amount']), 422, 'Insufficient funds in source bank account.');

                DB::table('bank_accounts')->where('id', $source->id)->decrement('current_balance', $data['amount']);
                DB::table('bank_accounts')->where('id', $target->id)->increment('current_balance', $data['amount']);

                $ref = $data['reference'] ?? ('TRF-' . date('Ymd') . '-' . rand(1000, 9999));

                DB::table('bank_transactions')->insert([
                    'bank_account_id' => $source->id,
                    'type' => 'transfer_out',
                    'amount' => $data['amount'],
                    'reference' => $ref,
                    'description' => $data['description'] ?? "Inter-bank transfer to {$target->bank_name} ({$target->account_number})",
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                app(AuditService::class)->record($request->user()->id, $sourceAccount->branch_id, 'bank_accounts.transfer', 'bank_account', $source->id, ['destination_id' => $target->id, 'amount' => $data['amount'], 'reference' => $ref]);

                DB::table('bank_transactions')->insert([
                    'bank_account_id' => $target->id,
                    'type' => 'transfer_in',
                    'amount' => $data['amount'],
                    'reference' => $ref,
                    'description' => $data['description'] ?? "Inter-bank transfer from {$source->bank_name} ({$source->account_number})",
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                return [
                    'message' => 'Inter-bank transfer executed successfully.',
                    'source_account' => (array) DB::table('bank_accounts')->find($source->id),
                    'target_account' => (array) DB::table('bank_accounts')->find($target->id),
                ];
            }, 3);
        });
    }

    private function scopedAccount(Request $request, int $id): object
    {
        $query = DB::table('bank_accounts')->where('id', $id);
        if (! $request->user()->hasRole('Super Administrator')) {
            $query->whereIn('branch_id', $request->user()->branches()->select('branches.id'));
        }
        $account = $query->first();
        abort_unless($account, 404, 'Bank account not found');
        return $account;
    }
}
