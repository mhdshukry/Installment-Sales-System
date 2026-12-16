<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use App\Models\Product;
use App\Models\InventoryLocation;

class ProductSerialSeeder extends Seeder
{
    private static int $imeiCounter = 1000001;
    private static int $serialCounter = 10001;
    private array $seenSerials = [];

    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $this->command?->info('Seeding pre-registered serial numbers for serialized products...');

        // Preload all existing serials from database to prevent collision
        $this->seenSerials = DB::table('product_serials')->pluck('number')->flip()->all();

        // 1. Ensure Kandy Showroom (Loc 14) has floor stock if it has none
        $kandyShowroom = InventoryLocation::find(14);
        if ($kandyShowroom) {
            $serializedProducts = Product::where('serial_tracked', true)->get();
            foreach ($serializedProducts as $p) {
                $hasBalance = DB::table('stock_balances')
                    ->where('product_id', $p->id)
                    ->where('inventory_location_id', 14)
                    ->exists();

                if (!$hasBalance) {
                    DB::table('stock_balances')->insert([
                        'product_id' => $p->id,
                        'inventory_location_id' => 14,
                        'quantity' => '4.000',
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }
        }

        // 2. Map of product SKU prefix to serial formatting
        $serialFormats = [
            'SAM-TV-55C700'   => ['type' => 'SN',   'prefix' => 'SN-SAM55-'],
            'LG-REF-260L-INV' => ['type' => 'SN',   'prefix' => 'SN-LG260-'],
            'SNG-WM-FL80'     => ['type' => 'SN',   'prefix' => 'SN-SNGWM-'],
            'SNY-TV-50X75K'   => ['type' => 'SN',   'prefix' => 'SN-SNY50-'],
            'ABN-AC-INV-12K'  => ['type' => 'SN',   'prefix' => 'SN-ABNAC-'],
            'APL-IP15-128-BLK'=> ['type' => 'IMEI', 'prefix' => '35892408'],
            'SAM-SMA54-5G'    => ['type' => 'IMEI', 'prefix' => '35481909'],
            'SNG-GST-4B-OVN'  => ['type' => 'SN',   'prefix' => 'SN-SNGGC-'],
            'SNY-HT-S40R'     => ['type' => 'SN',   'prefix' => 'SN-SNYSB-'],
            'LG-TV-43UR750'   => ['type' => 'SN',   'prefix' => 'SN-LG43-'],
        ];

        // 3. For each serial-tracked product and each location with stock
        $products = Product::where('serial_tracked', true)->get();
        $totalInserted = 0;

        foreach ($products as $product) {
            $format = $serialFormats[$product->sku] ?? [
                'type' => 'SN',
                'prefix' => 'SN-' . strtoupper(substr(preg_replace('/[^a-zA-Z0-9]/', '', $product->sku), 0, 8)) . '-',
            ];

            $balances = DB::table('stock_balances')
                ->where('product_id', $product->id)
                ->where('quantity', '>', 0)
                ->get();

            foreach ($balances as $b) {
                $locationId = $b->inventory_location_id;
                $stockQty = (int) ceil((float) $b->quantity);

                // Count available serials already in this location
                $existingCount = DB::table('product_serials')
                    ->where('product_id', $product->id)
                    ->where('inventory_location_id', $locationId)
                    ->where('status', 'available')
                    ->count();

                $needed = $stockQty - $existingCount;
                if ($needed <= 0) {
                    continue;
                }

                $inserts = [];
                for ($i = 1; $i <= $needed; $i++) {
                    $serialNumber = $this->nextUniqueSerial($format['type'], $format['prefix'], $locationId);

                    $inserts[] = [
                        'product_id' => $product->id,
                        'number' => $serialNumber,
                        'inventory_location_id' => $locationId,
                        'sale_id' => null,
                        'status' => 'available',
                        'created_at' => now(),
                        'updated_at' => now(),
                    ];
                }

                if (!empty($inserts)) {
                    DB::table('product_serials')->insert($inserts);
                    $totalInserted += count($inserts);
                }
            }
        }

        $this->command?->info("Successfully pre-registered {$totalInserted} serial numbers across all inventory locations.");
    }

    /**
     * Generate guaranteed unique serial/IMEI number
     */
    private function nextUniqueSerial(string $type, string $prefix, int $locationId): string
    {
        while (true) {
            if ($type === 'IMEI') {
                $candidate = $prefix . str_pad((string) (self::$imeiCounter++), 7, '0', STR_PAD_LEFT);
            } else {
                $locCode = 'L' . str_pad((string) $locationId, 2, '0', STR_PAD_LEFT);
                $candidate = $prefix . $locCode . '-' . (self::$serialCounter++);
            }

            if (!isset($this->seenSerials[$candidate])) {
                $this->seenSerials[$candidate] = true;
                return $candidate;
            }
        }
    }
}
