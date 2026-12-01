<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\IntegrationSetting;
use App\Services\AuditService;
use App\Support\BranchAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;

class NotificationController extends Controller
{
    public function settings(Request $r)
    {
        Gate::authorize('sms.configure');
        $setting = IntegrationSetting::firstOrCreate(['provider' => 'textlk'], ['enabled' => false]);
        $credentials = $setting->credentials ?? [];

        return [
            'enabled' => (bool) $setting->enabled,
            'sender_id' => $credentials['sender_id'] ?? 'INSTAL365',
            'gateway_url' => $credentials['gateway_url'] ?? 'https://app.text.lk/api/v3/sms/send',
            'has_api_token' => ! empty($credentials['api_token']),
            'provider' => 'textlk',
            'provider_name' => 'Text.lk (Sri Lanka Direct Gateway)',
            'delivery_window' => '08:00 - 19:00 (SLST)',
        ];
    }

    public function saveSettings(Request $r)
    {
        Gate::authorize('sms.configure');
        $data = $r->validate([
            'enabled' => 'required|boolean',
            'sender_id' => 'required|string|max:11',
            'gateway_url' => 'nullable|url|max:255',
            'api_token' => 'sometimes|nullable|string|max:2048',
        ]);

        return DB::transaction(function () use ($r, $data) {
            $setting = IntegrationSetting::firstOrCreate(['provider' => 'textlk'], ['enabled' => false]);
            $credentials = $setting->credentials ?? [];
            $credentials['sender_id'] = trim($data['sender_id']);
            $credentials['gateway_url'] = !empty($data['gateway_url']) ? trim($data['gateway_url']) : 'https://app.text.lk/api/v3/sms/send';

            if (!empty($data['api_token'])) {
                $credentials['api_token'] = trim($data['api_token']);
            }

            abort_if($data['enabled'] && empty($credentials['api_token']), 422, 'An API token is required before enabling the SMS gateway.');

            $setting->update([
                'enabled' => $data['enabled'],
                'credentials' => $credentials,
            ]);

            app(AuditService::class)->record($r->user()->id, null, 'sms.configure', 'integration', $setting->id, [
                'enabled' => $data['enabled'],
                'token_rotated' => !empty($data['api_token']),
            ]);

            return response()->noContent();
        });
    }

    public function testSend(Request $r)
    {
        Gate::authorize('sms.configure');

        $data = $r->validate([
            'phone' => 'required|string|min:9|max:20',
            'message' => 'required|string|max:640',
        ]);

        return $this->dispatchOutboxMessage($r, [
            'phone' => $data['phone'],
            'message' => $data['message'],
            'template' => 'test',
            'is_test' => true,
        ]);
    }

    public function sendCustomSms(Request $r)
    {
        Gate::authorize('sms.configure');

        $data = $r->validate([
            'phone' => 'required|string|min:9|max:20',
            'message' => 'required|string|max:640',
            'template' => 'nullable|string|max:60',
            'customer_id' => 'nullable|integer|exists:customers,id',
            'branch_id' => 'nullable|integer|exists:branches,id',
        ]);

        return $this->dispatchOutboxMessage($r, [
            'phone' => $data['phone'],
            'message' => $data['message'],
            'template' => !empty($data['template']) ? trim((string) $data['template']) : 'manual',
            'customer_id' => $data['customer_id'] ?? null,
            'branch_id' => $data['branch_id'] ?? null,
            'is_test' => false,
        ]);
    }

    private function normalizeSlPhone(string $rawPhone): string
    {
        $phone = preg_replace('/\D/', '', $rawPhone);
        if (preg_match('/^0\d{9}$/', $phone)) {
            $phone = '94' . substr($phone, 1);
        }

        if (! preg_match('/^94\d{9}$/', $phone)) {
            abort(422, 'Invalid Sri Lankan mobile number format. Please provide format 07XXXXXXXX or 947XXXXXXXX.');
        }

        return $phone;
    }

