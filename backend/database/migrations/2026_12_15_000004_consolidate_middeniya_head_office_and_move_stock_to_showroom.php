<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        $headOffice = DB::table('branches')->where('code', 'TG-HO-MID')->first();
        if (! $headOffice) {
            return;
        }

        $showroomWh = DB::table('warehouses')
            ->where('branch_id', $headOffice->id)
            ->where('warehouse_type', 'showroom')
            ->orderBy('id')
            ->first();

        $reserveWh = DB::table('warehouses')
            ->where('branch_id', $headOffice->id)
            ->where('warehouse_type', 'warehouse')
            ->orderBy('id')
            ->first();

        $showroomLoc = $showroomWh
            ? DB::table('inventory_locations')->where('warehouse_id', $showroomWh->id)->first()
            : null;

        $reserveLoc = $reserveWh
            ? DB::table('inventory_locations')->where('warehouse_id', $reserveWh->id)->first()
            : null;

        // 1. Consolidate redundant TG-SR-MID branch & its duplicate Showroom into Head Office
        $dupBranch = DB::table('branches')->where('code', 'TG-SR-MID')->first();
        if ($dupBranch && $dupBranch->id !== $headOffice->id) {
            $dupWarehouses = DB::table('warehouses')->where('branch_id', $dupBranch->id)->get();
            foreach ($dupWarehouses as $dw) {
                $dupLoc = DB::table('inventory_locations')->where('warehouse_id', $dw->id)->first();
                if ($dupLoc && $showroomLoc) {
                    $this->moveLocationRecords($dupLoc->id, $showroomLoc->id);
                }
                if ($showroomWh && Schema::hasColumn('purchases', 'warehouse_id')) {
                    DB::table('purchases')->where('warehouse_id', $dw->id)->update(['warehouse_id' => $showroomWh->id]);
                }
                if ($showroomWh && Schema::hasTable('trips') && Schema::hasColumn('trips', 'warehouse_id')) {
                    DB::table('trips')->where('warehouse_id', $dw->id)->update(['warehouse_id' => $showroomWh->id]);
                }
                if ($dupLoc) {
                    DB::table('inventory_locations')->where('id', $dupLoc->id)->delete();
                }
                DB::table('warehouses')->where('id', $dw->id)->delete();
            }

            if (Schema::hasTable('branch_user')) {
                $userIds = DB::table('branch_user')->where('branch_id', $dupBranch->id)->pluck('user_id');
                foreach ($userIds as $uid) {
                    DB::table('branch_user')->insertOrIgnore([
                        'branch_id' => $headOffice->id,
                        'user_id' => $uid,
                    ]);
                }
                DB::table('branch_user')->where('branch_id', $dupBranch->id)->delete();
            }

            foreach ([
                'bank_accounts',
                'staff',
                'customers',
                'suppliers',
                'vehicles',
                'routes',
                'trips',
                'purchases',
                'sales',
                'pending_installment_sales',
                'expenses',
                'quotations',
                'cash_shifts',
                'cash_transfers',
                'inventory_locations',
            ] as $tbl) {
                if (Schema::hasTable($tbl) && Schema::hasColumn($tbl, 'branch_id')) {
                    DB::table($tbl)->where('branch_id', $dupBranch->id)->update(['branch_id' => $headOffice->id]);
                }
            }

            DB::table('branches')->where('id', $dupBranch->id)->delete();
        }

        // 2. Move pre-existing stock out of Reserve Warehouse into Head Office Showroom
        //    so Showroom owns all current stock and Warehouse starts empty for manual transfers.
        if ($reserveLoc && $showroomLoc) {
            $hasBalancesInReserve = Schema::hasTable('stock_balances')
                && DB::table('stock_balances')->where('inventory_location_id', $reserveLoc->id)->exists();
            $hasNetMovementsInReserve = Schema::hasTable('stock_movements')
                && (float) DB::table('stock_movements')
                    ->where('inventory_location_id', $reserveLoc->id)
                    ->selectRaw('COALESCE(SUM(quantity), 0) as net_qty')
                    ->value('net_qty') > 0;
            $showroomHasMovements = Schema::hasTable('stock_movements')
                && DB::table('stock_movements')->where('inventory_location_id', $showroomLoc->id)->exists();

            if ($hasBalancesInReserve || ($hasNetMovementsInReserve && ! $showroomHasMovements)) {
                $this->moveLocationRecords($reserveLoc->id, $showroomLoc->id);
                if ($reserveWh && $showroomWh && Schema::hasTable('trips') && Schema::hasColumn('trips', 'warehouse_id')) {
                    DB::table('trips')->where('warehouse_id', $reserveWh->id)->update(['warehouse_id' => $showroomWh->id]);
                }
            }
        }
    }

    private function moveLocationRecords(int $fromLocId, int $toLocId): void
    {
        if ($fromLocId === $toLocId) {
            return;
        }

        if (Schema::hasTable('stock_balances')) {
            $rows = DB::table('stock_balances')->where('inventory_location_id', $fromLocId)->get();
            foreach ($rows as $row) {
                $exists = DB::table('stock_balances')
                    ->where('inventory_location_id', $toLocId)
                    ->where('product_id', $row->product_id)
                    ->first();
                if ($exists) {
                    DB::table('stock_balances')->where('id', $exists->id)->update([
                        'quantity' => (float) $exists->quantity + (float) $row->quantity,
                        'reserved' => (float) $exists->reserved + (float) $row->reserved,
                        'quarantined' => (float) ($exists->quarantined ?? 0) + (float) ($row->quarantined ?? 0),
                    ]);
                    DB::table('stock_balances')->where('id', $row->id)->delete();
                } else {
                    DB::table('stock_balances')->where('id', $row->id)->update(['inventory_location_id' => $toLocId]);
                }
            }
        }

        // stock_movements is append-only (enforced by DB trigger): emit compensating transfer_out / transfer_in entries
        if (Schema::hasTable('stock_movements')) {
            $productNets = DB::table('stock_movements')
                ->where('inventory_location_id', $fromLocId)
                ->groupBy('product_id')
                ->selectRaw('product_id, COALESCE(SUM(quantity), 0) as net_qty')
                ->get();

            $actorId = DB::table('users')->orderBy('id')->value('id') ?? 1;
            $now = now();

            foreach ($productNets as $pn) {
                $qty = round((float) $pn->net_qty, 3);
                if ($qty <= 0) {
                    continue;
                }

                $unitCost = (float) (DB::table('stock_balances')
                    ->where('inventory_location_id', $toLocId)
                    ->where('product_id', $pn->product_id)
                    ->value('average_cost')
                    ?? DB::table('products')->where('id', $pn->product_id)->value('cost_price')
                    ?? 0);

                $opId = (string) Str::uuid();
                DB::table('stock_movements')->insert([
                    [
                        'reference' => 'RELOC-OUT-' . strtoupper(Str::random(8)),
                        'operation_id' => $opId,
                        'inventory_location_id' => $fromLocId,
                        'product_id' => $pn->product_id,
                        'actor_id' => $actorId,
                        'sale_id' => null,
                        'quantity' => number_format(-$qty, 3, '.', ''),
                        'type' => 'transfer_out',
                        'reason' => 'Initial Showroom Baseline Relocation (Out from Warehouse)',
                        'unit_cost' => number_format($unitCost, 2, '.', ''),
                        'created_at' => $now,
                    ],
                    [
                        'reference' => 'RELOC-IN-' . strtoupper(Str::random(8)),
                        'operation_id' => $opId,
                        'inventory_location_id' => $toLocId,
                        'product_id' => $pn->product_id,
                        'actor_id' => $actorId,
                        'sale_id' => null,
                        'quantity' => number_format($qty, 3, '.', ''),
                        'type' => 'transfer_in',
                        'reason' => 'Initial Showroom Baseline Relocation (Received in Showroom)',
                        'unit_cost' => number_format($unitCost, 2, '.', ''),
                        'created_at' => $now,
                    ],
                ]);
            }
        }

        foreach (['product_serials', 'product_batches', 'sales', 'pending_installment_sales'] as $tbl) {
            if (Schema::hasTable($tbl) && Schema::hasColumn($tbl, 'inventory_location_id')) {
                DB::table($tbl)->where('inventory_location_id', $fromLocId)->update(['inventory_location_id' => $toLocId]);
            }
        }
    }

    public function down(): void
    {
        // Consolidation migration — irreversible cleanly by intent.
    }
};
