<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;

class IdempotencyService
{
    public function run(User $user, string $action, string $key, array $payload, callable $operation): array
    {
        return DB::transaction(function () use ($user, $action, $key, $payload, $operation) {
            // Serializes requests by actor, including first use of a new key.
            User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $hash = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
            $row = DB::table('idempotency_keys')->where(['user_id' => $user->id, 'action' => $action, 'key' => $key])->first();
            if ($row) {
                abort_unless(hash_equals($row->request_hash, $hash), 409, 'Idempotency key was used with different data.');

                return json_decode($row->response, true, flags: JSON_THROW_ON_ERROR);
            }
            $response = $operation();
            DB::table('idempotency_keys')->insert(['user_id' => $user->id, 'action' => $action, 'key' => $key, 'request_hash' => $hash,
                'response' => json_encode($response, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);

            return $response;
        }, 3);
    }
}
