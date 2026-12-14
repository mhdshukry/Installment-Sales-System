<?php

namespace App\Jobs;

use App\Models\Customer;
use App\Models\IntegrationSetting;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class SendSms implements ShouldQueue
{
    use Queueable;

    // No blind retry after a timeout: provider may already have accepted the SMS.
    public int $tries = 1;

    public int $timeout = 30;

    public function __construct(public int $outboxId)
    {
        $this->afterCommit();
    }

    public function handle(): void
    {
        $setting = IntegrationSetting::where('provider', 'textlk')->first();
        if (! $setting?->enabled) {
            return;
        }
        if (now()->hour < 8 || now()->hour >= 19) {
            return;
        }
        $outbox = DB::transaction(function () {
            $row = DB::table('sms_outbox')->where('id', $this->outboxId)->lockForUpdate()->first();
            if (! $row || $row->status !== 'pending' || $row->claimed_at !== null) {
                return null;
            }
            DB::table('sms_outbox')->where('id', $row->id)->update(['claimed_at' => now(), 'attempts' => DB::raw('attempts+1')]);

            return $row;
        });
        if (! $outbox) {
            return;
        }
        $customer = Customer::find($outbox->customer_id);
        $template = DB::table('sms_templates')->where('code', $outbox->template)->where('active', true)->first();
        $credentials = $setting->credentials;
        if (! $customer?->sms_consent || ! $template || empty($credentials['api_token']) || empty($credentials['sender_id'])) {
            $this->finish('disabled', 'not_configured_or_no_consent');

            return;
        }
        $phone = preg_replace('/\D/', '', (string) $customer->phone);
        if (preg_match('/^0\d{9}$/', $phone)) {
            $phone = '94'.substr($phone, 1);
        }
        if (! preg_match('/^94\d{9}$/', $phone)) {
            $this->finish('failed', 'invalid_recipient');

            return;
        }
        $payload = json_decode($outbox->payload, true, flags: JSON_THROW_ON_ERROR);
        if (! isset($payload['name'])) {
            $payload['name'] = $payload['customer_name'] ?? $customer->name ?? 'Valued Customer';
        }
        if (! isset($payload['customer_name'])) {
            $payload['customer_name'] = $payload['name'];
        }
        if (isset($payload['account']) && ! isset($payload['agreement_no'])) {
            $payload['agreement_no'] = $payload['account'];
        } elseif (isset($payload['agreement_no']) && ! isset($payload['account'])) {
            $payload['account'] = $payload['agreement_no'];
        }
        if (isset($payload['amount']) && ! isset($payload['amount_due'])) {
            $payload['amount_due'] = $payload['amount'];
        } elseif (isset($payload['amount_due']) && ! isset($payload['amount'])) {
            $payload['amount'] = $payload['amount_due'];
        }
        if (! isset($payload['support_phone'])) {
            $payload['support_phone'] = (string) (DB::table('system_settings')->where('key', 'support_phone')->value('value') ?? 'Hotline');
        }
        $replace = [];
        foreach ($payload as $key => $value) {
            if (is_scalar($value)) {
                $replace['{{'.$key.'}}'] = (string) $value;
            }
        }
        $message = strtr($template->body, $replace);
        if (preg_match('/\{\{.*?\}\}/', $message)) {
            $this->finish('failed', 'missing_template_value');

            return;
        }
        try {
            $response = Http::acceptJson()->withToken($credentials['api_token'])->connectTimeout(5)->timeout(15)
                ->post('https://app.text.lk/api/v3/sms/send', ['recipient' => $phone, 'sender_id' => $credentials['sender_id'], 'type' => 'plain', 'message' => $message]);
            $body = $response->json();
            if ($response->successful() && in_array($body['status'] ?? null, [true, 'success'], true)) {
                DB::table('sms_outbox')->where('id', $this->outboxId)->update(['status' => 'sent', 'provider_id' => $body['data']['uid'] ?? $body['data']['sms_id'] ?? null, 'sent_at' => now(), 'updated_at' => now()]);
            } else {
                $this->finish('failed', 'provider_rejected_or_unknown');
            }
        } catch (\Throwable) {
            $this->finish('failed', 'delivery_unknown_manual_review');
        }
    }

    private function finish(string $status, string $error): void
    {
        DB::table('sms_outbox')->where('id', $this->outboxId)->update(['status' => $status, 'error_code' => $error, 'updated_at' => now()]);
    }
}
