<?php
require __DIR__ . '/../vendor/autoload.php';
$app = require_once __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

echo "Starting Production Master Data Seeding...\n";

// 1. SUPPLIERS (6 authorized national suppliers)
$suppliers = [
    [
        'code' => 'SUP-SNG-01',
        'name' => 'Singer Sri Lanka PLC',
        'branch_id' => 4,
        'phone' => '+94 11 242 0555',
        'email' => 'corporate@singersl.com',
        'address' => 'No. 112, Havelock Road, Colombo 05',
        'active' => 1,
    ],
    [
        'code' => 'SUP-ABN-01',
        'name' => 'Abans PLC',
        'branch_id' => 4,
        'phone' => '+94 11 257 4641',
        'email' => 'wholesale@abansgroup.com',
        'address' => 'No. 498, Galle Road, Colombo 03',
        'active' => 1,
    ],
    [
        'code' => 'SUP-DMR-01',
        'name' => 'Damro Industries (Pvt) Ltd',
        'branch_id' => 4,
        'phone' => '+94 33 467 8000',
        'email' => 'distribution@damro.lk',
        'address' => 'No. 361, Kandy Road, Nittambuwa',
        'active' => 1,
    ],
    [
        'code' => 'SUP-SFT-01',
        'name' => 'Softlogic Holdings PLC',
        'branch_id' => 4,
        'phone' => '+94 11 557 5000',
        'email' => 'retail@softlogic.lk',
        'address' => 'No. 14, De Fonseka Place, Colombo 05',
        'active' => 1,
    ],
    [
        'code' => 'SUP-SAM-01',
        'name' => 'Samsung Electronics SL',
        'branch_id' => 4,
        'phone' => '+94 11 544 5555',
        'email' => 'service.sl@samsung.com',
        'address' => 'Level 12, World Trade Center, West Tower, Colombo 01',
        'active' => 1,
    ],
    [
        'code' => 'SUP-LGE-01',
        'name' => 'LG Electronics SL',
        'branch_id' => 4,
        'phone' => '+94 11 257 6000',
        'email' => 'lg.dist@abansgroup.com',
        'address' => 'No. 498, Galle Road, Colombo 03',
        'active' => 1,
    ],
];

foreach ($suppliers as $sup) {
    DB::table('suppliers')->updateOrInsert(
        ['code' => $sup['code']],
        array_merge($sup, ['created_at' => now(), 'updated_at' => now()])
    );
}
echo "Seeded " . count($suppliers) . " authorized suppliers.\n";

