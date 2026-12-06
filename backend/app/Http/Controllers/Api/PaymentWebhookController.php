<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AuditService;
use App\Services\InstallmentService;
use App\Support\BranchAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class PaymentWebhookController extends Controller
{
    public function handlePayHere(Request $request, InstallmentService $installmentService): JsonResponse
    {
        $configuredMerchantSecret = trim((string) config('services.payhere.merchant_secret', ''));
        if ($configuredMerchantSecret === '') {
            Log::warning('PayHere webhook rejected: PAYHERE_MERCHANT_SECRET is not configured.');
            return response()->json(['status' => 'error', 'message' => 'PayHere webhook secret is not configured.'], 503);
        }

        $payload = $request->all();
        $merchantId = (string) $request->input('merchant_id', '');
        $orderId = (string) $request->input('order_id', '');
        $paymentId = (string) $request->input('payment_id', '');
        $amount = (float) $request->input('payhere_amount', 0);
        $currency = (string) $request->input('payhere_currency', 'LKR');
        $statusCode = (int) $request->input('status_code', 0);
        $receivedSig = (string) $request->input('md5sig', '');

        $configuredMerchantId = trim((string) config('services.payhere.merchant_id', ''));
        if ($configuredMerchantId !== '' && ! hash_equals($configuredMerchantId, $merchantId)) {
            $this->logWebhookFailure('payhere', $paymentId, $orderId, $amount, $currency, 'invalid_signature', false, $payload, 'PayHere merchant ID mismatch.');
            return response()->json(['status' => 'error', 'message' => 'Invalid merchant ID'], 400);
        }

        // Expected PayHere MD5 signature calculation
        $secretHash = strtoupper(md5($configuredMerchantSecret));
        $expectedSig = strtoupper(md5($merchantId . $orderId . number_format($amount, 2, '.', '') . $currency . $statusCode . $secretHash));

        if ($receivedSig === '' || ! hash_equals($expectedSig, strtoupper($receivedSig))) {
            $this->logWebhookFailure('payhere', $paymentId, $orderId, $amount, $currency, 'invalid_signature', false, $payload, 'PayHere MD5 checksum mismatch.');

            return response()->json(['status' => 'error', 'message' => 'Invalid signature'], 400);
        }

        // Idempotency: Prevent duplicate webhook replay attacks
        $alreadyProcessed = DB::table('payment_webhook_logs')
            ->where('gateway', 'payhere')
            ->where('payment_reference', $paymentId)
            ->where('status', 'processed')
            ->exists();

        if ($alreadyProcessed) {
            return response()->json(['status' => 'duplicate', 'message' => 'Payment already settled.'], 200);
        }

        // Check if transaction was successful (Status 2 = SUCCESS in PayHere)
        if ($statusCode !== 2) {
            DB::table('payment_webhook_logs')->insert([
                'gateway' => 'payhere',
                'webhook_id' => $paymentId ?: (string) Str::uuid(),
                'order_id' => $orderId,
                'payment_reference' => $paymentId,
                'amount' => $amount,
                'currency' => $currency,
                'status' => 'failed_gateway_status',
                'signature_valid' => true,
                'payload' => json_encode($payload),
                'error_message' => "Gateway reported non-success status code {$statusCode}.",
                'processed_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return response()->json(['status' => 'ignored', 'message' => 'Non-successful payment status.'], 200);
        }

        // Resolve Installment Account ID
        $accountId = null;
        if ($request->filled('custom_1') && is_numeric($request->input('custom_1'))) {
            $accountId = (int) $request->input('custom_1');
        } elseif (preg_match('/(?:INST|HP)-(\d+)/i', $orderId, $matches)) {
            $accountId = (int) $matches[1];
        } else {
            $matchedAccount = DB::table('installment_accounts')
                ->where('document_number', $orderId)
                ->orWhere('reference', $orderId)
                ->orWhere('id', is_numeric($orderId) ? (int)$orderId : 0)
                ->first();
            if ($matchedAccount) {
                $accountId = $matchedAccount->id;
            }
        }

        if (!$accountId) {
            DB::table('payment_webhook_logs')->insert([
                'gateway' => 'payhere',
                'webhook_id' => $paymentId ?: (string) Str::uuid(),
                'order_id' => $orderId,
                'payment_reference' => $paymentId,
                'amount' => $amount,
                'currency' => $currency,
                'status' => 'account_not_found',
                'signature_valid' => true,
                'payload' => json_encode($payload),
                'error_message' => "Could not locate installment account for order reference: {$orderId}",
                'processed_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return response()->json(['status' => 'error', 'message' => 'Installment account not found'], 404);
        }

        $account = DB::table('installment_accounts')->where('id', $accountId)->first();
        if (!$account) {
            return response()->json(['status' => 'error', 'message' => 'Account does not exist'], 404);
        }

        try {
            // Find an active Eloquent User authorized to collect on this account's branch
            $actor = $this->resolveWebhookActor((int) $account->branch_id);

            $collectionData = [
                'amount' => number_format($amount, 2, '.', ''),
                'method' => 'card',
                'external_reference' => "PAYHERE-{$paymentId}",
                'idempotency_key' => (string) Str::uuid(),
            ];

            // Settle installment via core domain service
            $installmentService->collect($actor, $accountId, $collectionData);

            // Log successful processing
            DB::table('payment_webhook_logs')->insert([
                'gateway' => 'payhere',
                'webhook_id' => $paymentId ?: (string) Str::uuid(),
                'order_id' => $orderId,
                'payment_reference' => $paymentId,
                'amount' => $amount,
                'currency' => $currency,
                'status' => 'processed',
                'signature_valid' => true,
                'installment_account_id' => $accountId,
                'customer_id' => $account->customer_id,
                'payload' => json_encode($payload),
                'error_message' => null,
                'processed_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return response()->json([
                'status' => 'success',
                'message' => "Repayment of {$amount} credited to account #{$accountId}",
                'order_id' => $orderId,
                'payment_id' => $paymentId,
            ], 200);
        } catch (\Throwable $e) {
            Log::error("PayHere webhook fulfillment error on account {$accountId}: " . $e->getMessage());

            DB::table('payment_webhook_logs')->insert([
                'gateway' => 'payhere',
                'webhook_id' => $paymentId ?: (string) Str::uuid(),
                'order_id' => $orderId,
                'payment_reference' => $paymentId,
                'amount' => $amount,
                'currency' => $currency,
                'status' => 'failed_settlement',
                'signature_valid' => true,
                'installment_account_id' => $accountId,
                'customer_id' => $account->customer_id ?? null,
                'payload' => json_encode($payload),
                'error_message' => $e->getMessage(),
                'processed_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 500);
        }
    }

    public function handleGenericIpg(Request $request, InstallmentService $installmentService): JsonResponse
    {
        $configuredSecret = trim((string) config('services.ipg_webhook.secret', ''));
        if ($configuredSecret === '') {
            Log::warning('Generic IPG webhook rejected: IPG_WEBHOOK_SECRET is not configured.');
            return response()->json(['status' => 'error', 'message' => 'IPG webhook secret is not configured.'], 503);
        }

        $payload = $request->all();
        $orderId = (string) ($request->input('order_id') ?: $request->input('reference', ''));
        $paymentRef = (string) ($request->input('transaction_id') ?: $request->input('payment_reference', (string) Str::uuid()));
        $amount = (float) $request->input('amount', 0);
        $currency = (string) $request->input('currency', 'LKR');
        $status = strtolower((string) $request->input('status', 'success'));
        $gateway = (string) $request->input('gateway', 'commercial_bank_ipg');

        $rawSignature = (string) ($request->header('X-Webhook-Signature') ?: $request->header('X-Signature', ''));
        $providedSig = strtolower(preg_replace('/^sha256=/i', '', trim($rawSignature)) ?? '');
        $expectedSig = hash_hmac('sha256', (string) $request->getContent(), $configuredSecret);

        if ($providedSig === '' || ! hash_equals($expectedSig, $providedSig)) {
            $this->logWebhookFailure($gateway, $paymentRef, $orderId, $amount, $currency, 'invalid_signature', false, $payload, 'IPG HMAC-SHA256 signature mismatch.');
            return response()->json(['status' => 'error', 'message' => 'Invalid webhook signature'], 401);
        }

        if ($amount <= 0 || !in_array($status, ['success', 'completed', 'paid', 'captured'])) {
            return response()->json(['status' => 'ignored', 'message' => 'Non-actionable IPG event'], 200);
        }

        // Duplicate check
        $already = DB::table('payment_webhook_logs')
            ->where('payment_reference', $paymentRef)
            ->where('status', 'processed')
            ->exists();

        if ($already) {
            return response()->json(['status' => 'duplicate', 'message' => 'Transaction already processed'], 200);
        }

        // Match account
        $accountId = $request->input('installment_account_id');
        if (!$accountId) {
            if (preg_match('/(?:INST|HP)-(\d+)/i', $orderId, $matches)) {
                $accountId = (int) $matches[1];
            } else {
                $acc = DB::table('installment_accounts')
                    ->where('document_number', $orderId)
                    ->orWhere('reference', $orderId)
                    ->orWhere('id', is_numeric($orderId) ? (int)$orderId : 0)
                    ->first();
                if ($acc) $accountId = $acc->id;
            }
        }

        if (!$accountId) {
            return response()->json(['status' => 'error', 'message' => 'Target account could not be resolved'], 404);
        }

        $account = DB::table('installment_accounts')->where('id', $accountId)->first();
        if (!$account) {
            return response()->json(['status' => 'error', 'message' => 'Account not found'], 404);
        }

        try {
            $actor = $this->resolveWebhookActor((int) $account->branch_id);
            $installmentService->collect($actor, $accountId, [
                'amount' => number_format($amount, 2, '.', ''),
                'method' => 'bank_transfer',
                'external_reference' => "IPG-{$paymentRef}",
                'idempotency_key' => (string) Str::uuid(),
            ]);

            DB::table('payment_webhook_logs')->insert([
                'gateway' => $gateway,
                'webhook_id' => (string) Str::uuid(),
                'order_id' => $orderId,
                'payment_reference' => $paymentRef,
                'amount' => $amount,
                'currency' => 'LKR',
                'status' => 'processed',
                'signature_valid' => true,
                'installment_account_id' => $accountId,
                'customer_id' => $account->customer_id,
                'payload' => json_encode($payload),
                'error_message' => null,
                'processed_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return response()->json(['status' => 'success', 'account_id' => $accountId, 'amount' => $amount], 200);
        } catch (\Throwable $e) {
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 500);
        }
    }

    public function logs(Request $request): JsonResponse
    {
        Gate::authorize('reports.view');

        $query = DB::table('payment_webhook_logs as w')
            ->leftJoin('installment_accounts as a', 'a.id', '=', 'w.installment_account_id')
            ->leftJoin('customers as c', 'c.id', '=', 'w.customer_id');

        if (! $request->user()->hasRole('Super Administrator')) {
            $query->whereIn('a.branch_id', $request->user()->branches()->select('branches.id'));
        }

        if ($request->filled('branch_id')) {
            $branchId = $request->integer('branch_id');
            BranchAccess::ensure($request->user(), $branchId);
            $query->where('a.branch_id', $branchId);
        }

        if ($request->filled('gateway')) {
            $query->where('w.gateway', $request->input('gateway'));
        }
        if ($request->filled('status')) {
            $query->where('w.status', $request->input('status'));
        }

        $logs = $query->select(
            'w.*',
            DB::raw('COALESCE(a.document_number, a.reference) as account_number'),
            'c.name as customer_name',
            'c.phone as customer_phone'
        )->latest('w.id')->paginate($request->integer('per_page', 25));

        return response()->json($logs);
    }

    private function resolveWebhookActor(int $branchId): User
    {
        $branchUsers = User::query()
            ->where('active', true)
            ->whereHas('branches', fn ($q) => $q->where('branches.id', $branchId))
            ->orderBy('id')
            ->get();

        foreach ($branchUsers as $candidate) {
            if ($candidate->can('collections.create')) {
                return $candidate;
            }
        }

        $superAdmins = User::query()
            ->where('active', true)
            ->role('Super Administrator')
            ->orderBy('id')
            ->get();

        foreach ($superAdmins as $admin) {
            if ($admin->can('collections.create')) {
                return $admin;
            }
        }

        throw new \RuntimeException('No active authorized collector account found to process payment webhook.');
    }

    private function logWebhookFailure(
        string $gateway,
        string $paymentReference,
        string $orderId,
        float $amount,
        string $currency,
        string $status,
        bool $signatureValid,
        array $payload,
        string $errorMessage
    ): void {
        DB::table('payment_webhook_logs')->insert([
            'gateway' => $gateway,
            'webhook_id' => $paymentReference ?: (string) Str::uuid(),
            'order_id' => $orderId,
            'payment_reference' => $paymentReference,
            'amount' => $amount,
            'currency' => $currency,
            'status' => $status,
            'signature_valid' => $signatureValid,
            'payload' => json_encode($payload),
            'error_message' => $errorMessage,
            'processed_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
