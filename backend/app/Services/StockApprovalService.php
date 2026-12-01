<?php

namespace App\Services;

use App\Models\InventoryLocation;
use App\Models\User;
use App\Support\BranchAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

class StockApprovalService
{
    public function propose(User $actor, array $data): array
    {
        Gate::forUser($actor)->authorize('inventory.adjust');

        return app(IdempotencyService::class)->run($actor, 'inventory.propose', $data['idempotency_key'], $data, function () use ($actor, $data) {
            $location = InventoryLocation::findOrFail($data['location_id']);
            BranchAccess::ensure($actor, $location->branch_id);
            abort_unless($location->type === 'warehouse', 422, 'Adjustments require a warehouse.');
            if (! empty($data['destination_id'])) {
                $destination = InventoryLocation::findOrFail($data['destination_id']);
                BranchAccess::ensure($actor, $destination->branch_id);
                abort_unless($destination->type === 'warehouse', 422, 'Transfers require warehouses.');
            }
            $reference = (string) Str::uuid();
            $id = DB::table('stock_adjustment_requests')->insertGetId(['reference' => $reference, 'branch_id' => $location->branch_id, 'created_by' => $actor->id,
                'payload' => json_encode($data, JSON_THROW_ON_ERROR), 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
            app(AuditService::class)->record($actor->id, $location->branch_id, 'inventory.propose', 'stock_adjustment', $id);

            return ['id' => $id, 'reference' => $reference, 'status' => 'pending'];
        });
    }

    public function approve(User $actor, int $id, string $key): array
    {
        Gate::forUser($actor)->authorize('inventory.approve');

        return app(IdempotencyService::class)->run($actor, 'inventory.approve', $key, ['request_id' => $id], function () use ($actor, $id) {
            $request = DB::table('stock_adjustment_requests')->where('id', $id)->lockForUpdate()->first();
            abort_unless($request, 404);
            BranchAccess::ensure($actor, $request->branch_id);
            abort_if($request->created_by === $actor->id, 403, 'Maker cannot approve their own stock adjustment.');
            abort_unless($request->status === 'pending', 409, 'Request already processed.');
            $result = app(StockService::class)->adjust($actor, json_decode($request->payload, true, flags: JSON_THROW_ON_ERROR));
            DB::table('stock_adjustment_requests')->where('id', $id)->update(['approved_by' => $actor->id, 'status' => 'approved', 'updated_at' => now()]);

            return $result + ['request_id' => $id, 'status' => 'approved'];
        });
    }

    public function reject(User $actor, int $id, ?string $reason = null): array
    {
        Gate::forUser($actor)->authorize('inventory.approve');

        $request = DB::table('stock_adjustment_requests')->where('id', $id)->lockForUpdate()->first();
        abort_unless($request, 404);
        BranchAccess::ensure($actor, $request->branch_id);
        abort_unless($request->status === 'pending', 409, 'Request already processed.');

        DB::table('stock_adjustment_requests')->where('id', $id)->update([
            'approved_by' => $actor->id,
            'status' => 'rejected',
            'updated_at' => now(),
        ]);

        app(AuditService::class)->record($actor->id, $request->branch_id, 'inventory.reject', 'stock_adjustment', $id, ['reason' => $reason]);

        return ['request_id' => $id, 'status' => 'rejected'];
    }
}