// 2. WAREHOUSES & INVENTORY LOCATIONS
$katWarehouse = DB::table('warehouses')->where('code', 'WH-KAT-01')->first();
if (!$katWarehouse) {
    $whId = DB::table('warehouses')->insertGetId([
        'code' => 'WH-KAT-01',
        'name' => 'Katuwana Central Warehouse & Depot',
        'branch_id' => 4,
        'address' => 'Depot Junction, Urubokka Road, Katuwana, Southern Province',
        'active' => 1,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
} else {
    $whId = $katWarehouse->id;
}

$katLocation = DB::table('inventory_locations')->where('warehouse_id', $whId)->first();
if (!$katLocation) {
    $katLocationId = DB::table('inventory_locations')->insertGetId([
        'warehouse_id' => $whId,
        'branch_id' => 4,
        'name' => 'Katuwana Central Warehouse & Depot',
        'type' => 'warehouse',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
} else {
    $katLocationId = $katLocation->id;
}
echo "Katuwana Central Warehouse & Depot registered. Location ID: {$katLocationId}\n";

// 3. BANK ACCOUNTS
$bankAccounts = [
    [
        'branch_id' => 4,
        'bank_name' => 'Commercial Bank of Ceylon',
        'account_number' => '1000184920',
        'branch' => 'Kollupitiya Corporate Branch',
        'account_type' => 'current',
        'current_balance' => 2500000.00,
    ],
    [
        'branch_id' => 4,
        'bank_name' => 'Hatton National Bank',
        'account_number' => '003010482910',
        'branch' => 'Head Office Branch',
        'account_type' => 'current',
        'current_balance' => 1800000.00,
    ],
    [
        'branch_id' => 4,
        'bank_name' => 'Sampath Bank PLC',
        'account_number' => '014010048291',
        'branch' => 'City Office Branch',
        'account_type' => 'current',
        'current_balance' => 1200000.00,
    ],
    [
        'branch_id' => 4,
        'bank_name' => 'Bank of Ceylon',
        'account_number' => '7041829',
        'branch' => 'Katuwana Corporate Branch',
        'account_type' => 'current',
        'current_balance' => 3400000.00,
    ],
];

foreach ($bankAccounts as $acc) {
    DB::table('bank_accounts')->updateOrInsert(
        ['account_number' => $acc['account_number']],
        array_merge($acc, ['created_at' => now(), 'updated_at' => now()])
    );
}
echo "Seeded " . count($bankAccounts) . " corporate bank accounts.\n";

// 4. TAX RATES
$taxRates = [
    ['code' => 'VAT', 'rate' => 18.00, 'inclusive' => 0, 'effective_from' => '2024-01-01'],
    ['code' => 'SSCL', 'rate' => 2.50, 'inclusive' => 0, 'effective_from' => '2024-01-01'],
];

foreach ($taxRates as $tr) {
    DB::table('tax_rates')->updateOrInsert(
        ['code' => $tr['code']],
        array_merge($tr, ['created_at' => now(), 'updated_at' => now()])
    );
}
echo "Seeded VAT (18%) and SSCL (2.5%) tax rates.\n";

// 5. CATEGORIES & BRANDS
$categoriesMap = [
    'Smart TVs' => 1,
    'Home Appliances' => 2,
    'Furniture' => 3,
    'Smartphones & Audio' => 4,
    'Kitchen Appliances' => null,
];
foreach ($categoriesMap as $name => $id) {
    $existing = DB::table('categories')->where('name', $name)->first();
    if (!$existing) {
        $newId = DB::table('categories')->insertGetId(['name' => $name, 'created_at' => now(), 'updated_at' => now()]);
        $categoriesMap[$name] = $newId;
    } else {
        $categoriesMap[$name] = $existing->id;
    }
}

$brandsMap = [
    'Samsung' => 1, 'LG' => 2, 'Singer' => 3, 'Damro' => 4, 'Sony' => 5,
    'Panasonic' => null, 'Philips' => null, 'Innovex' => null, 'Abans' => null,
];
foreach ($brandsMap as $name => $id) {
    $existing = DB::table('brands')->where('name', $name)->first();
    if (!$existing) {
        $newId = DB::table('brands')->insertGetId(['name' => $name, 'created_at' => now(), 'updated_at' => now()]);
        $brandsMap[$name] = $newId;
    } else {
        $brandsMap[$name] = $existing->id;
    }
}

// 6. PRODUCTS (16+ durable goods)
$productsData = [
    [
        'sku' => 'SAM-TV-55C700',
        'barcode' => '8806091248011',
        'name' => 'Samsung 55" Crystal 4K UHD Smart TV',
        'category_id' => $categoriesMap['Smart TVs'],
        'brand_id' => $brandsMap['Samsung'],
        'unit' => 'Unit',
        'cost_price' => 165000.00,
        'wholesale_price' => 185000.00,
        'cash_price' => 198000.00,
        'reorder_level' => 5,
        'serial_tracked' => 1,
        'batch_tracked' => 0,
        'active' => 1,
    ],
    [
        'sku' => 'LG-REF-260L-INV',
        'barcode' => '8806087119022',
        'name' => 'LG Inverter Linear Refrigerator 260L',
        'category_id' => $categoriesMap['Home Appliances'],
        'brand_id' => $brandsMap['LG'],
        'unit' => 'Unit',
        'cost_price' => 142000.00,
        'wholesale_price' => 158000.00,
        'cash_price' => 169500.00,
        'reorder_level' => 4,
        'serial_tracked' => 1,
        'batch_tracked' => 0,
        'active' => 1,
    ],
    [
        'sku' => 'SN-TV-43SMT-AND',
        'barcode' => '4792100010431',
        'name' => 'Singer 43" Frameless Full HD Android Smart TV',
        'category_id' => $categoriesMap['Smart TVs'],
        'brand_id' => $brandsMap['Singer'],
        'unit' => 'Unit',
        'cost_price' => 78000.00,
        'wholesale_price' => 88000.00,
        'cash_price' => 94500.00,
        'reorder_level' => 6,
        'serial_tracked' => 1,
        'batch_tracked' => 0,
        'active' => 1,
    ],
    [
        'sku' => 'SN-GC-DB02-AUTO',
        'barcode' => '4792100020119',
        'name' => 'Singer Double-Burner Auto Ignition Glass Gas Cooker',
        'category_id' => $categoriesMap['Kitchen Appliances'],
        'brand_id' => $brandsMap['Singer'],
        'unit' => 'Unit',
        'cost_price' => 11500.00,
        'wholesale_price' => 13500.00,
        'cash_price' => 15900.00,
        'reorder_level' => 10,
        'serial_tracked' => 0,
        'batch_tracked' => 1,
        'active' => 1,
    ],
    [
        'sku' => 'DM-GC-4B-OVEN',
        'barcode' => '4793000040982',
        'name' => 'Damro 4-Burner Cooking Range with Electric Oven & Grill',
        'category_id' => $categoriesMap['Kitchen Appliances'],
        'brand_id' => $brandsMap['Damro'],
        'unit' => 'Unit',
        'cost_price' => 98000.00,
        'wholesale_price' => 112000.00,
        'cash_price' => 124000.00,
        'reorder_level' => 3,
        'serial_tracked' => 1,
        'batch_tracked' => 0,
        'active' => 1,
    ],
    [
        'sku' => 'SN-FAN-56-DLX',
        'barcode' => '4792100030567',
        'name' => 'Singer 56" Deluxe 3-Blade Ceiling Fan',
        'category_id' => $categoriesMap['Home Appliances'],
        'brand_id' => $brandsMap['Singer'],
        'unit' => 'Unit',
        'cost_price' => 8200.00,
        'wholesale_price' => 9800.00,
        'cash_price' => 11400.00,
        'reorder_level' => 12,
        'serial_tracked' => 0,
        'batch_tracked' => 1,
        'active' => 1,
    ],
    [
        'sku' => 'PAN-AC-12INV',
        'barcode' => '8887549012015',
        'name' => 'Panasonic 12000 BTU Inverter Eco Tough Air Conditioner',
        'category_id' => $categoriesMap['Home Appliances'],
        'brand_id' => $brandsMap['Panasonic'],
        'unit' => 'Unit',
        'cost_price' => 175000.00,
        'wholesale_price' => 198000.00,
        'cash_price' => 215000.00,
        'reorder_level' => 4,
        'serial_tracked' => 1,
        'batch_tracked' => 0,
        'active' => 1,
    ],
    [
        'sku' => 'AB-WM-75-TOP',
        'barcode' => '4794000075821',
        'name' => 'Abans 7.5kg Fuzzy Logic Top Load Fully-Auto Washing Machine',
        'category_id' => $categoriesMap['Home Appliances'],
        'brand_id' => $brandsMap['Abans'],
        'unit' => 'Unit',
        'cost_price' => 82000.00,
        'wholesale_price' => 94000.00,
        'cash_price' => 104000.00,
        'reorder_level' => 5,
        'serial_tracked' => 1,
        'batch_tracked' => 0,
        'active' => 1,
    ],
    [
        'sku' => 'LG-WM-80-INV',
        'barcode' => '8806084518001',
        'name' => 'LG 8.0kg Smart Inverter TurboDrum Washing Machine',
        'category_id' => $categoriesMap['Home Appliances'],
        'brand_id' => $brandsMap['LG'],
        'unit' => 'Unit',
        'cost_price' => 115000.00,
        'wholesale_price' => 130000.00,
        'cash_price' => 142000.00,
        'reorder_level' => 4,
        'serial_tracked' => 1,
        'batch_tracked' => 0,
        'active' => 1,
    ],
    [
        'sku' => 'SN-MW-20L-SOLO',
        'barcode' => '4792100020201',
        'name' => 'Singer 20L Solo Digital Microwave Oven',
        'category_id' => $categoriesMap['Kitchen Appliances'],
        'brand_id' => $brandsMap['Singer'],
        'unit' => 'Unit',
        'cost_price' => 26000.00,
        'wholesale_price' => 30000.00,
        'cash_price' => 34500.00,
        'reorder_level' => 8,
        'serial_tracked' => 1,
        'batch_tracked' => 0,
        'active' => 1,
    ],
    [
        'sku' => 'PH-BL-750-3J',
        'barcode' => '8710103857502',
        'name' => 'Philips Viva Collection 750W 3-Jar Mixer Grinder / Blender',
        'category_id' => $categoriesMap['Kitchen Appliances'],
        'brand_id' => $brandsMap['Philips'],
        'unit' => 'Unit',
        'cost_price' => 18500.00,
        'wholesale_price' => 21500.00,
        'cash_price' => 24900.00,
        'reorder_level' => 10,
        'serial_tracked' => 0,
        'batch_tracked' => 1,
        'active' => 1,
    ],
    [
        'sku' => 'INV-WD-2TAP-HC',
        'barcode' => '4795000020320',
        'name' => 'Innovex Hot & Cold Bottom Load Water Dispenser',
        'category_id' => $categoriesMap['Home Appliances'],
        'brand_id' => $brandsMap['Innovex'],
        'unit' => 'Unit',
        'cost_price' => 32000.00,
        'wholesale_price' => 37000.00,
        'cash_price' => 42000.00,
        'reorder_level' => 5,
        'serial_tracked' => 1,
        'batch_tracked' => 0,
        'active' => 1,
    ],
    [
        'sku' => 'SN-RC-18L-STM',
        'barcode' => '4792100018182',
        'name' => 'Singer 1.8L Automatic Electric Rice Cooker with Steamer',
        'category_id' => $categoriesMap['Kitchen Appliances'],
        'brand_id' => $brandsMap['Singer'],
        'unit' => 'Unit',
        'cost_price' => 6800.00,
        'wholesale_price' => 8000.00,
        'cash_price' => 9200.00,
        'reorder_level' => 15,
        'serial_tracked' => 0,
        'batch_tracked' => 1,
        'active' => 1,
    ],
    [
        'sku' => 'SON-TV-43BRAV',
        'barcode' => '4548736138431',
        'name' => 'Sony Bravia 43" 4K Google TV (KD-43X75K)',
        'category_id' => $categoriesMap['Smart TVs'],
        'brand_id' => $brandsMap['Sony'],
        'unit' => 'Unit',
        'cost_price' => 145000.00,
        'wholesale_price' => 162000.00,
        'cash_price' => 178000.00,
        'reorder_level' => 4,
        'serial_tracked' => 1,
        'batch_tracked' => 0,
        'active' => 1,
    ],
    [
        'sku' => 'DM-WD-2D-MEL',
        'barcode' => '4793000020448',
        'name' => 'Damro Melamine 2-Door Bedroom Wardrobe with Mirror',
        'category_id' => $categoriesMap['Furniture'],
        'brand_id' => $brandsMap['Damro'],
        'unit' => 'Unit',
        'cost_price' => 44000.00,
        'wholesale_price' => 51000.00,
        'cash_price' => 58500.00,
        'reorder_level' => 3,
        'serial_tracked' => 0,
        'batch_tracked' => 0,
        'active' => 1,
    ],
    [
        'sku' => 'DM-DT-4S-TEAK',
        'barcode' => '4793000040654',
        'name' => 'Damro 4-Seater Solid Treated Teak Dining Table Set',
        'category_id' => $categoriesMap['Furniture'],
        'brand_id' => $brandsMap['Damro'],
        'unit' => 'Set',
        'cost_price' => 65000.00,
        'wholesale_price' => 76000.00,
        'cash_price' => 86000.00,
        'reorder_level' => 2,
        'serial_tracked' => 0,
        'batch_tracked' => 0,
        'active' => 1,
    ],
];

// Locations for inventory:
// 1 = Colombo Central Warehouse
// 3 = Vehicle WP-CAD-8924
// $katLocationId = Katuwana Depot
$seededProductIds = [];
foreach ($productsData as $pData) {
    $existing = DB::table('products')->where('sku', $pData['sku'])->first();
    if ($existing) {
        DB::table('products')->where('id', $existing->id)->update(array_merge($pData, ['updated_at' => now()]));
        $pId = $existing->id;
    } else {
        $pId = DB::table('products')->insertGetId(array_merge($pData, ['created_at' => now(), 'updated_at' => now()]));
    }
    $seededProductIds[] = $pId;

    // Seed stock in Katuwana Depot (Location $katLocationId)
    DB::table('stock_balances')->updateOrInsert(
        ['inventory_location_id' => $katLocationId, 'product_id' => $pId],
        [
            'quantity' => 25,
            'reserved' => 0,
            'quarantined' => 0,
            'average_cost' => $pData['cost_price'],
            'created_at' => now(),
            'updated_at' => now(),
        ]
    );

    // Seed stock in Colombo Central Warehouse (Location 1)
    DB::table('stock_balances')->updateOrInsert(
        ['inventory_location_id' => 1, 'product_id' => $pId],
        [
            'quantity' => 40,
            'reserved' => 0,
            'quarantined' => 0,
            'average_cost' => $pData['cost_price'],
            'created_at' => now(),
            'updated_at' => now(),
        ]
    );

    // Seed stock on Van WP-CAD-8924 (Location 3) for Mobile POS & Field Sales
    DB::table('stock_balances')->updateOrInsert(
        ['inventory_location_id' => 3, 'product_id' => $pId],
        [
            'quantity' => 4,
            'reserved' => 0,
            'quarantined' => 0,
            'average_cost' => $pData['cost_price'],
            'created_at' => now(),
            'updated_at' => now(),
        ]
    );

    // Seed serial numbers if serial_tracked
    if ($pData['serial_tracked']) {
        for ($s = 1; $s <= 4; $s++) {
            $serialNum = strtoupper(substr($pData['sku'], 0, 6)) . '-' . rand(100000, 999999);
            DB::table('product_serials')->updateOrInsert(
                ['number' => $serialNum],
                [
                    'product_id' => $pId,
                    'inventory_location_id' => 3, // On the van
                    'status' => 'available',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]
            );
        }
    }
}
echo "Seeded " . count($seededProductIds) . " retail durable products with stock balances & serial numbers.\n";

// 7. ROUTE REPAYMENT CUSTOMERS ALONG THE 5 CORRIDORS
$routeDefinitions = [
    1 => [
        'code' => 'RT-MON-KAT',
        'name' => 'Monday: Katuwana → Urubokka → Pallegama',
        'corridor' => 'Katuwana - Kirama - Urubokka - Pallegama (B280 / B415)',
        'customers' => [
            [
                'name' => 'Bandula Jayasinghe',
                'phone' => '077 412 8901',
                'nic' => '198214500912',
                'address' => 'No. 42, Main Street, Katuwana Junction',
                'city' => 'Katuwana',
                'lat' => 6.2483,
                'lng' => 80.6125,
                'product' => 'Singer 43" Smart TV',
                'installment' => 7875,
                'arrears' => 0,
                'status' => 'pending',
                'guarantor' => 'Sunil Jayasinghe (Brother)',
                'guarantor_nic' => '197920194821',
            ],
            [
                'name' => 'Malkanthi Wijerathna',
                'phone' => '071 582 3419',
                'nic' => '748120491V',
                'address' => 'No. 18, Temple Road, Kirama Bazaar',
                'city' => 'Kirama',
                'lat' => 6.2625,
                'lng' => 80.5980,
                'product' => 'LG Inverter Refrigerator 260L',
                'installment' => 14125,
                'arrears' => 14125,
                'status' => 'overdue',
                'guarantor' => 'Chandrasena Wijerathna (Spouse)',
                'guarantor_nic' => '712940182V',
            ],
            [
                'name' => 'Kithsiri Samarasekara',
                'phone' => '076 991 4280',
                'nic' => '198610294810',
                'address' => 'No. 89, Hospital Road, Warapitiya Town',
                'city' => 'Warapitiya',
                'lat' => 6.2895,
                'lng' => 80.5780,
                'product' => 'Abans 7.5kg Washing Machine',
                'installment' => 8660,
                'arrears' => 0,
                'status' => 'pending',
                'guarantor' => 'Dhammika Samarasekara (Brother)',
                'guarantor_nic' => '198410294819',
            ],
            [
                'name' => 'Priyantha Ranasinghe',
                'phone' => '070 338 1902',
                'nic' => '801948271V',
                'address' => 'No. 12, Cooperative Handiya, Urubokka Central',
                'city' => 'Urubokka',
                'lat' => 6.3045,
                'lng' => 80.5710,
                'product' => 'Samsung 55" 4K Smart TV',
                'installment' => 16500,
                'arrears' => 33000,
                'status' => 'overdue',
                'guarantor' => 'Anura Ranasinghe (Father)',
                'guarantor_nic' => '542019482V',
            ],
            [
                'name' => 'Sunethra Dissanayake',
                'phone' => '077 819 0421',
                'nic' => '198950194820',
                'address' => 'No. 25, Tea Factory Road, Beralapanathara',
                'city' => 'Beralapanathara',
                'lat' => 6.3150,
                'lng' => 80.5910,
                'product' => 'Singer 4-Burner Cooking Range',
                'installment' => 10330,
                'arrears' => 0,
                'status' => 'pending',
                'guarantor' => 'Kamal Dissanayake (Spouse)',
                'guarantor_nic' => '851940192V',
            ],
            [
                'name' => 'Nalin Rathnayake',
                'phone' => '072 664 1920',
                'nic' => '831094820V',
                'address' => 'No. 07, Post Office Junction, Kotapola South',
                'city' => 'Kotapola',
                'lat' => 6.3240,
                'lng' => 80.6080,
                'product' => 'Panasonic 12000 BTU Inverter AC',
                'installment' => 17900,
                'arrears' => 0,
                'status' => 'pending',
                'guarantor' => 'Indika Rathnayake (Cousin)',
                'guarantor_nic' => '881029481V',
            ],
            [
                'name' => 'Chandima Rajapaksha',
                'phone' => '077 220 9184',
                'nic' => '199210294812',
                'address' => 'No. 54, Bus Stand Road, Pallegama Main Street',
                'city' => 'Pallegama',
                'lat' => 6.3312,
                'lng' => 80.6260,
                'product' => 'Sony Bravia 43" 4K Google TV',
                'installment' => 14800,
                'arrears' => 14800,
                'status' => 'overdue',
                'guarantor' => 'Sarath Rajapaksha (Uncle)',
                'guarantor_nic' => '651029481V',
            ],
        ],
    ],
    2 => [
        'code' => 'RT-TUE-MID',
        'name' => 'Tuesday: Middeniya → Weeraketiya → Walasmulla',
        'corridor' => 'Middeniya - Weeraketiya - Walasmulla Agricultural Belt',
        'customers' => [
            [
                'name' => 'Dhammika Gunasekara',
                'phone' => '077 391 0482',
                'nic' => '197820194821',
                'address' => 'No. 15, Weeraketiya Road, Middeniya Junction',
                'city' => 'Middeniya',
                'lat' => 6.2305,
                'lng' => 80.7020,
                'product' => 'Singer 43" Smart TV',
                'installment' => 7875,
                'arrears' => 0,
                'status' => 'pending',
                'guarantor' => 'Upali Gunasekara (Brother)',
                'guarantor_nic' => '751920194V',
            ],
            [
                'name' => 'Manjula Alahakoon',
                'phone' => '071 829 4018',
                'nic' => '821094821V',
                'address' => 'No. 33, Katuwana Road Turnoff, Middeniya',
                'city' => 'Middeniya',
                'lat' => 6.2150,
                'lng' => 80.6720,
                'product' => 'LG Inverter Refrigerator 260L',
                'installment' => 14125,
                'arrears' => 28250,
                'status' => 'overdue',
                'guarantor' => 'Sunil Alahakoon (Father)',
                'guarantor_nic' => '581029481V',
            ],
            [
                'name' => 'Sarath Kumara',
                'phone' => '076 551 9283',
                'nic' => '198510294819',
                'address' => 'No. 102, Hospital Road, Weeraketiya',
                'city' => 'Weeraketiya',
                'lat' => 6.1950,
                'lng' => 80.6550,
                'product' => 'Abans 7.5kg Washing Machine',
                'installment' => 8660,
                'arrears' => 0,
                'status' => 'pending',
                'guarantor' => 'Ranjith Kumara (Brother)',
                'guarantor_nic' => '831029481V',
            ],
            [
                'name' => 'Champa Kulathunga',
                'phone' => '070 918 2741',
                'nic' => '796019482V',
                'address' => 'No. 45, Agrarian Center Road, Hakuruwela',
                'city' => 'Hakuruwela',
                'lat' => 6.1750,
                'lng' => 80.6750,
                'product' => 'Innovex Water Dispenser',
                'installment' => 3500,
                'arrears' => 0,
                'status' => 'pending',
                'guarantor' => 'Nimal Kulathunga (Spouse)',
                'guarantor_nic' => '761029481V',
            ],
            [
                'name' => 'Rohitha Pathirana',
                'phone' => '077 104 9281',
                'nic' => '198710294820',
                'address' => 'No. 20, Main Street, Walasmulla Town',
                'city' => 'Walasmulla',
                'lat' => 6.1460,
                'lng' => 80.6930,
                'product' => 'Damro 4-Burner Range & Oven',
                'installment' => 10330,
                'arrears' => 10330,
                'status' => 'overdue',
                'guarantor' => 'Anil Pathirana (Brother)',
                'guarantor_nic' => '841029481V',
            ],
            [
                'name' => 'Deepika Hettiarachchi',
                'phone' => '071 440 1928',
                'nic' => '865019482V',
                'address' => 'No. 08, School Road, Bowala Village',
                'city' => 'Walasmulla',
                'lat' => 6.1580,
                'lng' => 80.6800,
                'product' => 'Singer 20L Microwave Oven',
                'installment' => 2875,
                'arrears' => 0,
                'status' => 'pending',
                'guarantor' => 'Kapila Hettiarachchi (Spouse)',
                'guarantor_nic' => '811029481V',
            ],
            [
                'name' => 'Saman Perera',
                'phone' => '072 901 8472',
                'nic' => '199010294812',
                'address' => 'No. 39, Mandaduwa Handiya, Walasmulla',
                'city' => 'Walasmulla',
                'lat' => 6.1680,
                'lng' => 80.6650,
                'product' => 'Sony Bravia 43" 4K Google TV',
                'installment' => 14800,
                'arrears' => 0,
                'status' => 'pending',
                'guarantor' => 'Lalith Perera (Father)',
                'guarantor_nic' => '621029481V',
            ],
        ],
    ],
    3 => [
        'code' => 'RT-WED-EMB',
        'name' => 'Wednesday: Embilipitiya → Moraketiya → Suriyawewa',
        'corridor' => 'Embilipitiya New Town - Moraketiya - Suriyawewa Highway Corridor',
        'customers' => [
            [
                'name' => 'Gamini Wickramasinghe',
                'phone' => '077 501 9284',
                'nic' => '197510294810',
                'address' => 'No. 68, Commercial Road, Embilipitiya Clock Tower',
                'city' => 'Embilipitiya',
                'lat' => 6.3420,
                'lng' => 80.8520,
                'product' => 'Samsung 55" 4K Smart TV',
                'installment' => 16500,
                'arrears' => 0,
                'status' => 'pending',
                'guarantor' => 'Sunil Wickramasinghe (Brother)',
                'guarantor_nic' => '721029481V',
            ],
            [
                'name' => 'Shanthi Senaratne',
                'phone' => '071 902 4819',
                'nic' => '785019482V',
                'address' => 'No. 112, Bank Street, New Town Commercial Zone',
                'city' => 'Embilipitiya',
                'lat' => 6.3550,
                'lng' => 80.8650,
                'product' => 'LG Inverter Refrigerator 260L',
                'installment' => 14125,
                'arrears' => 14125,
                'status' => 'overdue',
                'guarantor' => 'Mahinda Senaratne (Spouse)',
                'guarantor_nic' => '741029481V',
            ],
            [
                'name' => 'Jagath Kumara',
                'phone' => '076 112 4910',
                'nic' => '198410294812',
                'address' => 'No. 24, Canal Bank Road, Moraketiya Central',
                'city' => 'Moraketiya',
                'lat' => 6.3380,
                'lng' => 80.9120,
                'product' => 'Abans 7.5kg Washing Machine',
                'installment' => 8660,
                'arrears' => 0,
                'status' => 'pending',
                'guarantor' => 'Chandana Kumara (Brother)',
                'guarantor_nic' => '821029481V',
            ],
            [
                'name' => 'Pushpa Mallika',
                'phone' => '070 449 1827',
                'nic' => '816019482V',
                'address' => 'No. 57, Mahaweli B Tract 4, Mahaweli B Junction',
                'city' => 'Moraketiya',
                'lat' => 6.3250,
                'lng' => 80.9520,
                'product' => 'Singer 43" Smart TV',
                'installment' => 7875,
                'arrears' => 15750,
                'status' => 'overdue',
                'guarantor' => 'Rathnayake Bandara (Spouse)',
                'guarantor_nic' => '781029481V',
            ],
            [
                'name' => 'Wasantha Abeyrathna',
                'phone' => '077 882 1940',
                'nic' => '198810294810',
                'address' => 'No. 19, Stadium Access Road, Suriyawewa',
                'city' => 'Suriyawewa',
                'lat' => 6.3260,
                'lng' => 81.0020,
                'product' => 'Panasonic 12000 BTU Inverter AC',
                'installment' => 17900,
                'arrears' => 0,
                'status' => 'pending',
                'guarantor' => 'Sisira Abeyrathna (Brother)',
                'guarantor_nic' => '861029481V',
            ],
            [
                'name' => 'Nilmini Jayawardena',
                'phone' => '072 331 0948',
                'nic' => '857019482V',
                'address' => 'No. 40, Ranminithenna Turnoff, Wetiya Handiya',
                'city' => 'Suriyawewa',
                'lat' => 6.3150,
                'lng' => 80.9850,
                'product' => 'Innovex Water Dispenser',
                'installment' => 3500,
                'arrears' => 0,
                'status' => 'pending',
                'guarantor' => 'Dhammika Jayawardena (Spouse)',
                'guarantor_nic' => '831029481V',
            ],
            [
                'name' => 'Anura Senanayake',
                'phone' => '077 662 1948',
                'nic' => '199110294812',
                'address' => 'No. 15, Tank Road, Kiriibbanwewa',
                'city' => 'Suriyawewa',
                'lat' => 6.3350,
                'lng' => 80.9650,
                'product' => 'Damro Teak Dining Set',
                'installment' => 7160,
                'arrears' => 7160,
                'status' => 'overdue',
                'guarantor' => 'Jayantha Senanayake (Father)',
                'guarantor_nic' => '641029481V',
            ],
        ],
    ],
    4 => [
        'code' => 'RT-THU-BEL',
        'name' => 'Thursday: Beliatta → Tangalle → Netolpitiya',
        'corridor' => 'Beliatta - Tangalle - Netolpitiya Coastal Distribution Highway',
        'customers' => [
            [
                'name' => 'Lalith Samarasinghe',
                'phone' => '077 401 8294',
                'nic' => '197610294812',
                'address' => 'No. 31, Station Road, Beliatta Bus Stand',
                'city' => 'Beliatta',
                'lat' => 6.0460,
                'lng' => 80.6530,
                'product' => 'Singer 43" Smart TV',
                'installment' => 7875,
                'arrears' => 0,
                'status' => 'pending',
                'guarantor' => 'Mahesh Samarasinghe (Brother)',
                'guarantor_nic' => '741029481V',
            ],
            [
                'name' => 'Padma Kumari',
                'phone' => '071 882 1940',
                'nic' => '768019482V',
                'address' => 'No. 48, Temple Road, Puwakdandawa',
                'city' => 'Beliatta',
                'lat' => 6.0380,
                'lng' => 80.7010,
                'product' => 'LG Inverter Refrigerator 260L',
                'installment' => 14125,
                'arrears' => 14125,
                'status' => 'overdue',
                'guarantor' => 'Sarath Kumara (Spouse)',
                'guarantor_nic' => '721029481V',
            ],
            [
                'name' => 'Dayananda Silva',
                'phone' => '076 902 4810',
                'nic' => '198110294810',
                'address' => 'No. 76, Fisheries Harbour Road, Tangalle',
                'city' => 'Tangalle',
                'lat' => 6.0240,
                'lng' => 80.7950,
                'product' => 'Abans 7.5kg Washing Machine',
                'installment' => 8660,
                'arrears' => 0,
                'status' => 'pending',
                'guarantor' => 'Prasanna Silva (Brother)',
                'guarantor_nic' => '791029481V',
            ],
            [
                'name' => 'Siripala Wickrama',
                'phone' => '070 119 2840',
                'nic' => '791029481V',
                'address' => 'No. 12, Main Street, Tangalle Town Bazaar',
                'city' => 'Tangalle',
                'lat' => 6.0270,
                'lng' => 80.8010,
                'product' => 'Samsung 55" 4K Smart TV',
                'installment' => 16500,
                'arrears' => 33000,
                'status' => 'overdue',
                'guarantor' => 'Gamini Wickrama (Father)',
                'guarantor_nic' => '521029481V',
            ],
            [
                'name' => 'Nadeeka Gunawardena',
                'phone' => '077 771 9402',
                'nic' => '198750194820',
                'address' => 'No. 29, Beach Road, Medilla',
                'city' => 'Tangalle',
                'lat' => 6.0350,
                'lng' => 80.8350,
                'product' => 'Panasonic 12000 BTU Inverter AC',
                'installment' => 17900,
                'arrears' => 0,
                'status' => 'pending',
                'guarantor' => 'Suresh Gunawardena (Spouse)',
                'guarantor_nic' => '841029481V',
            ],
            [
                'name' => 'Upul Nishantha',
                'phone' => '072 441 0294',
                'nic' => '841029481V',
                'address' => 'No. 18, Coconut Research Rd, Netolpitiya Junction',
                'city' => 'Netolpitiya',
                'lat' => 6.0620,
                'lng' => 80.8680,
                'product' => 'Innovex Water Dispenser',
                'installment' => 3500,
                'arrears' => 0,
                'status' => 'pending',
                'guarantor' => 'Ajith Nishantha (Brother)',
                'guarantor_nic' => '821029481V',
            ],
            [
                'name' => 'Geetha Malkanthi',
                'phone' => '077 339 1048',
                'nic' => '199350194810',
                'address' => 'No. 05, Post Office Junction, Ranna Handiya',
                'city' => 'Netolpitiya',
                'lat' => 6.0780,
                'lng' => 80.8920,
                'product' => 'Sony Bravia 43" 4K Google TV',
                'installment' => 14800,
                'arrears' => 14800,
                'status' => 'overdue',
                'guarantor' => 'Hemantha Kumara (Spouse)',
                'guarantor_nic' => '891029481V',
            ],
        ],
    ],
    5 => [
        'code' => 'RT-FRI-ARR',
        'name' => 'Friday: Katuwana Back-roads & Arrears Follow-ups',
        'corridor' => 'Katuwana Rural Tea Lands & High-Arrears Recovery Corridor',
        'customers' => [
            [
                'name' => 'Premadasa Jayalath',
                'phone' => '077 901 8294',
                'nic' => '197010294810',
                'address' => 'No. 14, Tea Estate Track 2, Katuwana North Valley',
                'city' => 'Katuwana',
                'lat' => 6.2550,
                'lng' => 80.6200,
                'product' => 'Singer 43" Smart TV',
                'installment' => 7875,
                'arrears' => 23625,
                'status' => 'overdue',
                'guarantor' => 'Sirisena Jayalath (Brother)',
                'guarantor_nic' => '681029481V',
            ],
            [
                'name' => 'Karunawathi Menike',
                'phone' => '071 772 1940',
                'nic' => '715019482V',
                'address' => 'No. 38, Rubber Division, Medakangoda',
                'city' => 'Katuwana',
                'lat' => 6.2680,
                'lng' => 80.6350,
                'product' => 'LG Inverter Refrigerator 260L',
                'installment' => 14125,
                'arrears' => 42375,
                'status' => 'overdue',
                'guarantor' => 'Piyadasa Bandara (Spouse)',
                'guarantor_nic' => '681029481V',
            ],
            [
                'name' => 'Nandasena Silva',
                'phone' => '076 441 9283',
                'nic' => '198010294812',
                'address' => 'No. 09, Cinnamon Lands, Dampahala East',
                'city' => 'Dampahala',
                'lat' => 6.2820,
                'lng' => 80.6480,
                'product' => 'Abans 7.5kg Washing Machine',
                'installment' => 8660,
                'arrears' => 17320,
                'status' => 'overdue',
                'guarantor' => 'Ruwan Silva (Son)',
                'guarantor_nic' => '981029481V',
            ],
            [
                'name' => 'Kumuduni Jayatissa',
                'phone' => '070 882 1948',
                'nic' => '835019482V',
                'address' => 'No. 22, Upper Division, Thalwatta Tea Estate',
                'city' => 'Thalwatta',
                'lat' => 6.2950,
                'lng' => 80.6320,
                'product' => 'Samsung 55" 4K Smart TV',
                'installment' => 16500,
                'arrears' => 49500,
                'status' => 'overdue',
                'guarantor' => 'Ananda Jayatissa (Spouse)',
                'guarantor_nic' => '801029481V',
            ],
            [
                'name' => 'Gunadasa Wickramasinghe',
                'phone' => '077 551 0294',
                'nic' => '197910294810',
                'address' => 'No. 61, Mountain Ridge Rd, Urubokka High Elevation',
                'city' => 'Urubokka',
                'lat' => 6.3080,
                'lng' => 80.5850,
                'product' => 'Damro 4-Burner Range & Oven',
                'installment' => 10330,
                'arrears' => 20660,
                'status' => 'overdue',
                'guarantor' => 'Mahinda Wickramasinghe (Brother)',
                'guarantor_nic' => '761029481V',
            ],
            [
                'name' => 'Indrani Pathiraja',
                'phone' => '072 119 4028',
                'nic' => '876019482V',
                'address' => 'No. 17, River Valley, Pasgoda Boundary',
                'city' => 'Pasgoda',
                'lat' => 6.2880,
                'lng' => 80.5650,
                'product' => 'Innovex Water Dispenser',
                'installment' => 3500,
                'arrears' => 7000,
                'status' => 'overdue',
                'guarantor' => 'Ranjith Pathiraja (Spouse)',
                'guarantor_nic' => '841029481V',
            ],
            [
                'name' => 'Wimalaratne Dissanayake',
                'phone' => '077 229 1048',
                'nic' => '198410294819',
                'address' => 'No. 33, Cross Junction, Bengamuwa Cross',
                'city' => 'Bengamuwa',
                'lat' => 6.2710,
                'lng' => 80.5820,
                'product' => 'Sony Bravia 43" 4K Google TV',
                'installment' => 14800,
                'arrears' => 29600,
                'status' => 'overdue',
                'guarantor' => 'Senarath Dissanayake (Brother)',
                'guarantor_nic' => '811029481V',
            ],
        ],
    ],
];

$schemeVersion = DB::table('installment_scheme_versions')->first();
$schemeVersionId = $schemeVersion ? $schemeVersion->id : 1;

$totalSeededCustomers = 0;

foreach ($routeDefinitions as $routeId => $rDef) {
    $routeRecord = DB::table('routes')->where('id', $routeId)->first();
    if (!$routeRecord) continue;

    $repaymentCustomerObjects = [];
    $custIndex = 1;

    foreach ($rDef['customers'] as $c) {
        $totalSeededCustomers++;
        $code = 'CUST-KAT-' . str_pad($totalSeededCustomers, 4, '0', STR_PAD_LEFT);

        // Insert or update customer
        $dbCust = DB::table('customers')->where('identity_number', $c['nic'])->first();
        if (!$dbCust) {
            $customerId = DB::table('customers')->insertGetId([
                'branch_id' => 4,
                'code' => $code,
                'name' => $c['name'],
                'phone' => $c['phone'],
                'email' => strtolower(str_replace(' ', '.', $c['name'])) . '@gmail.com',
                'address' => $c['address'],
                'identity_number' => $c['nic'],
                'blocked' => 0,
                'active' => 1,
                'sms_consent' => 1,
                'guarantor_name' => $c['guarantor'],
                'guarantor_nic' => $c['guarantor_nic'],
                'guarantor_phone' => '071 ' . rand(1000000, 9999999),
                'guarantor_relation' => 'Relative',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } else {
            $customerId = $dbCust->id;
            DB::table('customers')->where('id', $customerId)->update([
                'guarantor_name' => $c['guarantor'],
                'guarantor_nic' => $c['guarantor_nic'],
                'updated_at' => now(),
            ]);
        }

        // Insert or update installment account
        $accountRef = 'AGR-' . date('Y') . '-' . str_pad($customerId, 5, '0', STR_PAD_LEFT);
        $instAccount = DB::table('installment_accounts')->where('customer_id', $customerId)->first();
        if (!$instAccount) {
            $principal = $c['installment'] * 10;
            $interest = $c['installment'] * 2;
            
            // Create corresponding sale record
            $saleId = DB::table('sales')->insertGetId([
                'reference' => 'SAL-HP-' . date('Ymd') . '-' . str_pad($customerId, 4, '0', STR_PAD_LEFT),
                'branch_id' => 4,
                'inventory_location_id' => 1,
                'customer_id' => $customerId,
                'created_by' => 1,
                'total' => $principal,
                'subtotal' => $principal,
                'discount_total' => 0,
                'tax_total' => 0,
                'status' => 'posted',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $instAccountId = DB::table('installment_accounts')->insertGetId([
                'reference' => $accountRef,
                'sale_id' => $saleId,
                'branch_id' => 4,
                'customer_id' => $customerId,
                'installment_scheme_version_id' => $schemeVersionId,
                'terms' => 12,
                'principal' => $principal,
                'interest' => $interest,
                'deposit' => $c['installment'],
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            // Seed schedule
            for ($m = 1; $m <= 12; $m++) {
                DB::table('installment_schedules')->insert([
                    'installment_account_id' => $instAccountId,
                    'number' => $m,
                    'due_date' => date('Y-m-d', strtotime("+{$m} month", strtotime("-2 months"))),
                    'principal' => round($principal / 12, 2),
                    'interest' => round($interest / 12, 2),
                ]);
            }

            // Insert receivable ledger origination entry
            DB::table('receivable_ledger')->insert([
                'installment_account_id' => $instAccountId,
                'debit' => bcadd((string) $principal, (string) $interest, 2),
                'credit' => '0.00',
                'type' => 'origination',
                'created_at' => now(),
            ]);
        } else {
            $instAccountId = $instAccount->id;
            $accountRef = $instAccount->reference;
        }

        // Link customer to route stop in route_stops
        DB::table('route_stops')->updateOrInsert(
            ['route_id' => $routeId, 'customer_id' => $customerId],
            ['sequence' => $custIndex]
        );

        // Build object for planning.repayment_customers
        $repaymentCustomerObjects[] = [
            'id' => $totalSeededCustomers,
            'customer_id' => $customerId,
            'customer_name' => $c['name'],
            'customer_phone' => $c['phone'],
            'customer_nic' => $c['nic'],
            'house_address' => $c['address'],
            'city' => $c['city'],
            'lat' => $c['lat'],
            'lng' => $c['lng'],
            'installment_account_no' => $accountRef,
            'product_name' => $c['product'],
            'monthly_installment_lkr' => $c['installment'],
            'arrears_lkr' => $c['arrears'],
            'due_date' => date('Y-m-d'),
            'status' => $c['arrears'] > 0 ? 'overdue' : 'pending',
            'notes' => $c['arrears'] > 0 ? 'Arrears follow-up required by Sales Rep' : 'Regular monthly repayment',
        ];

        $custIndex++;
    }

    // Update route planning JSON in routes table
    $planning = json_decode($routeRecord->planning ?? '{}', true) ?: [];
    $planning['selling_corridor'] = $rDef['corridor'];
    $planning['repayment_customers'] = $repaymentCustomerObjects;
    $planning['selling_target_lkr'] = 250000;

    DB::table('routes')->where('id', $routeId)->update([
        'planning' => json_encode($planning),
        'updated_at' => now(),
    ]);

    echo "Route #{$routeId} ({$rDef['name']}): Updated with " . count($repaymentCustomerObjects) . " repayment houses.\n";
}

echo "\nSUCCESS: Master data seeding completed cleanly!\n";
