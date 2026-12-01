<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class AuditService
{
    public function record(int $actor, ?int $branch, string $action, string $type, int|string $id, array $changes = []): void
    {
        DB::table('audit_events')->insert(['actor_id' => $actor, 'branch_id' => $branch, 'action' => $action,
            'subject_type' => $type, 'subject_id' => (string) $id, 'changes' => json_encode($changes, JSON_THROW_ON_ERROR), 'created_at' => now()]);
    }
}
