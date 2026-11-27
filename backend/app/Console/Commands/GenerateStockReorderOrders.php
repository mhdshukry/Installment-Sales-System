<?php

namespace App\Console\Commands;

use App\Models\InventoryLocation;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\DocumentNumberService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class GenerateStockReorderOrders extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'inventory:auto-reorder 
                            {--dry-run : Simulate and display low-stock items without creating purchase orders}
                            {--branch= : Filter by specific branch ID}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Scan warehouse inventory levels against reorder thresholds and generate draft replenishment Purchase Orders';

    /**
     * Execute the console command.
     */
    public function handle(DocumentNumberService $docService): int
    {
        $isDryRun = (bool) $this->option('dry-run');
        $branchFilter = $this->option('branch');

        $this->info('Scanning inventory across warehouses for items below reorder thresholds...');

        if ($isDryRun) {
            $this->warn('Running in DRY-RUN mode: No purchase orders will be inserted.');
        }

        // Get an authorized actor for system-generated procurement
        $actorId = DB::table('model_has_roles')
            ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->join('users', 'users.id', '=', 'model_has_roles.model_id')
            ->where('model_has_roles.model_type', User::class)
            ->whereIn('roles.name', ['Super Administrator', 'Company Administrator'])
            ->value('users.id')
            ?? DB::table('users')->orderBy('id')->value('id');

        if (!$actorId) {
            $this->error('No administrative user found for purchase order attribution.');
            return Command::FAILURE;
        }

        // Find items in warehouse locations where available <= reorder_level
        $query = DB::table('v_stock_availability as s')
            ->join('products as p', 'p.id', '=', 's.product_id')
            ->join('inventory_locations as l', 'l.id', '=', 's.inventory_location_id')
            ->join('warehouses as w', 'w.id', '=', 'l.warehouse_id')
            ->where('l.type', 'warehouse')
            ->where('p.active', true)
            ->where('p.reorder_level', '>', 0)
            ->where('w.active', true)
            ->select(
                's.branch_id',
                'w.id as warehouse_id',
                'w.name as warehouse_name',
                'p.id as product_id',
                'p.name as product_name',
                'p.sku',
                'p.cost_price',
                'p.reorder_level',
                DB::raw('SUM(s.available) as total_available')
            )
            ->groupBy(
                's.branch_id',
                'w.id',
                'w.name',
                'p.id',
                'p.name',
                'p.sku',
                'p.cost_price',
                'p.reorder_level'
            )
            ->havingRaw('total_available <= p.reorder_level');

        if ($branchFilter) {
            $query->where('s.branch_id', $branchFilter);
        }

        $lowStockItems = $query->get();

        if ($lowStockItems->isEmpty()) {
            $this->info('All warehouse stock levels are healthy. No items below reorder thresholds.');
            return Command::SUCCESS;
        }

        $this->info("Found {$lowStockItems->count()} low-stock item lines requiring replenishment.");

        // Group by branch & warehouse, find active suppliers
        $ordersToCreate = [];
        $skippedExisting = 0;

        foreach ($lowStockItems as $item) {
            // Check if there is already an open / pending / draft PO for this product in this warehouse
            $hasOpenPO = DB::table('purchase_items as pi')
                ->join('purchases as pur', 'pur.id', '=', 'pi.purchase_id')
                ->where('pur.warehouse_id', $item->warehouse_id)
                ->where('pi.product_id', $item->product_id)
                ->whereIn('pur.status', ['pending', 'draft'])
                ->exists();

            if ($hasOpenPO) {
                $skippedExisting++;
                continue;
            }

            // Find an active supplier in the same branch
            $supplier = Supplier::where('branch_id', $item->branch_id)
                ->where('active', true)
                ->orderBy('id')
                ->first();

            if (!$supplier) {
                $this->warn("No active supplier found in Branch #{$item->branch_id} for SKU {$item->sku}. Skipping.");
                continue;
            }

            $suggestedQty = max(10, (int) round(($item->reorder_level * 2) - $item->total_available));
            $unitCost = (float) $item->cost_price > 0 ? (float) $item->cost_price : 1000.00;
            $lineTotal = $suggestedQty * $unitCost;

            $groupKey = "{$item->warehouse_id}-{$supplier->id}";
            if (!isset($ordersToCreate[$groupKey])) {
                $ordersToCreate[$groupKey] = [
                    'branch_id' => $item->branch_id,
                    'warehouse_id' => $item->warehouse_id,
                    'warehouse_name' => $item->warehouse_name,
                    'supplier_id' => $supplier->id,
                    'supplier_name' => $supplier->name,
                    'items' => [],
                    'total' => 0,
                ];
            }

            $ordersToCreate[$groupKey]['items'][] = [
                'product_id' => $item->product_id,
                'product_name' => $item->product_name,
                'sku' => $item->sku,
                'quantity' => $suggestedQty,
                'unit_cost' => $unitCost,
                'line_total' => $lineTotal,
                'available' => (float) $item->total_available,
                'reorder_level' => (float) $item->reorder_level,
            ];
            $ordersToCreate[$groupKey]['total'] += $lineTotal;
        }

        if (empty($ordersToCreate)) {
            $this->info("All low stock items already have active replenishment purchase orders pending. (Skipped: {$skippedExisting})");
            return Command::SUCCESS;
        }

        $createdCount = 0;
        $tableRows = [];

        foreach ($ordersToCreate as $orderData) {
            if ($isDryRun) {
                $docNumber = "PUR-{$orderData['branch_id']}-SIMULATED";
            } else {
                $docNumber = DB::transaction(function () use ($orderData, $docService, $actorId) {
                    $num = $docService->next((int) $orderData['branch_id'], 'PUR');
                    $purchase = Purchase::create([
                        'reference' => (string) Str::uuid(),
                        'document_number' => $num,
                        'branch_id' => $orderData['branch_id'],
                        'warehouse_id' => $orderData['warehouse_id'],
                        'supplier_id' => $orderData['supplier_id'],
                        'created_by' => $actorId,
                        'total' => $orderData['total'],
                        'status' => 'pending',
                        'is_draft' => true,
                        'expected_on' => Carbon::now()->addDays(7)->toDateString(),
                        'notes' => 'Automated replenishment draft generated by ERP stock threshold monitor.',
                        'revision' => 1,
                    ]);

                    foreach ($orderData['items'] as $item) {
                        $purchase->items()->create([
                            'product_id' => $item['product_id'],
                            'quantity' => $item['quantity'],
                            'unit_cost' => $item['unit_cost'],
                            'line_total' => $item['line_total'],
                        ]);
                    }

                    return $num;
                });
            }

            $createdCount++;
            $itemSummary = count($orderData['items']) . ' SKU(s)';
            $tableRows[] = [
                $docNumber,
                $orderData['warehouse_name'],
                $orderData['supplier_name'],
                $itemSummary,
                number_format($orderData['total'], 2),
                $isDryRun ? 'Simulated' : 'Created (Draft)',
            ];
        }

        $this->newLine();
        $this->table(
            ['PO Document Number', 'Destination Warehouse', 'Supplier', 'Items', 'Total Value (LKR)', 'Status'],
            $tableRows
        );

        $this->info("Completed inventory replenishment scan. Draft Purchase Orders processed: {$createdCount} (Already pending: {$skippedExisting}).");

        return Command::SUCCESS;
    }
}
