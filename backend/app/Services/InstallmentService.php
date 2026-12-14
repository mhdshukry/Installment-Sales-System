<?php

namespace App\Services;

use App\Models\Guarantor;
use App\Models\InstallmentAccount;
use App\Models\InstallmentPayment;
use App\Models\InstallmentSchemeVersion;
use App\Models\Sale;
use App\Models\User;
use App\Support\BranchAccess;
use App\Support\Decimal;
use App\Support\SystemPolicy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class InstallmentService
{
    public function open(Sale $sale, int $deposit, int $versionId, string $firstDue, array $guarantorIds = [], ?User $actor = null): InstallmentAccount
    {
        $version = InstallmentSchemeVersion::with('scheme')->findOrFail($versionId);
        abort_unless($version->scheme->active, 422, 'Scheme is inactive.');
        $total = Decimal::scaled($sale->total);
        if ($deposit < 0 || $deposit >= $total) {
            throw ValidationException::withMessages(['payments' => 'Deposit cannot be negative or exceed the total sale amount.']);
        }
        $minPolicyDepositPct = SystemPolicy::has('min_down_payment_percent') ? SystemPolicy::float('min_down_payment_percent', 0.0) : 0.0;
        if ($minPolicyDepositPct > 0 && $total > 0) {
            $actualDepositPct = ($deposit / $total) * 100;
            if ($actualDepositPct + 0.0001 < $minPolicyDepositPct) {
                throw ValidationException::withMessages([
                    'payments' => sprintf('Down payment must be at least %.2f%% of the financed sale total.', $minPolicyDepositPct),
                ]);
            }
        }
        if (SystemPolicy::has('max_installment_tenor_months')) {
            $maxMonths = SystemPolicy::int('max_installment_tenor_months', 24);
            if ($maxMonths > 0 && SystemPolicy::equivalentMonths((int) $version->installments, (string) $version->frequency) > $maxMonths + 0.0001) {
                throw ValidationException::withMessages([
                    'installments' => "Scheme tenor exceeds configured maximum of {$maxMonths} month(s).",
                ]);
            }
        }
        $terms = $version->toArray();
        $calculation = app(InstallmentCalculator::class)->calculate($total - $deposit, $terms, $firstDue);
        $terms['allocation_priority'] = $calculation['allocation_priority'];
        $terms['rounding'] = $calculation['rounding'];
        $account = InstallmentAccount::create(['reference' => (string) Str::uuid(), 'document_number' => app(DocumentNumberService::class)->next($sale->branch_id, 'AGR'), 'sale_id' => $sale->id, 'branch_id' => $sale->branch_id, 'customer_id' => $sale->customer_id,
            'installment_scheme_version_id' => $version->id, 'terms' => $terms, 'principal' => $calculation['principal'], 'interest' => $calculation['interest'], 'deposit' => Decimal::format($deposit)]);
        $account->schedules()->createMany($calculation['schedule']);
        if ($guarantorIds) {
            $uniqueGuarantors = array_values(array_unique(array_map('intval', $guarantorIds)));
            $actingUser = $actor ?? auth()->user();
            $guarantors = Guarantor::whereIn('id', $uniqueGuarantors)->get(['id', 'branch_id']);
            $validCount = $guarantors->filter(fn ($g) => $actingUser instanceof User
                ? BranchAccess::sameCompanyEligible($actingUser, (int) $sale->branch_id, (int) $g->branch_id)
                : (int) $g->branch_id === (int) $sale->branch_id
            )->count();
            abort_unless($validCount === count($uniqueGuarantors), 422, 'Guarantor belongs to another branch.');
            $account->guarantors()->sync($uniqueGuarantors);
        }
        DB::table('receivable_ledger')->insert(['installment_account_id' => $account->id, 'debit' => $calculation['total'], 'credit' => '0.00', 'type' => 'origination', 'created_at' => now()]);

        return $account;
    }

    public function balance(int $account): string
    {
        $hasLedger = DB::table('receivable_ledger')->where('installment_account_id', $account)->exists();
        if (!$hasLedger) {
            $acc = InstallmentAccount::find($account);
            if ($acc) {
                $origination = bcadd((string) $acc->principal, (string) $acc->interest, 2);
                DB::table('receivable_ledger')->insert([
                    'installment_account_id' => $acc->id,
                    'debit' => $origination,
                    'credit' => '0.00',
                    'type' => 'origination',
                    'created_at' => $acc->created_at ?? now(),
                ]);
            }
        }

        $balance = DB::table('receivable_ledger')->where('installment_account_id', $account)->selectRaw('COALESCE(SUM(debit-credit),0) AS balance')->value('balance');

        return bcadd((string) $balance, '0', 2);
    }

    public function collect(User $actor, int $id, array $data): array
    {
        Gate::forUser($actor)->authorize('collections.create');

        return app(IdempotencyService::class)->run($actor, 'collections.create', $data['idempotency_key'], ['account_id' => $id] + $data, function () use ($actor, $id, $data) {
            $account = InstallmentAccount::whereKey($id)->lockForUpdate()->firstOrFail();
            BranchAccess::ensure($actor, $account->branch_id);
            if (! empty($data['trip_id'])) {
                $trip = \App\Models\Trip::findOrFail((int) $data['trip_id']);
                BranchAccess::ensure($actor, (int) $trip->branch_id);
            }
            $amount = Decimal::scaled((string) $data['amount']);
            $balance = Decimal::scaled($this->balance($id));
            if ($amount > $balance || $amount === 0) {
                throw ValidationException::withMessages(['amount' => 'Payment exceeds outstanding balance or is zero.']);
            }
            $payment = InstallmentPayment::create([
                'receipt' => (string) Str::uuid(),
                'document_number' => app(DocumentNumberService::class)->next($account->branch_id, 'RCT'),
                'installment_account_id' => $id,
                'trip_id' => $data['trip_id'] ?? null,
                'actor_id' => $actor->id,
                'amount' => Decimal::format($amount),
                'method' => $data['method'],
                'external_reference' => $data['external_reference'] ?? null,
                'notes' => isset($data['notes']) ? trim((string) $data['notes']) : null,
            ]);
            $left = $amount;
            $adjustedLines = DB::table('v_installment_schedule_balances')->where('installment_account_id', $id)->get()->keyBy('schedule_id');
            foreach ($account->schedules()->orderBy('number')->get() as $line) {
                $adjusted = $adjustedLines[$line->id] ?? null;
                abort_unless($adjusted, 409, 'Schedule balance could not be resolved.');
                $feePaid = DB::table('fee_allocations as f')->join('installment_payments as p', 'p.id', '=', 'f.installment_payment_id')
                    ->where('f.installment_schedule_id', $line->id)->whereNotExists(fn ($q) => $q->selectRaw('1')->from('payment_reversals as r')->whereColumn('r.installment_payment_id', 'p.id'))
                    ->sum('f.amount');
                $fee = min($left, max(0, Decimal::scaled((string) $adjusted->fee) - Decimal::scaled((string) $feePaid)));
                $left -= $fee;
                if ($fee > 0) {
                    DB::table('fee_allocations')->insert(['installment_payment_id' => $payment->id, 'installment_schedule_id' => $line->id, 'amount' => Decimal::format($fee)]);
                }
                $allocated = DB::table('payment_allocations as a')->join('installment_payments as p', 'p.id', '=', 'a.installment_payment_id')
                    ->where('a.installment_schedule_id', $line->id)->whereNotExists(fn ($q) => $q->selectRaw('1')->from('payment_reversals as r')->whereColumn('r.installment_payment_id', 'p.id'))
                    ->selectRaw('COALESCE(SUM(a.principal),0) AS principal, COALESCE(SUM(a.interest),0) AS interest')->first();
                $interest = min($left, Decimal::scaled((string) $adjusted->interest) - Decimal::scaled((string) $allocated->interest));
                $left -= $interest;
                $principal = min($left, Decimal::scaled((string) $adjusted->principal) - Decimal::scaled((string) $allocated->principal));
                $left -= $principal;
                if ($interest + $principal > 0) {
                    DB::table('payment_allocations')->insert(['installment_payment_id' => $payment->id, 'installment_schedule_id' => $line->id, 'principal' => Decimal::format($principal), 'interest' => Decimal::format($interest)]);
                }
                if ($left === 0) {
                    break;
                }
            }
            if ($left !== 0) {
                throw new \LogicException('Schedule and ledger are inconsistent.');
            }
            DB::table('receivable_ledger')->insert(['installment_account_id' => $id, 'installment_payment_id' => $payment->id, 'debit' => '0.00', 'credit' => Decimal::format($amount), 'type' => 'collection', 'created_at' => now()]);
            $settled = $amount === $balance;
            $account->update(['status' => $settled ? 'settled' : 'active']);
            $custName = (string) (DB::table('customers')->where('id', $account->customer_id)->value('name') ?: 'Valued Customer');
            $accountRef = $account->document_number ?: ('AGR-' . $account->id);
            $receiptRef = $payment->document_number ?: $payment->receipt;
            app(SmsOutboxService::class)->enqueue('collection:'.$payment->receipt, $account->branch_id, $account->customer_id, $settled ? 'settlement' : 'collection', [
                'name' => $custName,
                'customer_name' => $custName,
                'account' => $accountRef,
                'agreement_no' => $accountRef,
                'receipt' => $receiptRef,
                'amount' => $payment->amount,
                'balance' => Decimal::format($balance - $amount),
            ]);
            app(AuditService::class)->record($actor->id, $account->branch_id, 'collections.post', 'payment', $payment->id);

            return $payment->toArray() + ['outstanding' => Decimal::format($balance - $amount)];
        });
    }

    public function reverse(User $actor, int $paymentId, array $data): array
    {
        Gate::forUser($actor)->authorize('collections.reverse');

        return app(IdempotencyService::class)->run($actor, 'collections.reverse', $data['idempotency_key'], ['payment_id' => $paymentId] + $data, function () use ($actor, $paymentId, $data) {
            $payment = InstallmentPayment::findOrFail($paymentId);
            $account = InstallmentAccount::whereKey($payment->installment_account_id)->lockForUpdate()->firstOrFail();
            BranchAccess::ensure($actor, $account->branch_id);
            abort_if($payment->actor_id === $actor->id, 403, 'A different authorized staff member must reverse the payment.');
            abort_if(DB::table('payment_reversals')->where('installment_payment_id', $paymentId)->exists(), 409, 'Payment already reversed.');
            $reversal = DB::table('payment_reversals')->insertGetId(['installment_payment_id' => $paymentId, 'actor_id' => $actor->id, 'reason' => $data['reason'], 'created_at' => now()]);
            DB::table('receivable_ledger')->insert(['installment_account_id' => $account->id, 'installment_payment_id' => $paymentId, 'payment_reversal_id' => $reversal, 'debit' => $payment->amount, 'credit' => '0.00', 'type' => 'reversal', 'created_at' => now()]);
            $account->update(['status' => 'active']);
            app(AuditService::class)->record($actor->id, $account->branch_id, 'collections.reverse', 'payment', $paymentId, ['reason' => $data['reason']]);
            $custName = (string) (DB::table('customers')->where('id', $account->customer_id)->value('name') ?: 'Valued Customer');
            $accountRef = $account->document_number ?: ('AGR-' . $account->id);
            $receiptRef = $payment->document_number ?: $payment->receipt;
            app(SmsOutboxService::class)->enqueue('reversal:'.$reversal, $account->branch_id, $account->customer_id, 'reversal', [
                'name' => $custName,
                'customer_name' => $custName,
                'account' => $accountRef,
                'agreement_no' => $accountRef,
                'receipt' => $receiptRef,
                'amount' => $payment->amount,
                'balance' => $this->balance($account->id),
            ]);

            return ['reversal_id' => $reversal, 'outstanding' => $this->balance($account->id)];
        });
    }
}
