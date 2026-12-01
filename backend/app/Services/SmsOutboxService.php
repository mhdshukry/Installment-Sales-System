<?php

namespace App\Services;

use App\Models\IntegrationSetting;
use Illuminate\Support\Facades\DB;

class SmsOutboxService
{
    public function enqueue(string $key, int $branch, int $customer, string $template, array $payload): void
    {
        DB::table('sms_outbox')->insertOrIgnore(['event_key' => $key, 'branch_id' => $branch, 'customer_id' => $customer, 'template' => $template,
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR), 'status' => IntegrationSetting::where('provider', 'textlk')->where('enabled', true)->exists() ? 'pending' : 'disabled', 'created_at' => now(), 'updated_at' => now()]);
    }
}