    private function dispatchOutboxMessage(Request $r, array $options, ?int $existingOutboxId = null)
    {
        $setting = IntegrationSetting::where('provider', 'textlk')->first();
        $credentials = $setting?->credentials ?? [];

        if (empty($credentials['api_token']) || empty($credentials['sender_id'])) {
            abort(422, 'SMS gateway credentials (API Token & Sender ID) are not configured. Please save credentials first.');
        }

        $phone = $this->normalizeSlPhone((string) $options['phone']);
        $gatewayUrl = $credentials['gateway_url'] ?? 'https://app.text.lk/api/v3/sms/send';
        $message = trim((string) $options['message']);
        $template = (string) ($options['template'] ?? 'manual');
        $isTest = (bool) ($options['is_test'] ?? false);
        $isMock = str_starts_with($credentials['api_token'], 'mock_') || $credentials['api_token'] === 'test_token';

        if (! empty($options['branch_id'])) {
            $branchId = (int) $options['branch_id'];
            BranchAccess::ensure($r->user(), $branchId);
        } else {
            $branchId = $r->user()->branches()->first()?->id ?? 1;
        }

        $customerId = ! empty($options['customer_id'])
            ? (int) $options['customer_id']
            : (DB::table('customers')->where('phone', 'like', '%' . substr($phone, -9))->value('id')
                ?? DB::table('customers')->value('id'));

        if (! $customerId) {
            abort(422, 'No customer record found to attach the SMS outbox log.');
        }

        $customerName = DB::table('customers')->where('id', $customerId)->value('name');
        $payloadJson = json_encode([
            'phone' => $phone,
            'message' => $message,
            'template' => $template,
            'customer_name' => $customerName,
            'test' => $isTest,
            'sender' => $r->user()->name,
        ], JSON_THROW_ON_ERROR);

        if ($existingOutboxId) {
            $outboxId = $existingOutboxId;
            DB::table('sms_outbox')->where('id', $outboxId)->update([
                'branch_id' => $branchId,
                'customer_id' => $customerId,
                'template' => $template,
                'payload' => $payloadJson,
                'status' => 'pending',
                'error_code' => null,
                'updated_at' => now(),
            ]);
        } else {
            $prefix = $isTest ? 'test_send_' : 'manual_sms_';
            $outboxId = DB::table('sms_outbox')->insertGetId([
                'event_key' => $prefix . uniqid('', true),
                'branch_id' => $branchId,
                'customer_id' => $customerId,
                'template' => $template,
                'payload' => $payloadJson,
                'status' => 'pending',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        if ($isMock) {
            $mockUid = 'MOCK-SMS-' . date('YmdHis') . '-' . rand(1000, 9999);
            DB::table('sms_outbox')->where('id', $outboxId)->update([
                'status' => 'sent',
                'provider_id' => $mockUid,
                'sent_at' => now(),
                'updated_at' => now(),
            ]);

            return response()->json([
                'id' => $outboxId,
                'status' => 'success',
                'message' => $isTest
                    ? 'Simulated test SMS successfully dispatched.'
                    : 'Simulated SMS notification dispatched and logged.',
                'recipient' => $phone,
                'provider_id' => $mockUid,
                'is_mock' => true,
            ]);
        }

        try {
            $response = Http::acceptJson()
                ->withToken($credentials['api_token'])
                ->connectTimeout(5)
                ->timeout(15)
                ->post($gatewayUrl, [
                    'recipient' => $phone,
                    'sender_id' => $credentials['sender_id'],
                    'type' => 'plain',
                    'message' => $message,
                ]);

            $body = $response->json();

            if ($response->successful() && in_array($body['status'] ?? null, [true, 'success'], true)) {
                $providerId = $body['data']['uid'] ?? $body['data']['sms_id'] ?? ('TXT-' . uniqid());
                DB::table('sms_outbox')->where('id', $outboxId)->update([
                    'status' => 'sent',
                    'provider_id' => $providerId,
                    'sent_at' => now(),
                    'updated_at' => now(),
                ]);

                return response()->json([
                    'id' => $outboxId,
                    'status' => 'success',
                    'message' => $isTest
                        ? 'Live test SMS successfully sent via Text.lk gateway.'
                        : 'SMS notification sent successfully via Text.lk gateway.',
                    'recipient' => $phone,
                    'provider_id' => $providerId,
                    'response' => $body,
                ]);
            }

            $err = $body['message'] ?? $body['error'] ?? 'Provider rejected transmission';
            DB::table('sms_outbox')->where('id', $outboxId)->update([
                'status' => 'failed',
                'error_code' => is_string($err) ? substr($err, 0, 100) : 'provider_error',
                'updated_at' => now(),
            ]);

            return response()->json([
                'id' => $outboxId,
                'status' => 'error',
                'message' => 'SMS Gateway Error: ' . (is_string($err) ? $err : json_encode($err)),
                'raw_response' => $body,
            ], 422);
        } catch (\Throwable $e) {
            DB::table('sms_outbox')->where('id', $outboxId)->update([
                'status' => 'failed',
                'error_code' => substr($e->getMessage(), 0, 100),
                'updated_at' => now(),
            ]);

            return response()->json([
                'id' => $outboxId,
                'status' => 'error',
                'message' => 'Failed to reach SMS gateway server: ' . $e->getMessage(),
            ], 500);
        }
    }

    public function templates()
    {
        Gate::authorize('sms.configure');

        $this->ensureDefaultTemplates();

        return DB::table('sms_templates')->orderBy('code')->get();
    }

    private function ensureDefaultTemplates(): void
    {
        $defaults = [
            'sale' => [
                'body' => 'Dear {{name}}, thank you for your purchase of {{item}} (Total: {{total}}). Agreement: {{account}}. Support: {{support_phone}}. T.G. Electronics',
                'active' => 1,
            ],
            'collection' => [
                'body' => 'Dear {{name}}, payment of {{amount}} received for Agreement {{account}}. Remaining balance: {{balance}}. Receipt: {{receipt_no}}. T.G. Electronics',
                'active' => 1,
            ],
            'settlement' => [
                'body' => 'Congratulations {{name}}! Agreement {{account}} is fully settled. Thank you for choosing T.G. Electronics. Call {{support_phone}} for your clearance certificate.',
                'active' => 1,
            ],
            'reversal' => [
                'body' => 'Notice: Payment receipt {{receipt_no}} for Agreement {{account}} of amount {{amount}} has been reversed. Current balance: {{balance}}. T.G. Electronics',
                'active' => 1,
            ],
            'overdue' => [
                'body' => 'Urgent Reminder: Monthly installment of {{amount}} for Agreement {{account}} is overdue. Please settle immediately to avoid late penalties. Hotline: {{support_phone}}',
                'active' => 1,
            ],
            'birthday' => [
                'body' => 'Happy Birthday, {{name}}! Wishing you joy & prosperity. Visit any T.G. Electronics showroom this week to claim your exclusive loyalty discount!',
                'active' => 1,
            ],
        ];

        foreach ($defaults as $code => $tpl) {
            $exists = DB::table('sms_templates')->where('code', $code)->exists();
            if (! $exists) {
                DB::table('sms_templates')->insert([
                    'code' => $code,
                    'body' => $tpl['body'],
                    'active' => $tpl['active'],
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    public function saveTemplate(Request $r, string $code)
    {
        Gate::authorize('sms.configure');
        $data = $r->validate(['body' => 'required|string|max:1200', 'active' => 'required|boolean']);
        DB::table('sms_templates')->updateOrInsert(['code' => $code], $data + ['updated_at' => now(), 'created_at' => now()]);
        app(AuditService::class)->record($r->user()->id, null, 'sms.template', 'sms_template', $code);

        return response()->noContent();
    }

    public function logs(Request $r)
    {
        Gate::authorize('sms.view');

        $query = DB::table('sms_outbox as o')
            ->leftJoin('customers as c', 'c.id', '=', 'o.customer_id')
            ->leftJoin('branches as b', 'b.id', '=', 'o.branch_id')
            ->select(
                'o.id',
                'o.event_key',
                'o.branch_id',
                'o.customer_id',
                'o.template',
                'o.payload',
                'o.status',
                'o.attempts',
                'o.provider_id',
                'o.error_code',
                'o.sent_at',
                'o.created_at',
                'c.name as customer_name',
                'c.phone as customer_phone',
                'b.name as branch_name'
            )
            ->latest('o.id');

        if (! $r->user()->hasRole('Super Administrator')) {
            $query->whereIn('o.branch_id', $r->user()->branches()->select('branches.id'));
        }

        if ($r->filled('status') && $r->status !== 'all') {
            $query->where('o.status', $r->status);
        }

        if ($r->filled('template') && $r->template !== 'all') {
            $query->where('o.template', $r->template);
        }

        return $query->paginate((int) min(100, max(1, $r->integer('per_page', 25))));
    }

    public function showLog(Request $r, int $id)
    {
        Gate::authorize('sms.view');

        $query = DB::table('sms_outbox as o')
            ->leftJoin('customers as c', 'c.id', '=', 'o.customer_id')
            ->leftJoin('branches as b', 'b.id', '=', 'o.branch_id')
            ->select(
                'o.id',
                'o.event_key',
                'o.branch_id',
                'o.customer_id',
                'o.template',
                'o.payload',
                'o.status',
                'o.attempts',
                'o.provider_id',
                'o.error_code',
                'o.sent_at',
                'o.created_at',
                'c.name as customer_name',
                'c.phone as customer_phone',
                'b.name as branch_name'
            )
            ->where('o.id', $id);

        if (! $r->user()->hasRole('Super Administrator')) {
            $query->whereIn('o.branch_id', $r->user()->branches()->select('branches.id'));
        }

        $row = $query->first();
        abort_unless($row, 404, 'SMS log entry not found.');

        return response()->json($row);
    }

    public function updateLog(Request $r, int $id)
    {
        Gate::authorize('sms.configure');

        $row = DB::table('sms_outbox')->where('id', $id)->first();
        abort_unless($row, 404, 'SMS log entry not found.');
        BranchAccess::ensure($r->user(), (int) $row->branch_id);
        abort_if($row->status === 'sent', 422, 'Transmitted SMS logs are immutable. Send a revised SMS instead.');

        $data = $r->validate([
            'phone' => 'required|string|min:9|max:20',
            'message' => 'required|string|max:640',
            'template' => 'nullable|string|max:60',
            'customer_id' => 'nullable|integer|exists:customers,id',
            'branch_id' => 'nullable|integer|exists:branches,id',
            'dispatch' => 'sometimes|boolean',
        ]);

        $template = ! empty($data['template']) ? trim((string) $data['template']) : $row->template;

        if (! empty($data['dispatch'])) {
            return $this->dispatchOutboxMessage($r, [
                'phone' => $data['phone'],
                'message' => $data['message'],
                'template' => $template,
                'customer_id' => $data['customer_id'] ?? $row->customer_id,
                'branch_id' => $data['branch_id'] ?? $row->branch_id,
                'is_test' => false,
            ], $id);
        }

        $phone = $this->normalizeSlPhone((string) $data['phone']);
        $branchId = ! empty($data['branch_id']) ? (int) $data['branch_id'] : (int) $row->branch_id;
        BranchAccess::ensure($r->user(), $branchId);
        $customerId = ! empty($data['customer_id']) ? (int) $data['customer_id'] : (int) $row->customer_id;

        $existingPayload = is_string($row->payload) ? json_decode($row->payload, true) : (array) $row->payload;
        $updatedPayload = array_merge($existingPayload ?: [], [
            'phone' => $phone,
            'message' => trim((string) $data['message']),
            'template' => $template,
            'updated_by' => $r->user()->name,
        ]);

        DB::table('sms_outbox')->where('id', $id)->update([
            'branch_id' => $branchId,
            'customer_id' => $customerId,
            'template' => $template,
            'payload' => json_encode($updatedPayload, JSON_THROW_ON_ERROR),
            'updated_at' => now(),
        ]);

        app(AuditService::class)->record($r->user()->id, $branchId, 'sms.log_update', 'sms_outbox', $id);

        return $this->showLog($r, $id);
    }

    public function resendLog(Request $r, int $id)
    {
        Gate::authorize('sms.configure');
        $row = DB::table('sms_outbox')->where('id', $id)->first();
        abort_unless($row, 404, 'SMS log entry not found.');

        $payload = is_string($row->payload) ? json_decode($row->payload, true) : (array) $row->payload;
        $phone = $payload['phone'] ?? DB::table('customers')->where('id', $row->customer_id)->value('phone');
        abort_if(empty($phone), 422, 'No phone number found for this SMS log entry.');
        $message = $payload['message'] ?? $payload['body'] ?? ('Installment365 Notification (' . $row->template . ')');

        $resendRequest = Request::create('/api/v1/sms/test-send', 'POST', [
            'phone' => (string) $phone,
            'message' => (string) $message,
        ]);
        $resendRequest->setUserResolver(fn () => $r->user());

        return $this->testSend($resendRequest);
    }

    public function destroyLog(Request $r, int $id)
    {
        Gate::authorize('sms.configure');
        $row = DB::table('sms_outbox')->where('id', $id)->first();
        abort_unless($row, 404, 'SMS log entry not found.');
        DB::table('sms_outbox')->where('id', $id)->delete();
        app(AuditService::class)->record($r->user()->id, $row->branch_id, 'sms.log_delete', 'sms_outbox', $id);

        return response()->json(['message' => 'SMS log deleted successfully.']);
    }
}
