<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Company;
use App\Models\Customer;
use App\Models\DeliveryRoute;
use App\Models\ExpenseCategory;
use App\Models\Guarantor;
use App\Models\InstallmentAccount;
use App\Models\InstallmentPayment;
use App\Models\InstallmentSchedule;
use App\Models\InstallmentScheme;
use App\Models\InstallmentSchemeVersion;
use App\Models\InventoryLocation;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\Sale;
use App\Models\Staff;
use App\Models\Supplier;
use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\Warehouse;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ProductionDemoDataSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function () {
            echo "Starting Production Demo Data Seeder...\n";
            $userAdmin = User::first();

            // 1. Company
            $company = Company::firstOrCreate(
                ['name' => 'Installment365 Distribution & Retail Solutions Ltd.'],
                [
                    'registration_number' => 'PV-00298412',
                    'currency' => 'LKR',
                    'timezone' => 'Asia/Colombo',
                    'address' => 'No. 452 Galle Road, Colombo 03, Sri Lanka',
                    'phone' => '+94 11 234 5678',
                ]
            );

            // 2. Branches
            $cmb = Branch::firstOrCreate(
                ['code' => 'CMB-01'],
                ['company_id' => $company->id, 'name' => 'Colombo Main Hub', 'address' => 'No. 452 Galle Road, Colombo 03', 'phone' => '+94 11 234 5678', 'active' => true]
            );
            $kdy = Branch::firstOrCreate(
                ['code' => 'KDY-01'],
                ['company_id' => $company->id, 'name' => 'Kandy Central Branch', 'address' => 'No. 88 Peradeniya Road, Kandy', 'phone' => '+94 81 223 4567', 'active' => true]
            );
            $gal = Branch::firstOrCreate(
                ['code' => 'GAL-01'],
                ['company_id' => $company->id, 'name' => 'Galle Southern Hub', 'address' => 'No. 112 Main Street, Galle Fort', 'phone' => '+94 91 224 8900', 'active' => true]
            );

            // 3. Warehouses
            $whCmb = Warehouse::firstOrCreate(
                ['code' => 'WH-CMB-01'],
                ['branch_id' => $cmb->id, 'name' => 'Colombo Central Distribution Warehouse', 'address' => 'No. 500 Baseline Road, Colombo 09', 'active' => true]
            );
            $whKdy = Warehouse::firstOrCreate(
                ['code' => 'WH-KDY-01'],
                ['branch_id' => $kdy->id, 'name' => 'Kandy Transit Hub Warehouse', 'address' => 'No. 88 Peradeniya Road, Kandy', 'active' => true]
            );
            $whGal = Warehouse::firstOrCreate(
                ['code' => 'WH-GAL-01'],
                ['branch_id' => $gal->id, 'name' => 'Galle Coastal Logistics Warehouse', 'address' => 'No. 112 Main Street, Galle Fort', 'active' => true]
            );

            // 4. Vehicles
            $veh1 = Vehicle::firstOrCreate(
                ['registration_number' => 'WP-CAD-8924'],
                [
                    'branch_id' => $cmb->id,
                    'make' => 'Isuzu',
                    'model' => 'NPR 71 Cargo Truck 14ft',
                    'chassis_number' => 'ISZ-NPR71-992314',
                    'insurance_expiry' => '2027-11-15',
                    'licence_expiry' => '2027-10-27',
                    'active' => true,
                ]
            );
            $veh2 = Vehicle::firstOrCreate(
                ['registration_number' => 'CP-NB-4412'],
                [
                    'branch_id' => $kdy->id,
                    'make' => 'Toyota',
                    'model' => 'Dyna 250 Medium Truck',
                    'chassis_number' => 'TOY-DYN250-104921',
                    'insurance_expiry' => '2027-10-25',
                    'licence_expiry' => '2027-12-30',
                    'active' => true,
                ]
            );

            // 5. Inventory Locations
            $locCmbMain = InventoryLocation::firstOrCreate(
                ['warehouse_id' => $whCmb->id, 'name' => 'Colombo Central Storage Bay A'],
                ['branch_id' => $cmb->id, 'type' => 'warehouse']
            );
            $locCmbFloor = InventoryLocation::firstOrCreate(
                ['warehouse_id' => $whCmb->id, 'name' => 'Colombo Showroom Sales Floor'],
                ['branch_id' => $cmb->id, 'type' => 'warehouse']
            );
            $locKdyMain = InventoryLocation::firstOrCreate(
                ['warehouse_id' => $whKdy->id, 'name' => 'Kandy Transit Storage Bay B'],
                ['branch_id' => $kdy->id, 'type' => 'warehouse']
            );
            $locKdyFloor = InventoryLocation::firstOrCreate(
                ['warehouse_id' => $whKdy->id, 'name' => 'Kandy Showroom Sales Floor'],
                ['branch_id' => $kdy->id, 'type' => 'warehouse']
            );
            $locVehTransit = InventoryLocation::firstOrCreate(
                ['vehicle_id' => $veh1->id, 'name' => 'Van Consignment WP-CAD-8924'],
                ['branch_id' => $cmb->id, 'type' => 'vehicle']
            );
            $locQuarantine = InventoryLocation::firstOrCreate(
                ['warehouse_id' => $whCmb->id, 'name' => 'Central RMA Quarantine Bay'],
                ['branch_id' => $cmb->id, 'type' => 'warehouse']
            );

            // 6. Categories & Brands
            $catTv = Category::firstOrCreate(['name' => 'Smart TVs']);
            $catApp = Category::firstOrCreate(['name' => 'Home Appliances']);
            $catFur = Category::firstOrCreate(['name' => 'Furniture']);
            $catMob = Category::firstOrCreate(['name' => 'Smartphones & Audio']);

            $brSam = Brand::firstOrCreate(['name' => 'Samsung']);
            $brLg = Brand::firstOrCreate(['name' => 'LG']);
            $brSng = Brand::firstOrCreate(['name' => 'Singer']);
            $brDam = Brand::firstOrCreate(['name' => 'Damro']);
            $brSny = Brand::firstOrCreate(['name' => 'Sony']);
            $brApl = Brand::firstOrCreate(['name' => 'Apple']);

            // 7. Full Product Catalog (12 core items)
            $productDefs = [
                ['sku' => 'SAM-TV-55C700', 'barcode' => '8806091234567', 'name' => 'Samsung 55" Crystal 4K UHD Smart TV', 'cat' => $catTv->id, 'brand' => $brSam->id, 'cost' => 165000, 'cash' => 198000, 'serial' => true],
                ['sku' => 'LG-REF-260L-INV', 'barcode' => '8801041987654', 'name' => 'LG Inverter Linear Refrigerator 260L', 'cat' => $catApp->id, 'brand' => $brLg->id, 'cost' => 142000, 'cash' => 169500, 'serial' => true],
                ['sku' => 'SNG-WM-FL80', 'barcode' => '4792019384756', 'name' => 'Singer Front Load Washing Machine 8kg', 'cat' => $catApp->id, 'brand' => $brSng->id, 'cost' => 115000, 'cash' => 138000, 'serial' => true],
                ['sku' => 'SNY-TV-50X75K', 'barcode' => '4791028374699', 'name' => 'Sony Bravia 50" 4K Google TV', 'cat' => $catTv->id, 'brand' => $brSny->id, 'cost' => 175000, 'cash' => 215000, 'serial' => true],
                ['sku' => 'DAM-WD-4D-MIR', 'barcode' => '4796018294711', 'name' => 'Damro Luxury Teak 4-Door Wardrobe with Mirror', 'cat' => $catFur->id, 'brand' => $brDam->id, 'cost' => 82000, 'cash' => 105000, 'serial' => false],
                ['sku' => 'ABN-AC-INV-12K', 'barcode' => '4791028374652', 'name' => 'Abans Inverter Split Air Conditioner 12000 BTU', 'cat' => $catApp->id, 'brand' => $brLg->id, 'cost' => 158000, 'cash' => 189000, 'serial' => true],
                ['sku' => 'APL-IP15-128-BLK', 'barcode' => '195949012345', 'name' => 'Apple iPhone 15 128GB Midnight Black', 'cat' => $catMob->id, 'brand' => $brApl->id, 'cost' => 245000, 'cash' => 285000, 'serial' => true],
                ['sku' => 'SAM-SMA54-5G', 'barcode' => '8806094827162', 'name' => 'Samsung Galaxy A54 5G 8GB/256GB Awesome Violet', 'cat' => $catMob->id, 'brand' => $brSam->id, 'cost' => 98000, 'cash' => 119000, 'serial' => true],
                ['sku' => 'DAM-CH-EXEC-01', 'barcode' => '4796018294999', 'name' => 'Damro Ergonomic High-Back Executive Leather Chair', 'cat' => $catFur->id, 'brand' => $brDam->id, 'cost' => 24000, 'cash' => 32500, 'serial' => false],
                ['sku' => 'SNG-GST-4B-OVN', 'barcode' => '4792019389999', 'name' => 'Singer 4-Burner Stainless Gas Cooker with Oven', 'cat' => $catApp->id, 'brand' => $brSng->id, 'cost' => 72000, 'cash' => 89000, 'serial' => true],
                ['sku' => 'SNY-HT-S40R', 'barcode' => '4791028379988', 'name' => 'Sony Real 5.1ch Dolby Digital Soundbar Home Theater', 'cat' => $catMob->id, 'brand' => $brSny->id, 'cost' => 78000, 'cash' => 95000, 'serial' => true],
                ['sku' => 'LG-TV-43UR750', 'barcode' => '8801041989911', 'name' => 'LG 43" 4K Smart UHD WebOS AI TV', 'cat' => $catTv->id, 'brand' => $brLg->id, 'cost' => 102000, 'cash' => 125000, 'serial' => true],
            ];

            $products = [];
            foreach ($productDefs as $p) {
                $products[$p['sku']] = Product::firstOrCreate(
                    ['sku' => $p['sku']],
                    [
                        'barcode' => $p['barcode'],
                        'name' => $p['name'],
                        'category_id' => $p['cat'],
                        'brand_id' => $p['brand'],
                        'unit' => 'pcs',
                        'cost_price' => $p['cost'],
                        'cash_price' => $p['cash'],
                        'reorder_level' => 3,
                        'serial_tracked' => $p['serial'],
                        'active' => true,
                    ]
                );
            }

            // 8. Suppliers
            $supSam = Supplier::firstOrCreate(['code' => 'SUP-SAM-01'], ['name' => 'Samsung Electronics Sri Lanka (Pvt) Ltd', 'branch_id' => $cmb->id, 'phone' => '+94 11 555 1000', 'email' => 'b2b.sl@samsung.com', 'address' => 'WTC, Level 24, Colombo 01', 'active' => true]);
            $supSng = Supplier::firstOrCreate(['code' => 'SUP-SNG-01'], ['name' => 'Singer Sri Lanka PLC', 'branch_id' => $cmb->id, 'phone' => '+94 11 243 4444', 'email' => 'b2b@singersl.com', 'address' => 'No. 112 Havelock Road, Colombo 05', 'active' => true]);
            $supDam = Supplier::firstOrCreate(['code' => 'SUP-DAM-01'], ['name' => 'Damro Furniture (Pvt) Ltd', 'branch_id' => $cmb->id, 'phone' => '+94 11 254 5555', 'email' => 'corporate@damro.lk', 'address' => 'No. 250 High Level Road, Nugegoda', 'active' => true]);
            $supAbn = Supplier::firstOrCreate(['code' => 'SUP-ABN-01'], ['name' => 'Abans Wholesale Distribution', 'branch_id' => $cmb->id, 'phone' => '+94 11 257 5888', 'email' => 'wholesale@abans.lk', 'address' => 'No. 498 Galle Road, Colombo 03', 'active' => true]);

            // 9. Bank Accounts
            DB::table('bank_accounts')->updateOrInsert(
                ['account_number' => '1000-8492-9901'],
                ['bank_name' => 'Commercial Bank of Ceylon PLC', 'branch' => 'Kollupitiya Branch', 'account_type' => 'current', 'current_balance' => 14850000.00, 'created_at' => now(), 'updated_at' => now()]
            );
            DB::table('bank_accounts')->updateOrInsert(
                ['account_number' => '0340-1928-4412'],
                ['bank_name' => 'Hatton National Bank (HNB)', 'branch' => 'City Office', 'account_type' => 'collection_escrow', 'current_balance' => 6420000.00, 'created_at' => now(), 'updated_at' => now()]
            );

            // 10. Staff Directory
            $staffList = [
                ['code' => 'STF-CMB-01', 'name' => 'Ashan Dilshan', 'desig' => 'Senior Cashier & Till Supervisor', 'phone' => '077 123 4567', 'branch' => $cmb->id],
                ['code' => 'STF-CMB-02', 'name' => 'Niluka Fernando', 'desig' => 'Counter Sales Cashier', 'phone' => '071 987 6543', 'branch' => $cmb->id],
                ['code' => 'STF-CMB-03', 'name' => 'Nuwan Pradeep', 'desig' => 'Branch Manager', 'phone' => '076 555 1234', 'branch' => $cmb->id],
                ['code' => 'STF-CMB-04', 'name' => 'Prasanna Wickrama', 'desig' => 'Senior Field Recovery Officer', 'phone' => '072 333 4444', 'branch' => $cmb->id],
                ['code' => 'STF-CMB-05', 'name' => 'Chaminda Bandara', 'desig' => 'Warehouse Logistics Officer', 'phone' => '077 888 9999', 'branch' => $cmb->id],
                ['code' => 'STF-KDY-01', 'name' => 'Suneth Silva', 'desig' => 'Kandy Branch Supervisor', 'phone' => '075 444 7777', 'branch' => $kdy->id],
            ];
            $staff = [];
            foreach ($staffList as $s) {
                $staff[$s['code']] = Staff::firstOrCreate(
                    ['code' => $s['code']],
                    ['name' => $s['name'], 'branch_id' => $s['branch'], 'designation' => $s['desig'], 'phone' => $s['phone'], 'active' => true]
                );
            }

            // 11. Delivery Routes & Stops
            $route1 = DeliveryRoute::firstOrCreate(
                ['code' => 'RT-CMB-01'],
                ['branch_id' => $cmb->id, 'name' => 'Colombo North — Gampaha Corridor', 'active' => true]
            );
            $route2 = DeliveryRoute::firstOrCreate(
                ['code' => 'RT-KDY-01'],
                ['branch_id' => $kdy->id, 'name' => 'Kandy — Matale — Dambulla Corridor', 'active' => true]
            );

            // 12. Customers (15 realistic Sri Lankan customers)
            $custDefs = [
                ['code' => 'CUST-00101', 'nic' => '198921503418', 'name' => 'Kavinda Perera', 'phone' => '077 452 8910', 'addr' => 'No. 12/B, Flower Road, Colombo 07', 'b' => $cmb->id],
                ['code' => 'CUST-00102', 'nic' => '199554302144', 'name' => 'Fathima Rizna', 'phone' => '071 890 2341', 'addr' => 'No. 88, Temple Road, Kandy', 'b' => $kdy->id],
                ['code' => 'CUST-00103', 'nic' => '198219401293', 'name' => 'Sunil Shantha', 'phone' => '076 234 5678', 'addr' => 'No. 204, Galle Road, Moratuwa', 'b' => $cmb->id],
                ['code' => 'CUST-00104', 'nic' => '199878204910', 'name' => 'Anura Kumara Jayawardena', 'phone' => '075 998 1234', 'addr' => 'No. 15, Station Road, Matara', 'b' => $gal->id],
                ['code' => 'CUST-00105', 'nic' => '198412309876', 'name' => 'Priyantha Kumara', 'phone' => '077 334 5566', 'addr' => 'No. 45/A, Kandy Road, Kadawatha', 'b' => $cmb->id],
                ['code' => 'CUST-00106', 'nic' => '199276543210', 'name' => 'Dilani Jayasinghe', 'phone' => '071 445 6677', 'addr' => 'No. 18, Station Road, Ragama', 'b' => $cmb->id],
                ['code' => 'CUST-00107', 'nic' => '197965432198', 'name' => 'Ruwan Fernando', 'phone' => '072 889 9001', 'addr' => 'No. 88, Negombo Road, Wattala', 'b' => $cmb->id],
                ['code' => 'CUST-00108', 'nic' => '198644556677', 'name' => 'Chaminda Silva', 'phone' => '075 112 2334', 'addr' => 'No. 102, High Level Road, Nugegoda', 'b' => $cmb->id],
                ['code' => 'CUST-00109', 'nic' => '199012345678', 'name' => 'Nimali Senanayake', 'phone' => '077 778 8990', 'addr' => 'No. 54, Ward Place, Colombo 07', 'b' => $cmb->id],
                ['code' => 'CUST-00110', 'nic' => '198356789012', 'name' => 'Bandula Gunawardena', 'phone' => '071 223 3445', 'addr' => 'No. 76, Main Street, Gampaha', 'b' => $cmb->id],
                ['code' => 'CUST-00111', 'nic' => '199345678901', 'name' => 'Sanjaya Liyanage', 'phone' => '076 112 3344', 'addr' => 'No. 29, Raja Veediya, Kandy', 'b' => $kdy->id],
                ['code' => 'CUST-00112', 'nic' => '198765432109', 'name' => 'Thushari Wickramasinghe', 'phone' => '072 667 8899', 'addr' => 'No. 14, Katugastota Road, Kandy', 'b' => $kdy->id],
                ['code' => 'CUST-00113', 'nic' => '199123456780', 'name' => 'Asela Jayakody', 'phone' => '078 990 1122', 'addr' => 'No. 95, Matara Road, Galle', 'b' => $gal->id],
                ['code' => 'CUST-00114', 'nic' => '198534567891', 'name' => 'Nirosha Dissanayake', 'phone' => '070 334 5566', 'addr' => 'No. 40, Wakwella Road, Galle', 'b' => $gal->id],
                ['code' => 'CUST-00115', 'nic' => '199456789012', 'name' => 'Lalith Rathnayake', 'phone' => '077 556 6778', 'addr' => 'No. 118, Horana Road, Panadura', 'b' => $cmb->id],
            ];

            $customers = [];
            foreach ($custDefs as $c) {
                $customers[] = Customer::firstOrCreate(
                    ['identity_number' => $c['nic']],
                    [
                        'code' => $c['code'],
                        'branch_id' => $c['b'],
                        'name' => $c['name'],
                        'phone' => $c['phone'],
                        'email' => strtolower(str_replace(' ', '.', $c['name'])) . '@gmail.com',
                        'address' => $c['addr'],
                        'sms_consent' => true,
                        'active' => true,
                    ]
                );
            }

            // 13. Guarantors (10 realistic guarantors)
            $guarDefs = [
                ['name' => 'Mohamed Farook', 'nic' => '197510203040', 'phone' => '077 912 3456'],
                ['name' => 'Gamini Wijesinghe', 'nic' => '196812345678', 'phone' => '071 823 4567'],
                ['name' => 'Saman Jayatilleke', 'nic' => '198123456789', 'phone' => '076 734 5678'],
                ['name' => 'Chandana Abeyrathne', 'nic' => '197934567890', 'phone' => '072 645 6789'],
                ['name' => 'Upul Dharmadasa', 'nic' => '198345678901', 'phone' => '075 556 7890'],
                ['name' => 'Sarath Weerakkody', 'nic' => '197256789012', 'phone' => '070 467 8901'],
                ['name' => 'Nalaka Ranasinghe', 'nic' => '198067890123', 'phone' => '078 378 9012'],
                ['name' => 'Sunil Rajapakse', 'nic' => '197778901234', 'phone' => '077 289 0123'],
                ['name' => 'Anura Gunasekara', 'nic' => '198489012345', 'phone' => '071 190 1234'],
                ['name' => 'Rohan Senaviratne', 'nic' => '197690123456', 'phone' => '076 001 2345'],
            ];
            $guarantors = [];
            foreach ($guarDefs as $g) {
                $guarantors[] = Guarantor::firstOrCreate(
                    ['identity_number' => $g['nic']],
                    ['name' => $g['name'], 'branch_id' => $cmb->id, 'phone' => $g['phone'], 'active' => true]
                );
            }

            // 14. Stock Balances & Movements
            foreach ($products as $sku => $prod) {
                // Central Warehouse Stock
                $qtyMain = in_array($sku, ['DAM-WD-4D-MIR', 'DAM-CH-EXEC-01']) ? 15 : 25;
                DB::table('stock_balances')->updateOrInsert(
                    ['inventory_location_id' => $locCmbMain->id, 'product_id' => $prod->id],
                    [
                        'quantity' => $qtyMain,
                        'reserved' => 2,
                        'quarantined' => 0,
                        'average_cost' => $prod->cost_price,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]
                );
                DB::table('stock_movements')->insert([
                    'reference' => (string) Str::uuid(),
                    'operation_id' => (string) Str::uuid(),
                    'inventory_location_id' => $locCmbMain->id,
                    'product_id' => $prod->id,
                    'actor_id' => $userAdmin->id,
                    'quantity' => $qtyMain,
                    'type' => 'inward',
                    'reason' => 'Initial opening stock receipt',
                    'unit_cost' => $prod->cost_price,
                    'created_at' => now()->subDays(30),
                ]);

                // Showroom Floor Stock
                $qtyFloor = in_array($sku, ['APL-IP15-128-BLK', 'SAM-SMA54-5G']) ? 8 : 4;
                DB::table('stock_balances')->updateOrInsert(
                    ['inventory_location_id' => $locCmbFloor->id, 'product_id' => $prod->id],
                    [
                        'quantity' => $qtyFloor,
                        'reserved' => 0,
                        'quarantined' => 0,
                        'average_cost' => $prod->cost_price,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]
                );
                DB::table('stock_movements')->insert([
                    'reference' => (string) Str::uuid(),
                    'operation_id' => (string) Str::uuid(),
                    'inventory_location_id' => $locCmbFloor->id,
                    'product_id' => $prod->id,
                    'actor_id' => $userAdmin->id,
                    'quantity' => $qtyFloor,
                    'type' => 'inward',
                    'reason' => 'Showroom display floor allocation',
                    'unit_cost' => $prod->cost_price,
                    'created_at' => now()->subDays(25),
                ]);

                // Kandy Warehouse Stock
                DB::table('stock_balances')->updateOrInsert(
                    ['inventory_location_id' => $locKdyMain->id, 'product_id' => $prod->id],
                    [
                        'quantity' => 10,
                        'reserved' => 1,
                        'quarantined' => 0,
                        'average_cost' => $prod->cost_price,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]
                );
                DB::table('stock_movements')->insert([
                    'reference' => (string) Str::uuid(),
                    'operation_id' => (string) Str::uuid(),
                    'inventory_location_id' => $locKdyMain->id,
                    'product_id' => $prod->id,
                    'actor_id' => $userAdmin->id,
                    'quantity' => 10,
                    'type' => 'inward',
                    'reason' => 'Transit stock transfer to Kandy depot',
                    'unit_cost' => $prod->cost_price,
                    'created_at' => now()->subDays(20),
                ]);
            }

            // 15. Purchase Orders (Procurement)
            $userAdmin = User::first();
            $poSamsung = Purchase::firstOrCreate(
                ['document_number' => 'PO-2026-00101'],
                [
                    'reference' => (string) Str::uuid(),
                    'branch_id' => $cmb->id,
                    'supplier_id' => $supSam->id,
                    'warehouse_id' => $whCmb->id,
                    'created_by' => $userAdmin->id,
                    'approved_by' => $userAdmin->id,
                    'total' => 3300000.00,
                    'supplier_invoice' => 'INV-SAM-98214',
                    'status' => 'received',
                    'is_draft' => false,
                    'revision' => 1,
                    'notes' => 'Batch shipment of UHD Smart TVs and Galaxy smartphones.',
                    'expected_on' => now()->subDays(15)->toDateString(),
                    'created_at' => now()->subDays(18),
                    'updated_at' => now()->subDays(15),
                ]
            );
            if ($poSamsung->items()->count() === 0) {
                $tv = $products['SAM-TV-55C700'];
                $poSamsung->items()->create([
                    'product_id' => $tv->id,
                    'quantity' => 20,
                    'unit_cost' => 165000.00,
                    'line_total' => 3300000.00,
                ]);
            }

            // 16. Cash Register Shifts (10 closed shifts + 1 active today)
            $cashierUser = User::where('email', 'cashier.cmb@installment365.com')->first() ?? $userAdmin;
            $cashier2User = User::where('email', 'cashier2.cmb@installment365.com')->first() ?? $userAdmin;

            for ($d = 10; $d >= 1; $d--) {
                $shiftDate = Carbon::now()->subDays($d);
                $shiftNum = sprintf('SFT-%s-%02d', $shiftDate->format('Ymd'), 1);
                $openingFloat = 10000.00;
                $cashSalesTotal = 95000.00 + ($d * 8500);
                $instDeposits = 35000.00 + ($d * 5000);
                $expPaid = 3500.00;
                $expectedCash = $openingFloat + $cashSalesTotal + $instDeposits - $expPaid;
                $actualCash = $expectedCash; // Clean drawer match

                DB::table('cash_shifts')->updateOrInsert(
                    ['shift_number' => $shiftNum],
                    [
                        'branch_id' => $cmb->id,
                        'terminal' => 'Counter Terminal 01',
                        'opened_by' => $cashierUser->id,
                        'closed_by' => $cashierUser->id,
                        'opening_float' => $openingFloat,
                        'cash_sales' => $cashSalesTotal,
                        'installment_deposits' => $instDeposits,
                        'expected_cash' => $expectedCash,
                        'actual_cash' => $actualCash,
                        'variance' => 0.00,
                        'status' => 'closed',
                        'opened_at' => $shiftDate->copy()->setTime(8, 30, 0),
                        'closed_at' => $shiftDate->copy()->setTime(18, 0, 0),
                        'closing_notes' => 'Evening reconciliation completed. Cash dropped to office safe.',
                        'created_at' => $shiftDate->copy()->setTime(8, 30, 0),
                        'updated_at' => $shiftDate->copy()->setTime(18, 0, 0),
                    ]
                );
            }

            // Today's Active Shift
            $todayShiftNum = sprintf('SFT-%s-ACTIVE', Carbon::now()->format('Ymd'));
            DB::table('cash_shifts')->updateOrInsert(
                ['shift_number' => $todayShiftNum],
                [
                    'branch_id' => $cmb->id,
                    'terminal' => 'Counter Terminal 01',
                    'opened_by' => $userAdmin->id,
                    'closed_by' => null,
                    'opening_float' => 10000.00,
                    'cash_sales' => 125000.00,
                    'installment_deposits' => 45000.00,
                    'expected_cash' => 180000.00,
                    'actual_cash' => 180000.00,
                    'variance' => 0.00,
                    'status' => 'open',
                    'opened_at' => Carbon::now()->setTime(8, 30, 0),
                    'closed_at' => null,
                    'closing_notes' => null,
                    'created_at' => Carbon::now()->setTime(8, 30, 0),
                    'updated_at' => Carbon::now(),
                ]
            );

            // 17. 30 Direct Cash Sales (Spread across past 25 days)
            $directSalesCount = Sale::where('document_number', 'like', 'INV-%-CASH-%')->count();
            if ($directSalesCount < 30) {
                $allProdArray = array_values($products);
                for ($s = 1; $s <= 30; $s++) {
                    $saleDate = Carbon::now()->subDays(28 - ($s % 25))->setTime(9 + ($s % 8), 15, 0);
                    $docNum = sprintf('INV-2026-CASH-%04d', $s);
                    $chosenProd = $allProdArray[$s % count($allProdArray)];
                    $cust = $customers[$s % count($customers)];
                    $total = $chosenProd->cash_price;

                    $sale = Sale::firstOrCreate(
                        ['document_number' => $docNum],
                        [
                            'reference' => (string) Str::uuid(),
                            'branch_id' => ($s % 4 === 0) ? $kdy->id : $cmb->id,
                            'inventory_location_id' => ($s % 4 === 0) ? $locKdyFloor->id : $locCmbFloor->id,
                            'customer_id' => $cust->id,
                            'created_by' => $cashierUser->id,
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
                            'product_id' => $chosenProd->id,
                            'quantity' => 1.000,
                            'unit_price' => $total,
                            'line_total' => $total,
                            'unit_cost' => $chosenProd->cost_price,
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
                            'external_reference' => ($s % 3 === 0) ? 'TXN-HNB-' . rand(100000, 999999) : null,
                            'created_at' => $saleDate,
                            'updated_at' => $saleDate,
                        ]);
                    }
                }
            }

            // 18. 20 Installment Sales, Agreements & Payment Schedules
            $schemeVer1 = InstallmentSchemeVersion::where('id', 1)->first();
            $schemeVer2 = InstallmentSchemeVersion::where('id', 2)->first() ?? $schemeVer1;

            for ($idx = 1; $idx <= 20; $idx++) {
                $docYear = Carbon::now()->year;
                $agrDocNum = sprintf('AGR-%d-%04d', $docYear, $idx);
                $saleDocNum = sprintf('INV-%d-INST-%04d', $docYear, $idx);
                $cust = $customers[($idx - 1) % count($customers)];
                $chosenProd = array_values($products)[$idx % count($products)];

                $saleTotal = $chosenProd->cash_price;
                $depositPercent = 0.20; // 20% downpayment
                $depositAmount = round($saleTotal * $depositPercent, 2);
                $financedPrincipal = round($saleTotal - $depositAmount, 2);
                $interestRate = 0.18; // 18% flat
                $totalInterest = round($financedPrincipal * $interestRate, 2);
                $contractTotal = $financedPrincipal + $totalInterest;
                $months = 12;
                $monthlyInstallment = round($contractTotal / $months, 2);

                // Sale date staggered from 9 months ago to 1 week ago
                $saleDate = Carbon::now()->subMonths(10 - intdiv($idx, 2))->startOfMonth()->addDays($idx * 2);

                // Create or find Sale
                $sale = Sale::firstOrCreate(
                    ['document_number' => $saleDocNum],
                    [
                        'reference' => (string) Str::uuid(),
                        'branch_id' => ($idx % 5 === 0) ? $kdy->id : $cmb->id,
                        'inventory_location_id' => ($idx % 5 === 0) ? $locKdyFloor->id : $locCmbFloor->id,
                        'customer_id' => $cust->id,
                        'created_by' => $userAdmin->id,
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
                        'product_id' => $chosenProd->id,
                        'quantity' => 1.000,
                        'unit_price' => $saleTotal,
                        'line_total' => $saleTotal,
                        'unit_cost' => $chosenProd->cost_price,
                        'discount' => 0.00,
                        'tax' => 0.00,
                        'tax_rate' => 0.0000,
                        'pricing_snapshot' => json_encode(['gross' => (string) $saleTotal]),
                        'created_at' => $saleDate,
                        'updated_at' => $saleDate,
                    ]);
                    $sale->payments()->create([
                        'amount' => $depositAmount,
                        'method' => 'cash',
                        'created_at' => $saleDate,
                        'updated_at' => $saleDate,
                    ]);
                }

                // Account Status: settled (idx 1-3), active (idx 4-17), defaulted/arrears (idx 18-20)
                $accStatus = ($idx <= 3) ? 'settled' : (($idx >= 18) ? 'active' : 'active');

                $account = InstallmentAccount::firstOrCreate(
                    ['document_number' => $agrDocNum],
                    [
                        'reference' => (string) Str::uuid(),
                        'sale_id' => $sale->id,
                        'branch_id' => $sale->branch_id,
                        'customer_id' => $cust->id,
                        'installment_scheme_version_id' => $schemeVer1 ? $schemeVer1->id : 1,
                        'terms' => [
                            'version' => 1,
                            'interest_method' => 'flat',
                            'period_interest_rate' => '1.5000',
                            'installments' => $months,
                            'frequency' => 'monthly',
                            'minimum_deposit_percent' => '20.0000',
                        ],
                        'principal' => $financedPrincipal,
                        'interest' => $totalInterest,
                        'deposit' => $depositAmount,
                        'status' => $accStatus,
                        'created_at' => $saleDate,
                        'updated_at' => $saleDate,
                    ]
                );

                // Attach 2 Guarantors
                $g1 = $guarantors[($idx * 2) % count($guarantors)];
                $g2 = $guarantors[($idx * 2 + 1) % count($guarantors)];
                DB::table('installment_account_guarantor')->insertOrIgnore([
                    ['installment_account_id' => $account->id, 'guarantor_id' => $g1->id],
                    ['installment_account_id' => $account->id, 'guarantor_id' => $g2->id],
                ]);

                // Ledger Origination Debit
                DB::table('receivable_ledger')->insertOrIgnore([
                    'installment_account_id' => $account->id,
                    'debit' => $contractTotal,
                    'credit' => 0.00,
                    'type' => 'origination',
                    'created_at' => $saleDate,
                ]);

                // Schedules & Repayment History
                if ($account->schedules()->count() === 0) {
                    $principalPerMonth = round($financedPrincipal / $months, 2);
                    $interestPerMonth = round($totalInterest / $months, 2);

                    for ($m = 1; $m <= $months; $m++) {
                        if ($m === $months) {
                            $principalPerMonth = round($financedPrincipal - $principalPerMonth * ($months - 1), 2);
                            $interestPerMonth = round($totalInterest - $interestPerMonth * ($months - 1), 2);
                        }
                        $mInstallment = round($principalPerMonth + $interestPerMonth, 2);
                        $dueDate = (clone $saleDate)->addMonths($m)->format('Y-m-d');
                        $dueDateObj = Carbon::parse($dueDate);

                        $schedule = InstallmentSchedule::create([
                            'installment_account_id' => $account->id,
                            'number' => $m,
                            'due_date' => $dueDate,
                            'principal' => $principalPerMonth,
                            'interest' => $interestPerMonth,
                        ]);

                        // Determine payment condition
                        $shouldPay = false;
                        if ($accStatus === 'settled') {
                            $shouldPay = true; // All paid
                        } elseif ($idx >= 18) {
                            // Arrears accounts: only paid first 1-2 installments, rest past due!
                            $shouldPay = ($m <= 1);
                        } elseif ($dueDateObj->lt(Carbon::now()->subDays(5))) {
                            // Standard active accounts: paid past installments
                            $shouldPay = ($m <= 5);
                        }

                        if ($shouldPay) {
                            $payDate = $dueDateObj->copy()->subDays(rand(0, 3));
                            $payment = InstallmentPayment::create([
                                'receipt' => (string) Str::uuid(),
                                'document_number' => sprintf('RCT-%d-%04d-%02d', $docYear, $idx, $m),
                                'installment_account_id' => $account->id,
                                'actor_id' => $userAdmin->id,
                                'amount' => $mInstallment,
                                'method' => 'cash',
                                'created_at' => $payDate,
                            ]);
                            DB::table('payment_allocations')->insert([
                                'installment_payment_id' => $payment->id,
                                'installment_schedule_id' => $schedule->id,
                                'principal' => $principalPerMonth,
                                'interest' => $interestPerMonth,
                            ]);
                            DB::table('receivable_ledger')->insert([
                                'installment_account_id' => $account->id,
                                'installment_payment_id' => $payment->id,
                                'debit' => 0.00,
                                'credit' => $mInstallment,
                                'type' => 'collection',
                                'created_at' => $payDate,
                            ]);
                        }
                    }
                }
            }

            // 19. Operational Expenses
            $expCatFuel = ExpenseCategory::firstOrCreate(['name' => 'Vehicle Fuel & Tolls']);
            $expCatFac = ExpenseCategory::firstOrCreate(['name' => 'Warehouse Facility Overheads']);
            $expCatTrav = ExpenseCategory::firstOrCreate(['name' => 'Staff Travel & Road Allowances']);
            $expCatUtil = ExpenseCategory::firstOrCreate(['name' => 'Showroom Electricity & Utilities']);

            $expDefs = [
                ['cat' => $expCatFuel->id, 'amount' => 14500.00, 'desc' => 'Diesel refuel for delivery truck WP-CAD-8924', 'days' => 2],
                ['cat' => $expCatUtil->id, 'amount' => 48500.00, 'desc' => 'Monthly electricity bill for Colombo Main Hub showroom', 'days' => 5],
                ['cat' => $expCatTrav->id, 'amount' => 6500.00, 'desc' => 'Road food and expressway toll allowance for recovery officer', 'days' => 3],
                ['cat' => $expCatFac->id, 'amount' => 22000.00, 'desc' => 'Warehouse pallet shrink wrap and packing tape bulk pack', 'days' => 8],
                ['cat' => $expCatFuel->id, 'amount' => 12800.00, 'desc' => 'Diesel refuel for Kandy delivery vehicle CP-NB-4412', 'days' => 6],
                ['cat' => $expCatUtil->id, 'amount' => 18900.00, 'desc' => 'Dialog corporate fibre internet monthly subscription', 'days' => 12],
            ];
            foreach ($expDefs as $i => $e) {
                DB::table('expenses')->insertOrIgnore([
                    'reference' => 'EXP-2026-' . (1000 + $i),
                    'branch_id' => $cmb->id,
                    'expense_category_id' => $e['cat'],
                    'created_by' => $userAdmin->id,
                    'approved_by' => $userAdmin->id,
                    'amount' => $e['amount'],
                    'method' => 'cash',
                    'expense_date' => Carbon::now()->subDays($e['days'])->toDateString(),
                    'description' => $e['desc'],
                    'status' => 'approved',
                    'created_at' => Carbon::now()->subDays($e['days']),
                    'updated_at' => Carbon::now()->subDays($e['days']),
                ]);
            }

            // 20. Staff Wallet Entries
            $officerAshan = $staff['STF-CMB-01'];
            $wReq1 = DB::table('staff_wallet_requests')->insertGetId([
                'staff_id' => $officerAshan->id,
                'created_by' => $userAdmin->id,
                'approved_by' => $userAdmin->id,
                'type' => 'advance',
                'amount' => 35000.00,
                'reason' => 'Daily road collection float allocation',
                'status' => 'approved',
                'created_at' => Carbon::now()->subDays(3),
                'updated_at' => Carbon::now()->subDays(3),
            ]);
            DB::table('staff_wallet_entries')->insertOrIgnore([
                ['staff_wallet_request_id' => $wReq1, 'staff_id' => $officerAshan->id, 'credit' => 35000.00, 'debit' => 0.00, 'created_at' => Carbon::now()->subDays(3)],
                ['staff_wallet_request_id' => $wReq1, 'staff_id' => $officerAshan->id, 'credit' => 0.00, 'debit' => 15000.00, 'created_at' => Carbon::now()->subDays(1)],
            ]);

            // 21. Delivery Trip for Vehicle
            $trip = Trip::firstOrCreate(
                ['reference' => 'TRP-2026-1001'],
                [
                    'branch_id' => $cmb->id,
                    'vehicle_id' => $veh1->id,
                    'warehouse_id' => $whCmb->id,
                    'route_id' => $route1->id,
                    'created_by' => $userAdmin->id,
                    'scheduled_date' => Carbon::now()->toDateString(),
                    'status' => 'in_progress',
                    'opening_mileage' => 78420,
                    'started_at' => Carbon::now()->subHours(3),
                ]
            );
            DB::table('trip_staff')->insertOrIgnore([
                ['trip_id' => $trip->id, 'user_id' => $userAdmin->id],
            ]);

            echo "Production Demo Data Seeder finished successfully!\n";
        });
    }
}
