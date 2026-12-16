<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Customer;
use App\Models\DeliveryRoute;
use App\Models\ExpenseCategory;
use App\Models\Guarantor;
use App\Models\InstallmentAccount;
use App\Models\InstallmentPayment;
use App\Models\InstallmentSchedule;
use App\Models\InstallmentSchemeVersion;
use App\Models\InventoryLocation;
use App\Models\Product;
use App\Models\Promotion;
use App\Models\Purchase;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SalePayment;
use App\Models\Staff;
use App\Models\Supplier;
use App\Models\TaxRate;
use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\Warehouse;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class TgBrothersClientDemoSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(TgBrothersSetupSeeder::class);

        DB::transaction(function () {
            $now = Carbon::now();
            $year = $now->year;

            $branches = Branch::orderBy('id')->get()->keyBy('code');
            $ho = $branches['TG-HO-KAT'] ?? Branch::firstOrFail();
            $midBr = $branches['TG-BR-MID'] ?? $ho;
            $embEl = $branches['TG-EL-EMB'] ?? $ho;
            $kahEl = $branches['TG-EL-KAH'] ?? $ho;
            $embHm = $branches['TG-HM-EMB'] ?? $ho;
            $midHm = $branches['TG-HM-MID'] ?? $ho;

            $allBranches = [$ho, $midBr, $embEl, $kahEl, $embHm, $midHm];

            $admin = User::where('email', 'owner@example.com')->first() ?? User::firstOrFail();
            $cashierKat = User::where('email', 'cashier.katuwana@tgelectronics.lk')->first() ?? $admin;
            $cashierMid = User::where('email', 'cashier.middeniya@tgelectronics.lk')->first() ?? $admin;
            $cashierEmb = User::where('email', 'cashier.embilipitiya@tgelectronics.lk')->first() ?? $admin;
            $managerKat = User::where('email', 'manager.katuwana@tgelectronics.lk')->first() ?? $admin;
            $collectorUser = User::where('email', 'collections@tgelectronics.lk')->first() ?? $admin;
            $warehouseUser = User::where('email', 'warehouse@tgelectronics.lk')->first() ?? $admin;

            // 1. Shop GPS & Tax Rates
            DB::table('system_settings')->updateOrInsert(
                ['key' => 'shop_gps'],
                [
                    'value' => json_encode([
                        'shop_name' => 'T.G. Brothers (Head Office)',
                        'shop_code' => 'TG-HO-KAT',
                        'shop_address' => 'Urubokka Road, Katuwana',
                        'lat' => 6.2389,
                        'lng' => 80.6927,
                    ], JSON_THROW_ON_ERROR),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]
            );

            TaxRate::updateOrCreate(
                ['code' => 'NO-TAX', 'effective_from' => '2026-01-01'],
                ['rate' => '0.0000', 'inclusive' => true, 'description' => 'Tax Exempt / Zero-Rated Retail Goods']
            );
            $vatTax = TaxRate::updateOrCreate(
                ['code' => 'VAT-18', 'effective_from' => '2026-01-01'],
                ['rate' => '18.0000', 'inclusive' => true, 'description' => 'Standard Sri Lanka VAT 18% (Inclusive)']
            );

            // 2. Warehouses & Locations per Branch
            $whByBranch = [];
            $locByBranch = [];
            foreach ($allBranches as $br) {
                $wh = Warehouse::where('branch_id', $br->id)->first();
                if (! $wh) {
                    $wh = Warehouse::create([
                        'branch_id' => $br->id,
                        'code' => 'WH-' . $br->code,
                        'name' => $br->name . ' Main Warehouse',
                        'address' => $br->address,
                        'phone' => $br->phone,
                        'email' => $br->email,
                        'active' => true,
                    ]);
                }
                $whByBranch[$br->id] = $wh;

                $loc = InventoryLocation::where('branch_id', $br->id)->where('type', 'warehouse')->first();
                if (! $loc) {
                    $loc = InventoryLocation::create([
                        'branch_id' => $br->id,
                        'warehouse_id' => $wh->id,
                        'type' => 'warehouse',
                        'name' => $br->name . ' Store',
                    ]);
                }
                $locByBranch[$br->id] = $loc;
            }

            // 3. Bank Accounts (branch-scoped)
            $bankDefs = [
                ['branch_id' => $ho->id, 'bank_name' => 'Bank of Ceylon', 'account_number' => '0081-2248-4401', 'branch' => 'Katuwana', 'account_type' => 'current', 'current_balance' => 4850000.00],
                ['branch_id' => $embEl->id, 'bank_name' => 'Commercial Bank of Ceylon PLC', 'account_number' => '1004-7782-1190', 'branch' => 'Embilipitiya', 'account_type' => 'current', 'current_balance' => 2640000.00],
                ['branch_id' => $midBr->id, 'bank_name' => "People's Bank", 'account_number' => '219-1001-552091', 'branch' => 'Middeniya', 'account_type' => 'collection_escrow', 'current_balance' => 1425000.00],
                ['branch_id' => $kahEl->id, 'bank_name' => 'Hatton National Bank (HNB)', 'account_number' => '0480-2009-3318', 'branch' => 'Kahawatta', 'account_type' => 'collection_escrow', 'current_balance' => 980000.00],
            ];
            $bankByBranch = [];
            foreach ($bankDefs as $b) {
                DB::table('bank_accounts')->updateOrInsert(
                    ['account_number' => $b['account_number']],
                    array_merge($b, ['created_at' => $now->copy()->subDays(20), 'updated_at' => $now])
                );
                $row = DB::table('bank_accounts')->where('account_number', $b['account_number'])->first();
                $bankByBranch[$b['branch_id']] = $row;

                if (! DB::table('bank_transactions')->where('bank_account_id', $row->id)->exists()) {
                    DB::table('bank_transactions')->insert([
                        'bank_account_id' => $row->id,
                        'type' => 'deposit',
                        'amount' => $b['current_balance'],
                        'reference' => 'OPEN-' . $b['branch'],
                        'description' => 'Opening verified bank passbook balance for ' . $b['branch'],
                        'created_at' => $now->copy()->subDays(15),
                        'updated_at' => $now->copy()->subDays(15),
                    ]);
                }
            }

            // 4. Staff Directory (across Katuwana, Middeniya, Embilipitiya, Kahawatta)
            $staffDefs = [
                ['code' => 'STF-KAT-01', 'branch_id' => $ho->id, 'user_id' => $managerKat->id, 'name' => 'Kasun Jayawardena', 'designation' => 'Showroom Manager', 'phone' => '077-2248401', 'email' => 'manager.katuwana@tgelectronics.lk', 'target' => 2500000],
                ['code' => 'STF-KAT-02', 'branch_id' => $ho->id, 'user_id' => $cashierKat->id, 'name' => 'Nadeesha Kumari', 'designation' => 'Cashier', 'phone' => '071-2248402', 'email' => 'cashier.katuwana@tgelectronics.lk', 'target' => 950000],
                ['code' => 'STF-KAT-03', 'branch_id' => $ho->id, 'user_id' => null, 'name' => 'Ruwan Pathirana', 'designation' => 'Service Technician', 'phone' => '076-4451120', 'email' => 'tech.katuwana@tgelectronics.lk', 'target' => 0],
                ['code' => 'STF-KAT-04', 'branch_id' => $ho->id, 'user_id' => $warehouseUser->id, 'name' => 'Chaminda Bandara', 'designation' => 'Warehouse Manager', 'phone' => '077-8891234', 'email' => 'warehouse@tgelectronics.lk', 'target' => 0],
                ['code' => 'STF-MID-01', 'branch_id' => $midBr->id, 'user_id' => $cashierMid->id, 'name' => 'Chathura Wijesinghe', 'designation' => 'Field Sales Officer', 'phone' => '077-2247201', 'email' => 'cashier.middeniya@tgelectronics.lk', 'target' => 1400000],
                ['code' => 'STF-EMB-01', 'branch_id' => $embEl->id, 'user_id' => $cashierEmb->id, 'name' => 'Dilshan Perera', 'designation' => 'Showroom Sales Executive', 'phone' => '071-2230190', 'email' => 'cashier.embilipitiya@tgelectronics.lk', 'target' => 1600000],
                ['code' => 'STF-COL-01', 'branch_id' => $ho->id, 'user_id' => $collectorUser->id, 'name' => 'Prasanna Wickrama', 'designation' => 'Collection Officer', 'phone' => '072-3334455', 'email' => 'collections@tgelectronics.lk', 'target' => 1800000],
                ['code' => 'STF-KAH-01', 'branch_id' => $kahEl->id, 'user_id' => null, 'name' => 'Sampath Rathnayake', 'designation' => 'Driver & Delivery Rep', 'phone' => '078-2050611', 'email' => 'driver.kahawatta@tgelectronics.lk', 'target' => 900000],
            ];
            $staffByCode = [];
            foreach ($staffDefs as $s) {
                $staffByCode[$s['code']] = Staff::updateOrCreate(
                    ['code' => $s['code']],
                    [
                        'branch_id' => $s['branch_id'],
                        'user_id' => $s['user_id'],
                        'name' => $s['name'],
                        'designation' => $s['designation'],
                        'phone' => $s['phone'],
                        'email' => $s['email'],
                        'monthly_sales_target' => $s['target'],
                        'joined_date' => '2025-01-15',
                        'active' => true,
                    ]
                );
            }

            // Staff Wallets & Salary Advances
            if (DB::table('staff_wallet_requests')->count() === 0) {
                $rep = $staffByCode['STF-MID-01'];
                $col = $staffByCode['STF-COL-01'];
                $w1 = DB::table('staff_wallet_requests')->insertGetId([
                    'staff_id' => $col->id,
                    'created_by' => $admin->id,
                    'approved_by' => $admin->id,
                    'type' => 'commission',
                    'amount' => 45000.00,
                    'reason' => 'November route arrears collection target commission bonus',
                    'status' => 'approved',
                    'created_at' => $now->copy()->subDays(5),
                    'updated_at' => $now->copy()->subDays(5),
                ]);
                DB::table('staff_wallet_entries')->insert([
                    'staff_wallet_request_id' => $w1,
                    'staff_id' => $col->id,
                    'credit' => 45000.00,
                    'debit' => 0.00,
                    'created_at' => $now->copy()->subDays(5),
                ]);

                $w2 = DB::table('staff_wallet_requests')->insertGetId([
                    'staff_id' => $rep->id,
                    'created_by' => $admin->id,
                    'approved_by' => $admin->id,
                    'type' => 'advance',
                    'amount' => 25000.00,
                    'reason' => 'Approved salary advance — December payroll deduction',
                    'status' => 'approved',
                    'created_at' => $now->copy()->subDays(4),
                    'updated_at' => $now->copy()->subDays(4),
                ]);
                DB::table('staff_wallet_entries')->insert([
                    'staff_wallet_request_id' => $w2,
                    'staff_id' => $rep->id,
                    'credit' => 0.00,
                    'debit' => 25000.00,
                    'created_at' => $now->copy()->subDays(4),
                ]);

                DB::table('staff_wallet_requests')->insert([
                    'staff_id' => $staffByCode['STF-EMB-01']->id,
                    'created_by' => $cashierEmb->id,
                    'approved_by' => null,
                    'type' => 'advance',
                    'amount' => 15000.00,
                    'reason' => 'Pending salary advance request for field travel & accommodation',
                    'status' => 'pending',
                    'created_at' => $now->copy()->subHours(6),
                    'updated_at' => $now->copy()->subHours(6),
                ]);
            }

            // 5. Fixed Assets
            $assetDefs = [
                ['code' => 'AST-KAT-001', 'branch_id' => $ho->id, 'name' => 'Showroom 4K Demo Wall & Bracket Rack', 'category' => 'Showroom Fixtures', 'serial_number' => 'FIX-KAT-8801', 'location_detail' => 'Katuwana Head Office Main Floor', 'purchased_on' => '2025-03-10', 'purchase_cost' => 185000, 'useful_life_months' => 60, 'staff_id' => $staffByCode['STF-KAT-01']->id, 'status' => 'active'],
                ['code' => 'AST-KAT-002', 'branch_id' => $ho->id, 'name' => 'Epson LQ-310 A5 Dot-Matrix Billing Printer', 'category' => 'IT & POS Hardware', 'serial_number' => 'EPS-310-9914', 'location_detail' => 'Katuwana Counter Terminal 01', 'purchased_on' => '2025-06-18', 'purchase_cost' => 78500, 'useful_life_months' => 48, 'staff_id' => $staffByCode['STF-KAT-02']->id, 'status' => 'active'],
                ['code' => 'AST-EMB-001', 'branch_id' => $embEl->id, 'name' => 'Heavy-Duty Branch Cash Vault Safe', 'category' => 'Office Security', 'serial_number' => 'VAULT-EMB-441', 'location_detail' => 'Embilipitiya Back Office', 'purchased_on' => '2025-04-22', 'purchase_cost' => 145000, 'useful_life_months' => 120, 'staff_id' => $staffByCode['STF-EMB-01']->id, 'status' => 'active'],
            ];
            foreach ($assetDefs as $a) {
                DB::table('assets')->updateOrInsert(
                    ['code' => $a['code']],
                    array_merge($a, ['created_at' => $now, 'updated_at' => $now])
                );
            }

            // 6. Categories & Brands
            $catDefs = [
                ['code' => 'CAT-TV', 'name' => 'Smart TVs & Audio', 'description' => 'LED, 4K UHD Google TVs, Soundbars & Home Theater Systems'],
                ['code' => 'CAT-REF', 'name' => 'Refrigerators & Freezers', 'description' => 'Single/Double Door Inverter Fridges & Deep Freezers'],
                ['code' => 'CAT-WM', 'name' => 'Washing Machines', 'description' => 'Top Load, Front Load & Twin-Tub Washers'],
                ['code' => 'CAT-APP', 'name' => 'Kitchen & Home Appliances', 'description' => 'Gas Cookers, Rice Cookers, Split AC & Stand Fans'],
                ['code' => 'CAT-FUR', 'name' => 'Furniture & Home Living', 'description' => 'Teak Wardrobes, Sofa Suites, Dining Tables & Mattresses'],
                ['code' => 'CAT-MOB', 'name' => 'Smartphones & IT', 'description' => '5G Smartphones, Tablets & Accessories'],
            ];
            $cats = [];
            foreach ($catDefs as $c) {
                $cats[$c['code']] = Category::updateOrCreate(['name' => $c['name']], ['code' => $c['code'], 'description' => $c['description'], 'active' => true]);
            }

            $brandDefs = [
                ['name' => 'Samsung', 'country' => 'South Korea', 'website' => 'https://samsung.com', 'support_contact' => '011-5551000'],
                ['name' => 'LG', 'country' => 'South Korea', 'website' => 'https://lg.com', 'support_contact' => '011-2575888'],
                ['name' => 'Singer', 'country' => 'Sri Lanka', 'website' => 'https://singersl.com', 'support_contact' => '011-2434444'],
                ['name' => 'Damro', 'country' => 'Sri Lanka', 'website' => 'https://damro.lk', 'support_contact' => '011-2545555'],
                ['name' => 'Sony', 'country' => 'Japan', 'website' => 'https://sony.com', 'support_contact' => '011-2697952'],
                ['name' => 'Abans', 'country' => 'Sri Lanka', 'website' => 'https://abansgroup.com', 'support_contact' => '011-2575888'],
                ['name' => 'Apple', 'country' => 'USA', 'website' => 'https://apple.com', 'support_contact' => '011-2575888'],
            ];
            $brands = [];
            foreach ($brandDefs as $b) {
                $brands[$b['name']] = Brand::updateOrCreate(['name' => $b['name']], array_merge($b, ['active' => true]));
            }

            // 7. 14 Electronics & Furniture Products
            $productDefs = [
                ['sku' => 'SAM-TV-55C700', 'barcode' => '8806091234567', 'model' => 'UA55CU7000', 'name' => 'Samsung 55" Crystal 4K UHD Smart TV', 'cat' => 'CAT-TV', 'brand' => 'Samsung', 'cost' => 165000, 'cash' => 198000, 'whs' => 185000, 'inst' => 210000, 'war' => '24 Months', 'serial' => true],
                ['sku' => 'SAM-TV-43T5300', 'barcode' => '8806091234512', 'model' => 'UA43T5300', 'name' => 'Samsung 43" Full HD Smart TV', 'cat' => 'CAT-TV', 'brand' => 'Samsung', 'cost' => 104000, 'cash' => 126000, 'whs' => 118000, 'inst' => 134000, 'war' => '24 Months', 'serial' => true],
                ['sku' => 'SNY-TV-50X75K', 'barcode' => '4791028374699', 'model' => 'KD-50X75K', 'name' => 'Sony Bravia 50" 4K Google TV', 'cat' => 'CAT-TV', 'brand' => 'Sony', 'cost' => 175000, 'cash' => 215000, 'whs' => 202000, 'inst' => 228000, 'war' => '24 Months', 'serial' => true],
                ['sku' => 'LG-TV-43UR750', 'barcode' => '8801041989911', 'model' => '43UR7500', 'name' => 'LG 43" 4K Smart UHD WebOS AI TV', 'cat' => 'CAT-TV', 'brand' => 'LG', 'cost' => 102000, 'cash' => 125000, 'whs' => 117000, 'inst' => 132000, 'war' => '24 Months', 'serial' => true],
                ['sku' => 'SNY-HT-S40R', 'barcode' => '4791028379988', 'model' => 'HT-S40R', 'name' => 'Sony Real 5.1ch Dolby Soundbar Home Theater', 'cat' => 'CAT-TV', 'brand' => 'Sony', 'cost' => 78000, 'cash' => 95000, 'whs' => 89000, 'inst' => 102000, 'war' => '12 Months', 'serial' => true],
                ['sku' => 'LG-REF-260L-INV', 'barcode' => '8801041987654', 'model' => 'GL-B282', 'name' => 'LG Inverter Linear Refrigerator 260L', 'cat' => 'CAT-REF', 'brand' => 'LG', 'cost' => 142000, 'cash' => 169500, 'whs' => 159000, 'inst' => 179000, 'war' => '60 Months', 'serial' => true],
                ['sku' => 'SNG-REF-190L', 'barcode' => '4792019381122', 'model' => 'SBS-190', 'name' => 'Singer Eco Cool Direct-Cool Fridge 190L', 'cat' => 'CAT-REF', 'brand' => 'Singer', 'cost' => 79000, 'cash' => 96500, 'whs' => 91000, 'inst' => 104000, 'war' => '36 Months', 'serial' => true],
                ['sku' => 'SNG-WM-FL80', 'barcode' => '4792019384756', 'model' => 'SWM-FL80', 'name' => 'Singer Front Load Washing Machine 8kg', 'cat' => 'CAT-WM', 'brand' => 'Singer', 'cost' => 115000, 'cash' => 138000, 'whs' => 129000, 'inst' => 148000, 'war' => '24 Months', 'serial' => true],
                ['sku' => 'ABN-AC-INV-12K', 'barcode' => '4791028374652', 'model' => 'AB-INV12', 'name' => 'Abans Inverter Split Air Conditioner 12000 BTU', 'cat' => 'CAT-APP', 'brand' => 'Abans', 'cost' => 158000, 'cash' => 189000, 'whs' => 178000, 'inst' => 198000, 'war' => '36 Months', 'serial' => true],
                ['sku' => 'SNG-GC-2BSS', 'barcode' => '4792019388801', 'model' => 'GC-2BSS', 'name' => 'Singer 2-Burner Stainless Steel Gas Cooker', 'cat' => 'CAT-APP', 'brand' => 'Singer', 'cost' => 14500, 'cash' => 19500, 'whs' => 17800, 'inst' => 21500, 'war' => '12 Months', 'serial' => false],
                ['sku' => 'DAM-WD-4D-MIR', 'barcode' => '4796018294711', 'model' => 'WDB-4D-TK', 'name' => 'Damro Luxury Teak 4-Door Wardrobe with Mirror', 'cat' => 'CAT-FUR', 'brand' => 'Damro', 'cost' => 82000, 'cash' => 105000, 'whs' => 97500, 'inst' => 112000, 'war' => '36 Months', 'serial' => false],
                ['sku' => 'DAM-SF-321', 'barcode' => '4796018294822', 'model' => 'SOFA-321', 'name' => 'Damro Classic 3+2+1 Living Room Sofa Suite', 'cat' => 'CAT-FUR', 'brand' => 'Damro', 'cost' => 132000, 'cash' => 165000, 'whs' => 152000, 'inst' => 175000, 'war' => '36 Months', 'serial' => false],
                ['sku' => 'DAM-DIN-6ST', 'barcode' => '4796018294833', 'model' => 'DIN-6ST', 'name' => 'Damro Mahogany 6-Seater Dining Table Set', 'cat' => 'CAT-FUR', 'brand' => 'Damro', 'cost' => 94000, 'cash' => 119000, 'whs' => 110000, 'inst' => 128000, 'war' => '36 Months', 'serial' => false],
                ['sku' => 'SAM-SMA54-5G', 'barcode' => '8806094827162', 'model' => 'SM-A546', 'name' => 'Samsung Galaxy A54 5G 8GB/256GB', 'cat' => 'CAT-MOB', 'brand' => 'Samsung', 'cost' => 98000, 'cash' => 119000, 'whs' => 112000, 'inst' => 128000, 'war' => '12 Months', 'serial' => true],
            ];
            $products = [];
            foreach ($productDefs as $p) {
                $products[$p['sku']] = Product::updateOrCreate(
                    ['sku' => $p['sku']],
                    [
                        'barcode' => $p['barcode'],
                        'model_number' => $p['model'],
                        'name' => $p['name'],
                        'category_id' => $cats[$p['cat']]->id,
                        'brand_id' => $brands[$p['brand']]->id,
                        'unit' => 'pcs',
                        'cost_price' => $p['cost'],
                        'cash_price' => $p['cash'],
                        'wholesale_price' => $p['whs'],
                        'installment_price' => $p['inst'],
                        'warranty_period' => $p['war'],
                        'reorder_level' => 3,
                        'serial_tracked' => $p['serial'],
                        'tax_rate_id' => $vatTax->id,
                        'active' => true,
                    ]
                );
            }

            // 8. Opening Stock Across All 6 Branch Warehouses + Serials
            foreach ($products as $sku => $prod) {
                foreach ($allBranches as $idxBr => $br) {
                    $loc = $locByBranch[$br->id];
                    $qty = ($br->id === $ho->id) ? 18 : (($idxBr % 2 === 0) ? 8 : 6);
                    $existing = DB::table('stock_balances')
                        ->where('inventory_location_id', $loc->id)
                        ->where('product_id', $prod->id)
                        ->first();
                    if (! $existing) {
                        DB::table('stock_balances')->insert([
                            'inventory_location_id' => $loc->id,
                            'product_id' => $prod->id,
                            'quantity' => $qty,
                            'reserved' => 0,
                            'quarantined' => 0,
                            'average_cost' => $prod->cost_price,
                            'created_at' => $now->copy()->subDays(25),
                            'updated_at' => $now->copy()->subDays(25),
                        ]);
                        DB::table('stock_movements')->insert([
                            'reference' => (string) Str::uuid(),
                            'operation_id' => (string) Str::uuid(),
                            'inventory_location_id' => $loc->id,
                            'product_id' => $prod->id,
                            'actor_id' => $admin->id,
                            'quantity' => $qty,
                            'type' => 'inward',
                            'reason' => 'Initial opening stock balance — ' . $br->name,
                            'unit_cost' => $prod->cost_price,
                            'created_at' => $now->copy()->subDays(25),
                        ]);
                    }
                }
            }

            // Seed Product Serials in Head Office & Showrooms
            $serialTargets = [
                ['sku' => 'SAM-TV-55C700', 'loc' => $locByBranch[$ho->id]->id, 'prefix' => 'SN-SAM55-'],
                ['sku' => 'LG-REF-260L-INV', 'loc' => $locByBranch[$ho->id]->id, 'prefix' => 'SN-LGREF-'],
                ['sku' => 'SNY-TV-50X75K', 'loc' => $locByBranch[$embEl->id]->id, 'prefix' => 'SN-SNY50-'],
                ['sku' => 'SNG-WM-FL80', 'loc' => $locByBranch[$midBr->id]->id, 'prefix' => 'SN-SNGWM-'],
            ];
            foreach ($serialTargets as $st) {
                $p = $products[$st['sku']];
                for ($n = 1; $n <= 4; $n++) {
                    $num = $st['prefix'] . sprintf('%04d', $n);
                    DB::table('product_serials')->insertOrIgnore([
                        'product_id' => $p->id,
                        'number' => $num,
                        'inventory_location_id' => $st['loc'],
                        'sale_id' => null,
                        'status' => 'in_stock',
                        'created_at' => $now->copy()->subDays(20),
                        'updated_at' => $now->copy()->subDays(20),
                    ]);
                }
            }

            // 9. Purchase Orders (Procurement & Supplier Ledger)
            $supSam = Supplier::where('code', 'SUP-SAM-01')->first();
            $supDam = Supplier::where('code', 'SUP-DAM-01')->first();
            if ($supSam) {
                $po1 = Purchase::firstOrCreate(
                    ['document_number' => 'PO-2026-00101'],
                    [
                        'reference' => (string) Str::uuid(),
                        'branch_id' => $ho->id,
                        'supplier_id' => $supSam->id,
                        'warehouse_id' => $whByBranch[$ho->id]->id,
                        'created_by' => $admin->id,
                        'approved_by' => $admin->id,
                        'total' => 3300000.00,
                        'supplier_invoice' => 'INV-SAM-98214',
                        'order_date' => $now->copy()->subDays(18)->toDateString(),
                        'expected_on' => $now->copy()->subDays(15)->toDateString(),
                        'payment_terms' => 'Net 30 Days',
                        'status' => 'received',
                        'is_draft' => false,
                        'revision' => 1,
                        'notes' => 'Head Office stock intake — Samsung 55" 4K UHD TVs.',
                        'created_at' => $now->copy()->subDays(18),
                        'updated_at' => $now->copy()->subDays(15),
                    ]
                );
                if ($po1->items()->count() === 0) {
                    $po1->items()->create([
                        'product_id' => $products['SAM-TV-55C700']->id,
                        'quantity' => 20,
                        'unit_cost' => 165000.00,
                        'line_total' => 3300000.00,
                    ]);
                }
            }
            if ($supDam) {
                $po2 = Purchase::firstOrCreate(
                    ['document_number' => 'PO-2026-00102'],
                    [
                        'reference' => (string) Str::uuid(),
                        'branch_id' => $ho->id,
                        'supplier_id' => $supDam->id,
                        'warehouse_id' => $whByBranch[$ho->id]->id,
                        'created_by' => $admin->id,
                        'approved_by' => $admin->id,
                        'total' => 1884000.00,
                        'supplier_invoice' => 'INV-DAM-44102',
                        'order_date' => $now->copy()->subDays(12)->toDateString(),
                        'expected_on' => $now->copy()->subDays(10)->toDateString(),
                        'payment_terms' => 'Net 45 Days',
                        'status' => 'received',
                        'is_draft' => false,
                        'revision' => 1,
                        'notes' => 'T.G. Homes furniture replenishment batch.',
                        'created_at' => $now->copy()->subDays(12),
                        'updated_at' => $now->copy()->subDays(10),
                    ]
                );
                if ($po2->items()->count() === 0) {
                    $po2->items()->create([
                        'product_id' => $products['DAM-WD-4D-MIR']->id,
                        'quantity' => 10,
                        'unit_cost' => 82000.00,
                        'line_total' => 820000.00,
                    ]);
                    $po2->items()->create([
                        'product_id' => $products['DAM-SF-321']->id,
                        'quantity' => 8,
                        'unit_cost' => 133000.00,
                        'line_total' => 1064000.00,
                    ]);
                }
            }

            // 10. Vehicles, Vehicle Inventory Locations & Delivery Routes
            $vehDefs = [
                ['reg' => 'SP-CAD-8924', 'branch' => $ho->id, 'make' => 'Isuzu', 'model' => 'NPR 71 Cargo Lorry 14ft', 'type' => 'Lorry', 'cap' => 3500, 'mileage' => 78420, 'chassis' => 'ISZ-NPR71-TG8924', 'ins' => '2027-11-15', 'lic' => '2027-10-27'],
                ['reg' => 'SP-NB-4412', 'branch' => $embEl->id, 'make' => 'Toyota', 'model' => 'Dyna 250 Medium Truck', 'type' => 'Truck', 'cap' => 2500, 'mileage' => 64110, 'chassis' => 'TOY-DYN250-TG4412', 'ins' => '2027-09-20', 'lic' => '2027-08-30'],
                ['reg' => 'SP-LG-3318', 'branch' => $midBr->id, 'make' => 'Mahindra', 'model' => 'Bolero Maxi Truck', 'type' => 'Van', 'cap' => 1500, 'mileage' => 41900, 'chassis' => 'MAH-BOL-TG3318', 'ins' => '2027-12-05', 'lic' => '2027-11-28'],
            ];
            $vehicles = [];
            $vehLocations = [];
            foreach ($vehDefs as $v) {
                $veh = Vehicle::updateOrCreate(
                    ['registration_number' => $v['reg']],
                    [
                        'branch_id' => $v['branch'],
                        'make' => $v['make'],
                        'model' => $v['model'],
                        'type' => $v['type'],
                        'capacity_kg' => $v['cap'],
                        'mileage' => $v['mileage'],
                        'chassis_number' => $v['chassis'],
                        'insurance_expiry' => $v['ins'],
                        'licence_expiry' => $v['lic'],
                        'active' => true,
                    ]
                );
                $vehicles[$v['reg']] = $veh;
                $vehLocations[$v['reg']] = InventoryLocation::firstOrCreate(
                    ['vehicle_id' => $veh->id],
                    ['branch_id' => $veh->branch_id, 'type' => 'vehicle', 'name' => 'Mobile Van ' . $veh->registration_number]
                );
            }

            // Load sample van stock onto SP-CAD-8924
            $vanLoc = $vehLocations['SP-CAD-8924'];
            foreach (['SAM-TV-43T5300', 'SNG-GC-2BSS', 'DAM-WD-4D-MIR'] as $sku) {
                $p = $products[$sku];
                if (! DB::table('stock_balances')->where('inventory_location_id', $vanLoc->id)->where('product_id', $p->id)->exists()) {
                    DB::table('stock_balances')->insert([
                        'inventory_location_id' => $vanLoc->id,
                        'product_id' => $p->id,
                        'quantity' => 3,
                        'reserved' => 0,
                        'quarantined' => 0,
                        'average_cost' => $p->cost_price,
                        'created_at' => $now->copy()->subHours(4),
                        'updated_at' => $now->copy()->subHours(4),
                    ]);
                    DB::table('stock_movements')->insert([
                        'reference' => (string) Str::uuid(),
                        'operation_id' => (string) Str::uuid(),
                        'inventory_location_id' => $vanLoc->id,
                        'product_id' => $p->id,
                        'actor_id' => $admin->id,
                        'quantity' => 3,
                        'type' => 'inward',
                        'reason' => 'Daily vehicle loading manifest TRP-2026-1001',
                        'unit_cost' => $p->cost_price,
                        'created_at' => $now->copy()->subHours(4),
                    ]);
                }
            }

            // Delivery Routes (Southern & Sabaragamuwa coordinates)
            $routeKatMid = DeliveryRoute::updateOrCreate(
                ['code' => 'RT-KAT-MID'],
                [
                    'branch_id' => $ho->id,
                    'name' => 'Katuwana — Walasmulla — Middeniya Corridor',
                    'active' => true,
                    'planning' => [
                        'selling_corridor' => 'Katuwana → Walasmulla → Middeniya',
                        'approx_distance_km' => 42,
                        'assigned_vehicle' => 'SP-CAD-8924',
                        'description' => 'Primary southern furniture, TV, and field collection route.',
                        'start_location_name' => 'T.G. Brothers Head Office, Katuwana',
                        'start_lat' => 6.2389,
                        'start_lng' => 80.6927,
                        'end_location_name' => 'T.G. Homes, Walasmulla Rd, Middeniya',
                        'end_lat' => 6.2547,
                        'end_lng' => 80.7689,
                        'selling_target_lkr' => 650000,
                        'stops' => [
                            ['id' => 1, 'name' => 'Urubokka Junction', 'sequence' => 1, 'city' => 'Katuwana', 'lat' => 6.2389, 'lng' => 80.6927, 'estimated_minutes' => 15, 'scheduled_time' => '09:00 AM', 'customer_count' => 4, 'selling_focus' => 'Installment Collections & TVs'],
                            ['id' => 2, 'name' => 'Walasmulla Town', 'sequence' => 2, 'city' => 'Walasmulla', 'lat' => 6.1489, 'lng' => 80.6974, 'estimated_minutes' => 35, 'scheduled_time' => '10:30 AM', 'customer_count' => 6, 'selling_focus' => 'Home Appliances & Recoveries'],
                            ['id' => 3, 'name' => 'Middeniya Showroom Hub', 'sequence' => 3, 'city' => 'Middeniya', 'lat' => 6.2547, 'lng' => 80.7689, 'estimated_minutes' => 45, 'scheduled_time' => '01:00 PM', 'customer_count' => 5, 'selling_focus' => 'Furniture & Fridge Deliveries'],
                        ],
                    ],
                ]
            );
            $routeEmb = DeliveryRoute::updateOrCreate(
                ['code' => 'RT-EMB-01'],
                [
                    'branch_id' => $embEl->id,
                    'name' => 'Embilipitiya — Pallegama — Nonagama Loop',
                    'active' => true,
                    'planning' => [
                        'selling_corridor' => 'Pallegama → Embilipitiya → Nonagama',
                        'approx_distance_km' => 54,
                        'assigned_vehicle' => 'SP-NB-4412',
                        'start_location_name' => 'T.G. Electronics, Pallegama, Embilipitiya',
                        'start_lat' => 6.3422,
                        'start_lng' => 80.8489,
                        'end_location_name' => 'Nonagama Junction',
                        'end_lat' => 6.1436,
                        'end_lng' => 80.9852,
                        'selling_target_lkr' => 750000,
                        'stops' => [
                            ['id' => 1, 'name' => 'Pallegama Showroom', 'sequence' => 1, 'city' => 'Embilipitiya', 'lat' => 6.3422, 'lng' => 80.8489, 'estimated_minutes' => 20, 'scheduled_time' => '09:15 AM', 'customer_count' => 5, 'selling_focus' => 'Appliances & Collections'],
                            ['id' => 2, 'name' => 'Udawalawa Town', 'sequence' => 2, 'city' => 'Udawalawa', 'lat' => 6.4384, 'lng' => 80.8886, 'estimated_minutes' => 40, 'scheduled_time' => '11:30 AM', 'customer_count' => 4, 'selling_focus' => 'Refrigerators & Furniture'],
                        ],
                    ],
                ]
            );
            DeliveryRoute::updateOrCreate(
                ['code' => 'RT-KAH-01'],
                [
                    'branch_id' => $kahEl->id,
                    'name' => 'Kahawatta — Endana — Pelmadulla Route',
                    'active' => true,
                    'planning' => [
                        'selling_corridor' => 'Endana → Kahawatta → Pelmadulla',
                        'approx_distance_km' => 34,
                        'assigned_vehicle' => 'SP-LG-3318',
                        'start_location_name' => 'T.G. Electronics, Endana, Kahawatta',
                        'start_lat' => 6.5789,
                        'start_lng' => 80.5736,
                        'end_location_name' => 'Pelmadulla Town',
                        'end_lat' => 6.6203,
                        'end_lng' => 80.5382,
                        'selling_target_lkr' => 450000,
                    ],
                ]
            );

            // Active Trip
            $trip = Trip::firstOrCreate(
                ['reference' => 'TRP-2026-1001'],
                [
                    'branch_id' => $ho->id,
                    'vehicle_id' => $vehicles['SP-CAD-8924']->id,
                    'active_vehicle_id' => $vehicles['SP-CAD-8924']->id,
                    'warehouse_id' => $whByBranch[$ho->id]->id,
                    'route_id' => $routeKatMid->id,
                    'created_by' => $admin->id,
                    'approved_by' => $admin->id,
                    'submitted_by' => $admin->id,
                    'loaded_by' => $warehouseUser->id,
                    'scheduled_date' => $now->toDateString(),
                    'status' => 'in_progress',
                    'opening_mileage' => 78420,
                    'started_at' => $now->copy()->subHours(3),
                ]
            );
            DB::table('trip_staff')->insertOrIgnore([
                ['trip_id' => $trip->id, 'user_id' => $collectorUser->id],
            ]);

            // 11. 15 Customers & 10 Branch-Matched Guarantors
            $custDefs = [
                ['code' => 'CUST-00101', 'nic' => '198921503418', 'name' => 'Kavinda Perera', 'phone' => '077-4528910', 'addr' => 'Urubokka Road, Katuwana', 'br' => $ho->id, 'limit' => 350000],
                ['code' => 'CUST-00102', 'nic' => '199254302144', 'name' => 'Fathima Rizna', 'phone' => '071-8902341', 'addr' => 'Main Street, Katuwana', 'br' => $ho->id, 'limit' => 280000],
                ['code' => 'CUST-00103', 'nic' => '198219401293', 'name' => 'Sunil Shantha', 'phone' => '076-2345678', 'addr' => 'Walasmulla Road, Middeniya', 'br' => $midBr->id, 'limit' => 300000],
                ['code' => 'CUST-00104', 'nic' => '199078204910', 'name' => 'Chamara Jayasinghe', 'phone' => '075-9981234', 'addr' => 'Pallegama, Embilipitiya', 'br' => $embEl->id, 'limit' => 400000],
                ['code' => 'CUST-00105', 'nic' => '198412309876', 'name' => 'Priyantha Kumara', 'phone' => '077-3345566', 'addr' => 'Endana Junction, Kahawatta', 'br' => $kahEl->id, 'limit' => 250000],
                ['code' => 'CUST-00106', 'nic' => '199476543210', 'name' => 'Dilani Wickramasinghe', 'phone' => '071-4456677', 'addr' => 'New Town, Embilipitiya', 'br' => $embHm->id, 'limit' => 320000],
                ['code' => 'CUST-00107', 'nic' => '197965432198', 'name' => 'Ruwan Fernando', 'phone' => '072-8899001', 'addr' => 'Katuwana Road, Middeniya', 'br' => $midHm->id, 'limit' => 300000],
                ['code' => 'CUST-00108', 'nic' => '198644556677', 'name' => 'Nimali Senanayake', 'phone' => '075-1122334', 'addr' => 'Kirama Road, Katuwana', 'br' => $ho->id, 'limit' => 250000],
                ['code' => 'CUST-00109', 'nic' => '199112345678', 'name' => 'Bandula Gunawardena', 'phone' => '077-7788990', 'addr' => 'Moraketiya, Embilipitiya', 'br' => $embEl->id, 'limit' => 350000],
                ['code' => 'CUST-00110', 'nic' => '198356789012', 'name' => 'Sanjaya Liyanage', 'phone' => '071-2233445', 'addr' => 'Hellala, Middeniya', 'br' => $midBr->id, 'limit' => 220000],
                ['code' => 'CUST-00111', 'nic' => '199345678901', 'name' => 'Thushari Silva', 'phone' => '076-1123344', 'addr' => 'Godakawela Road, Kahawatta', 'br' => $kahEl->id, 'limit' => 260000],
                ['code' => 'CUST-00112', 'nic' => '198765432109', 'name' => 'Asela Jayakody', 'phone' => '072-6678899', 'addr' => 'Sankapala, Embilipitiya', 'br' => $embHm->id, 'limit' => 300000],
            ];
            $customers = [];
            foreach ($custDefs as $c) {
                $customers[] = Customer::firstOrCreate(
                    ['identity_number' => $c['nic']],
                    [
                        'code' => $c['code'],
                        'branch_id' => $c['br'],
                        'name' => $c['name'],
                        'phone' => $c['phone'],
                        'email' => strtolower(str_replace(' ', '.', $c['name'])) . '@gmail.com',
                        'address' => $c['addr'],
                        'credit_limit' => $c['limit'],
                        'credit_score' => 760,
                        'sms_consent' => true,
                        'birthday_sms_consent' => true,
                        'active' => true,
                    ]
                );
            }

            // Create 1-2 guarantors per branch so every branch's installment contracts have branch-valid guarantors
            $guarByBranch = [];
            $guarNames = [
                $ho->id => [['Gamini Wijesinghe', '196812345678', '071-8234567'], ['Saman Jayatilleke', '198123456789', '076-7345678']],
                $midBr->id => [['Chandana Abeyrathne', '197934567890', '072-6456789'], ['Upul Dharmadasa', '198345678901', '075-5567890']],
                $embEl->id => [['Sarath Weerakkody', '197256789012', '070-4678901'], ['Nalaka Ranasinghe', '198067890123', '078-3789012']],
                $kahEl->id => [['Sunil Rajapakse', '197778901234', '077-2890123']],
                $embHm->id => [['Anura Gunasekara', '198489012345', '071-1901234']],
                $midHm->id => [['Rohan Senaviratne', '197690123456', '076-0012345']],
            ];
            foreach ($guarNames as $bId => $list) {
                $guarByBranch[$bId] = [];
                foreach ($list as $gd) {
                    $guarByBranch[$bId][] = Guarantor::firstOrCreate(
                        ['identity_number' => $gd[1]],
                        [
                            'branch_id' => $bId,
                            'name' => $gd[0],
                            'phone' => $gd[2],
                            'relationship' => 'Family / Colleague',
                            'occupation' => 'Government / Business',
                            'monthly_income' => 115000,
                            'active' => true,
                        ]
                    );
                }
            }

            // 12. Promotions
            Promotion::updateOrCreate(
                ['code' => 'SAM-TV-15OFF'],
                [
                    'name' => 'Samsung 55" 4K TV Seasonal 15% Discount',
                    'type' => 'product_discount',
                    'description' => 'Save 15% on Samsung 55" Crystal 4K UHD Smart TV across all T.G. branches.',
                    'product_id' => $products['SAM-TV-55C700']->id,
                    'branch_id' => null,
                    'min_quantity' => 1.000,
                    'min_order_amount' => 0.00,
                    'discount_percent' => 15.0000,
                    'discount_amount' => 0.00,
                    'customer_group' => 'all',
                    'starts_on' => $now->copy()->subDays(5)->toDateString(),
                    'ends_on' => $now->copy()->addMonths(3)->toDateString(),
                    'active' => true,
                ]
            );
            Promotion::updateOrCreate(
                ['code' => 'LG-FLAT-10K'],
                [
                    'name' => 'LG Refrigerator Flat Rs. 10,000 Cash Discount',
                    'type' => 'flat_discount',
                    'description' => 'Instant Rs. 10,000 discount on LG Inverter Refrigerator 260L.',
                    'product_id' => $products['LG-REF-260L-INV']->id,
                    'branch_id' => null,
                    'min_quantity' => 1.000,
                    'min_order_amount' => 100000.00,
                    'discount_percent' => 0.0000,
                    'discount_amount' => 10000.00,
                    'customer_group' => 'all',
                    'starts_on' => $now->copy()->subDays(2)->toDateString(),
                    'ends_on' => $now->copy()->addMonths(2)->toDateString(),
                    'active' => true,
                ]
            );
            Promotion::updateOrCreate(
                ['code' => 'FREE-COOKER-DEAL'],
                [
                    'name' => 'Buy Damro 4-Door Wardrobe — Get Singer Gas Cooker FREE',
                    'type' => 'free_issue',
                    'description' => 'Free Singer 2-Burner Stainless Gas Cooker with Damro 4-Door Wardrobe.',
                    'product_id' => $products['DAM-WD-4D-MIR']->id,
                    'branch_id' => null,
                    'min_quantity' => 1.000,
                    'min_order_amount' => 0.00,
                    'discount_percent' => 0.0000,
                    'discount_amount' => 0.00,
                    'free_product_id' => $products['SNG-GC-2BSS']->id,
                    'free_quantity' => 1.000,
                    'customer_group' => 'all',
                    'starts_on' => $now->toDateString(),
                    'ends_on' => $now->copy()->addMonths(3)->toDateString(),
                    'active' => true,
                ]
            );

            // 13. Cash Register Shifts (past closed + open shift today)
            for ($d = 5; $d >= 1; $d--) {
                $shiftDate = $now->copy()->subDays($d);
                $shiftNum = sprintf('SFT-KAT-%s', $shiftDate->format('Ymd'));
                $expected = 10000 + 115000 + 38000 - 4500;
                DB::table('cash_shifts')->updateOrInsert(
                    ['shift_number' => $shiftNum],
                    [
                        'branch_id' => $ho->id,
                        'terminal' => 'Katuwana Till 01',
                        'opened_by' => $cashierKat->id,
                        'closed_by' => $cashierKat->id,
                        'opening_float' => 10000.00,
                        'cash_sales' => 115000.00,
                        'installment_deposits' => 38000.00,
                        'expected_cash' => $expected,
                        'actual_cash' => $expected,
                        'variance' => 0.00,
                        'status' => 'closed',
                        'opened_at' => $shiftDate->copy()->setTime(8, 30),
                        'closed_at' => $shiftDate->copy()->setTime(18, 30),
                        'closing_notes' => 'End-of-day drawer reconciled to office safe.',
                        'created_at' => $shiftDate->copy()->setTime(8, 30),
                        'updated_at' => $shiftDate->copy()->setTime(18, 30),
                    ]
                );
            }
            DB::table('cash_shifts')->updateOrInsert(
                ['shift_number' => sprintf('SFT-KAT-%s-OPEN', $now->format('Ymd'))],
                [
                    'branch_id' => $ho->id,
                    'terminal' => 'Katuwana Till 01',
                    'opened_by' => $admin->id,
                    'closed_by' => null,
                    'opening_float' => 15000.00,
                    'cash_sales' => 126000.00,
                    'installment_deposits' => 42000.00,
                    'expected_cash' => 183000.00,
                    'actual_cash' => 183000.00,
                    'variance' => 0.00,
                    'status' => 'open',
                    'opened_at' => $now->copy()->setTime(8, 30),
                    'closed_at' => null,
                    'closing_notes' => null,
                    'created_at' => $now->copy()->setTime(8, 30),
                    'updated_at' => $now,
                ]
            );

            // 14. Direct Cash/Card Sales (18 sales across the 6 branches)
            $allProdArray = array_values($products);
            for ($s = 1; $s <= 18; $s++) {
                $docNum = sprintf('INV-%d-CASH-%04d', $year, $s);
                $cust = $customers[($s - 1) % count($customers)];
                $brId = $cust->branch_id;
                $prod = $allProdArray[($s - 1) % count($allProdArray)];
                $saleDate = ($s <= 3)
                    ? $now->copy()->subHours($s)
                    : $now->copy()->subDays(22 - $s)->setTime(10 + ($s % 6), 20);
                $total = $prod->cash_price;

                $sale = Sale::firstOrCreate(
                    ['document_number' => $docNum],
                    [
                        'reference' => (string) Str::uuid(),
                        'branch_id' => $brId,
                        'inventory_location_id' => $locByBranch[$brId]->id,
                        'customer_id' => $cust->id,
                        'created_by' => $admin->id,
                        'subtotal' => $total,
                        'discount_total' => 0.00,
                        'tax_total' => 0.00,
                        'total' => $total,
                        'status' => 'posted',
                        'created_at' => $saleDate,
                        'updated_at' => $saleDate,
                    ]
                );

                if ($sale->items()->count() === 0) {
                    $sale->items()->create([
                        'product_id' => $prod->id,
                        'quantity' => 1.000,
                        'unit_price' => $total,
                        'line_total' => $total,
                        'unit_cost' => $prod->cost_price,
                        'discount' => 0.00,
                        'tax' => 0.00,
                        'tax_rate' => 0.0000,
                        'pricing_snapshot' => json_encode(['gross' => (string) $total]),
                        'created_at' => $saleDate,
                        'updated_at' => $saleDate,
                    ]);
                    $sale->payments()->create([
                        'amount' => $total,
                        'method' => ($s % 3 === 0) ? 'card' : 'cash',
                        'external_reference' => ($s % 3 === 0) ? 'POS-REF-' . (100000 + $s) : null,
                        'created_at' => $saleDate,
                        'updated_at' => $saleDate,
                    ]);
                }
            }

            // 15. Installment Contracts (14 agreements: settled, active & overdue arrears)
            $schemeVer = InstallmentSchemeVersion::where('interest_method', 'flat')->first()
                ?? InstallmentSchemeVersion::firstOrFail();
            $months = (int) ($schemeVer->installments ?: 12);
            $rate = (float) ($schemeVer->period_interest_rate ?: 1.5);

            for ($idx = 1; $idx <= 14; $idx++) {
                $agrDoc = sprintf('AGR-%d-%04d', $year, $idx);
                $saleDoc = sprintf('INV-%d-INST-%04d', $year, $idx);
                $cust = $customers[($idx - 1) % count($customers)];
                $brId = $cust->branch_id;
                $prod = $allProdArray[($idx + 2) % count($allProdArray)];

                $saleTotal = (float) ($prod->installment_price ?: $prod->cash_price);
                $deposit = round($saleTotal * 0.20, 2);
                $principal = round($saleTotal - $deposit, 2);
                $totalInterest = round($principal * (($rate / 100) * $months), 2);
                $contractTotal = round($principal + $totalInterest, 2);

                $saleDate = $now->copy()->subMonths(max(1, 8 - intdiv($idx, 2)))->startOfMonth()->addDays($idx);

                $sale = Sale::firstOrCreate(
                    ['document_number' => $saleDoc],
                    [
                        'reference' => (string) Str::uuid(),
                        'branch_id' => $brId,
                        'inventory_location_id' => $locByBranch[$brId]->id,
                        'customer_id' => $cust->id,
                        'created_by' => $admin->id,
                        'subtotal' => $saleTotal,
                        'discount_total' => 0.00,
                        'tax_total' => 0.00,
                        'total' => $saleTotal,
                        'status' => 'posted',
                        'created_at' => $saleDate,
                        'updated_at' => $saleDate,
                    ]
                );

                if ($sale->items()->count() === 0) {
                    $sale->items()->create([
                        'product_id' => $prod->id,
                        'quantity' => 1.000,
                        'unit_price' => $saleTotal,
                        'line_total' => $saleTotal,
                        'unit_cost' => $prod->cost_price,
                        'discount' => 0.00,
                        'tax' => 0.00,
                        'tax_rate' => 0.0000,
                        'pricing_snapshot' => json_encode(['gross' => (string) $saleTotal]),
                        'created_at' => $saleDate,
                        'updated_at' => $saleDate,
                    ]);
                    $sale->payments()->create([
                        'amount' => $deposit,
                        'method' => 'cash',
                        'created_at' => $saleDate,
                        'updated_at' => $saleDate,
                    ]);
                }

                $accStatus = ($idx <= 2) ? 'settled' : 'active';
                $account = InstallmentAccount::firstOrCreate(
                    ['document_number' => $agrDoc],
                    [
                        'reference' => (string) Str::uuid(),
                        'sale_id' => $sale->id,
                        'branch_id' => $brId,
                        'customer_id' => $cust->id,
                        'installment_scheme_version_id' => $schemeVer->id,
                        'terms' => [
                            'version' => 1,
                            'interest_method' => $schemeVer->interest_method,
                            'period_interest_rate' => (string) $schemeVer->period_interest_rate,
                            'installments' => $months,
                            'frequency' => $schemeVer->frequency,
                            'minimum_deposit_percent' => (string) $schemeVer->minimum_deposit_percent,
                        ],
                        'principal' => $principal,
                        'interest' => $totalInterest,
                        'deposit' => $deposit,
                        'status' => $accStatus,
                        'created_at' => $saleDate,
                        'updated_at' => $saleDate,
                    ]
                );

                $branchGuars = $guarByBranch[$brId] ?? $guarByBranch[$ho->id];
                DB::table('installment_account_guarantor')->insertOrIgnore([
                    ['installment_account_id' => $account->id, 'guarantor_id' => $branchGuars[0]->id],
                ]);

                if (! DB::table('receivable_ledger')->where('installment_account_id', $account->id)->where('type', 'origination')->exists()) {
                    DB::table('receivable_ledger')->insert([
                        'installment_account_id' => $account->id,
                        'debit' => $contractTotal,
                        'credit' => 0.00,
                        'type' => 'origination',
                        'created_at' => $saleDate,
                    ]);
                }

                if ($account->schedules()->count() === 0) {
                    $pPer = round($principal / $months, 2);
                    $iPer = round($totalInterest / $months, 2);

                    for ($m = 1; $m <= $months; $m++) {
                        $pAmt = ($m === $months) ? round($principal - $pPer * ($months - 1), 2) : $pPer;
                        $iAmt = ($m === $months) ? round($totalInterest - $iPer * ($months - 1), 2) : $iPer;
                        $instAmt = round($pAmt + $iAmt, 2);
                        $dueDate = $saleDate->copy()->addMonths($m);

                        $schedule = InstallmentSchedule::create([
                            'installment_account_id' => $account->id,
                            'number' => $m,
                            'due_date' => $dueDate->toDateString(),
                            'principal' => $pAmt,
                            'interest' => $iAmt,
                        ]);

                        $shouldPay = false;
                        if ($accStatus === 'settled') {
                            $shouldPay = true;
                        } elseif ($idx >= 12) {
                            // Overdue arrears showcase: only installment #1 paid
                            $shouldPay = ($m === 1);
                        } elseif ($dueDate->lt($now->copy()->subDays(2))) {
                            $shouldPay = true;
                        }

                        if ($shouldPay) {
                            $payDate = $dueDate->copy()->min($now->copy()->subHours(2));
                            $payment = InstallmentPayment::create([
                                'receipt' => (string) Str::uuid(),
                                'document_number' => sprintf('RCT-%d-%04d-%02d', $year, $idx, $m),
                                'installment_account_id' => $account->id,
                                'actor_id' => $collectorUser->id,
                                'amount' => $instAmt,
                                'method' => 'cash',
                                'created_at' => $payDate,
                            ]);
                            DB::table('payment_allocations')->insert([
                                'installment_payment_id' => $payment->id,
                                'installment_schedule_id' => $schedule->id,
                                'principal' => $pAmt,
                                'interest' => $iAmt,
                            ]);
                            DB::table('receivable_ledger')->insert([
                                'installment_account_id' => $account->id,
                                'installment_payment_id' => $payment->id,
                                'debit' => 0.00,
                                'credit' => $instAmt,
                                'type' => 'collection',
                                'created_at' => $payDate,
                            ]);
                        }
                    }
                }
            }

            // 16. Quotations & Pre-Orders
            for ($q = 1; $q <= 3; $q++) {
                $qDoc = sprintf('QUO-%d-%04d', $year, $q);
                $cust = $customers[$q - 1];
                $prod = $allProdArray[$q - 1];
                if (! DB::table('quotations')->where('document_number', $qDoc)->exists()) {
                    $qId = DB::table('quotations')->insertGetId([
                        'reference' => (string) Str::uuid(),
                        'document_number' => $qDoc,
                        'branch_id' => $cust->branch_id,
                        'customer_id' => $cust->id,
                        'created_by' => $admin->id,
                        'inventory_location_id' => $locByBranch[$cust->branch_id]->id,
                        'total' => $prod->cash_price,
                        'terms' => 'Valid for 14 days. Subject to showroom stock availability.',
                        'valid_until' => $now->copy()->addDays(14)->toDateString(),
                        'status' => 'issued',
                        'created_at' => $now->copy()->subDays($q),
                        'updated_at' => $now->copy()->subDays($q),
                    ]);
                    DB::table('quotation_items')->insert([
                        'quotation_id' => $qId,
                        'product_id' => $prod->id,
                        'quantity' => 1.000,
                        'unit_price' => $prod->cash_price,
                        'line_total' => $prod->cash_price,
                    ]);
                }
            }

            for ($po = 1; $po <= 2; $po++) {
                $pDoc = sprintf('PRE-%d-%04d', $year, $po);
                $cust = $customers[$po + 2];
                $prod = $products['DAM-SF-321'];
                if (! DB::table('pre_orders')->where('document_number', $pDoc)->exists()) {
                    $preId = DB::table('pre_orders')->insertGetId([
                        'reference' => (string) Str::uuid(),
                        'document_number' => $pDoc,
                        'branch_id' => $cust->branch_id,
                        'customer_id' => $cust->id,
                        'created_by' => $admin->id,
                        'inventory_location_id' => $locByBranch[$cust->branch_id]->id,
                        'total' => $prod->cash_price,
                        'terms' => 'Customer advance booking — Damro Living Room Sofa Suite.',
                        'expected_on' => $now->copy()->addDays(5)->toDateString(),
                        'status' => 'pending',
                        'created_at' => $now->copy()->subDays(2),
                        'updated_at' => $now->copy()->subDays(2),
                    ]);
                    DB::table('pre_order_items')->insert([
                        'pre_order_id' => $preId,
                        'product_id' => $prod->id,
                        'quantity' => 1.000,
                        'unit_price' => $prod->cash_price,
                        'line_total' => $prod->cash_price,
                    ]);
                }
            }

            // 17. Expenses & Cash Transfers
            $expFuel = ExpenseCategory::firstOrCreate(['name' => 'Vehicle Fuel & Tolls']);
            $expUtil = ExpenseCategory::firstOrCreate(['name' => 'Showroom Electricity & Utilities']);
            $expMaint = ExpenseCategory::firstOrCreate(['name' => 'Vehicle Maintenance & Repairs']);

            $expRows = [
                ['ref' => 'EXP-TG-1001', 'br' => $ho->id, 'cat' => $expFuel->id, 'veh' => $vehicles['SP-CAD-8924']->id, 'amt' => 16500, 'desc' => 'Diesel fill-up for SP-CAD-8924 Katuwana — Middeniya route', 'days' => 2],
                ['ref' => 'EXP-TG-1002', 'br' => $ho->id, 'cat' => $expUtil->id, 'veh' => null, 'amt' => 38400, 'desc' => 'CEB monthly electricity bill — T.G. Brothers Head Office Katuwana', 'days' => 5],
                ['ref' => 'EXP-TG-1003', 'br' => $embEl->id, 'cat' => $expUtil->id, 'veh' => null, 'amt' => 29800, 'desc' => 'Showroom electricity & fibre internet — Embilipitiya', 'days' => 4],
                ['ref' => 'EXP-TG-1004', 'br' => $midBr->id, 'cat' => $expMaint->id, 'veh' => $vehicles['SP-LG-3318']->id, 'amt' => 18200, 'desc' => 'Oil & filter service for SP-LG-3318', 'days' => 6],
            ];
            foreach ($expRows as $e) {
                DB::table('expenses')->insertOrIgnore([
                    'reference' => $e['ref'],
                    'branch_id' => $e['br'],
                    'expense_category_id' => $e['cat'],
                    'vehicle_id' => $e['veh'],
                    'created_by' => $admin->id,
                    'approved_by' => $admin->id,
                    'amount' => $e['amt'],
                    'method' => 'cash',
                    'expense_date' => $now->copy()->subDays($e['days'])->toDateString(),
                    'description' => $e['desc'],
                    'status' => 'approved',
                    'created_at' => $now->copy()->subDays($e['days']),
                    'updated_at' => $now->copy()->subDays($e['days']),
                ]);
            }

            DB::table('cash_transfers')->insertOrIgnore([
                [
                    'transfer_number' => 'TRF-TG-2026-001',
                    'type' => 'cashier_banking',
                    'branch_id' => $ho->id,
                    'source_type' => 'showroom_till',
                    'source_name' => 'Katuwana Till 01',
                    'trip_id' => null,
                    'trip_number' => null,
                    'destination_type' => 'bank_account',
                    'destination_bank_id' => $bankByBranch[$ho->id]->id,
                    'destination_name' => 'Bank of Ceylon — Katuwana',
                    'amount' => 150000.00,
                    'reference_number' => 'BOC-SLIP-88412',
                    'notes' => 'End-of-day showroom cash deposit',
                    'status' => 'approved',
                    'submitted_by' => $cashierKat->name,
                    'approved_by' => $admin->name,
                    'approved_at' => $now->copy()->subDays(1),
                    'created_at' => $now->copy()->subDays(1),
                    'updated_at' => $now->copy()->subDays(1),
                ],
                [
                    'transfer_number' => 'TRF-TG-2026-002',
                    'type' => 'rep_trip_cashier_handover',
                    'branch_id' => $ho->id,
                    'source_type' => 'sales_rep_trip',
                    'source_name' => 'Trip TRP-2026-1001 (SP-CAD-8924)',
                    'trip_id' => $trip->id,
                    'trip_number' => $trip->reference,
                    'destination_type' => 'showroom_cashier',
                    'destination_bank_id' => null,
                    'destination_name' => 'Katuwana Head Office Cashier',
                    'amount' => 68500.00,
                    'reference_number' => 'TCHV-2026-1001',
                    'notes' => 'Field collection handover awaiting cashier confirmation',
                    'status' => 'pending_approval',
                    'submitted_by' => $collectorUser->name,
                    'approved_by' => null,
                    'approved_at' => null,
                    'created_at' => $now->copy()->subHours(2),
                    'updated_at' => $now->copy()->subHours(2),
                ],
            ]);

            // 18. After-Sales: Warranties, Warranty Claims & Service Records
            $firstSaleItem = SaleItem::orderBy('id')->first();
            if ($firstSaleItem && ! DB::table('warranties')->where('serial_number', 'SN-SAM55-0001')->exists()) {
                $wId = DB::table('warranties')->insertGetId([
                    'document_number' => 'WAR-2026-0001',
                    'sale_item_id' => $firstSaleItem->id,
                    'serial_number' => 'SN-SAM55-0001',
                    'starts_on' => $now->copy()->subMonths(2)->toDateString(),
                    'ends_on' => $now->copy()->addMonths(22)->toDateString(),
                    'duration_months' => 24,
                    'coverage_type' => 'Full Manufacturer Warranty',
                    'covered_parts' => json_encode(['Panel', 'Mainboard', 'Power Supply', 'Remote']),
                    'terms' => '24-month T.G. Electronics & Manufacturer warranty from purchase date.',
                    'created_at' => $now->copy()->subMonths(2),
                    'updated_at' => $now->copy()->subMonths(2),
                ]);

                if (! DB::table('warranty_claims')->where('document_number', 'CLM-2026-0001')->exists()) {
                    $cId = DB::table('warranty_claims')->insertGetId([
                        'reference' => (string) Str::uuid(),
                        'document_number' => 'CLM-2026-0001',
                        'warranty_id' => $wId,
                        'created_by' => $admin->id,
                        'complaint' => 'HDMI Port 2 intermittent signal drop during playback.',
                        'defect_category' => 'Mainboard / I/O Port',
                        'intake_condition' => 'Clean casing, remote and power cable included.',
                        'accessories_received' => 'Smart Remote, AC Cord',
                        'assigned_technician' => 'Ruwan Pathirana (Service Technician)',
                        'service_location' => 'in_house_workshop',
                        'service_center_name' => 'T.G. Brothers Katuwana Workshop',
                        'estimated_completion_days' => 3,
                        'status' => 'inspecting',
                        'created_at' => $now->copy()->subDays(2),
                        'updated_at' => $now->copy()->subDay(),
                    ]);
                    DB::table('warranty_events')->insert([
                        'warranty_claim_id' => $cId,
                        'actor_id' => $admin->id,
                        'status' => 'inspecting',
                        'note' => 'Unit checked into Katuwana workshop bench.',
                        'created_at' => $now->copy()->subDay(),
                    ]);
                }
            }

            DB::table('service_records')->insertOrIgnore([
                'service_job_number' => 'SRV-2026-0001',
                'branch_id' => $ho->id,
                'warranty_claim_number' => 'CLM-2026-0001',
                'warranty_number' => 'WAR-2026-0001',
                'customer_id' => $customers[0]->id,
                'customer_name' => $customers[0]->name,
                'customer_phone' => $customers[0]->phone,
                'customer_nic' => $customers[0]->identity_number,
                'customer_address' => $customers[0]->address,
                'product_id' => $products['SAM-TV-55C700']->id,
                'product_name' => $products['SAM-TV-55C700']->name,
                'brand_name' => 'Samsung',
                'sku' => 'SAM-TV-55C700',
                'serial_number' => 'SN-SAM55-0001',
                'branch_name' => $ho->name,
                'service_type' => 'repair',
                'service_location' => 'in_house_workshop',
                'workshop_bay' => 'Katuwana Electronics Bay 1',
                'technician' => 'Ruwan Pathirana (Service Technician)',
                'technician_phone' => '076-4451120',
                'service_date' => $now->copy()->subDay()->toDateString(),
                'customer_reported_issue' => 'HDMI Port 2 signal flicker',
                'diagnostic_findings' => 'ESD protection diode replacement needed on HDMI input 2.',
                'action_taken' => 'Replaced ESD array IC and tested 4K 60Hz signal.',
                'parts_replaced' => json_encode([]),
                'labor_cost' => 2500.00,
                'parts_total_cost' => 0.00,
                'discount_amount' => 0.00,
                'net_total_cost' => 2500.00,
                'billing_type' => 'free_under_warranty',
                'payment_status' => 'settled',
                'status' => 'in_progress',
                'warranty_extended_months' => 0,
                'created_at' => $now->copy()->subDay(),
                'updated_at' => $now,
            ]);
        });
    }
}
