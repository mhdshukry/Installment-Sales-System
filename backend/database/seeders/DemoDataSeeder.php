<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Company;
use App\Models\Customer;
use App\Models\DeliveryRoute;
use App\Models\ExpenseCategory;
use App\Models\InstallmentScheme;
use App\Models\InventoryLocation;
use App\Models\Product;
use App\Models\Staff;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\Warehouse;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class DemoDataSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function () {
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

            // 4. Categories
            $catTv = Category::firstOrCreate(['name' => 'Smart TVs']);
            $catHap = Category::firstOrCreate(['name' => 'Home Appliances']);
            $catFur = Category::firstOrCreate(['name' => 'Furniture']);
            $catMob = Category::firstOrCreate(['name' => 'Smartphones & Audio']);

            // 5. Brands
            $brSam = Brand::firstOrCreate(['name' => 'Samsung']);
            $brLg = Brand::firstOrCreate(['name' => 'LG']);
            $brSng = Brand::firstOrCreate(['name' => 'Singer']);
            $brDam = Brand::firstOrCreate(['name' => 'Damro']);
            $brSny = Brand::firstOrCreate(['name' => 'Sony']);

            // 6. Products
            $p1 = Product::firstOrCreate(
                ['sku' => 'SAM-TV-55C700'],
                [
                    'name' => 'Samsung 55" Crystal 4K UHD Smart TV',
                    'barcode' => '8806091234567',
                    'category_id' => $catTv->id,
                    'brand_id' => $brSam->id,
                    'unit' => 'pcs',
                    'cost_price' => '165000.00',
                    'cash_price' => '198000.00',
                    'reorder_level' => 5,
                    'serial_tracked' => true,
                    'active' => true,
                ]
            );

            $p2 = Product::firstOrCreate(
                ['sku' => 'LG-REF-260L-INV'],
                [
                    'name' => 'LG Inverter Linear Refrigerator 260L',
                    'barcode' => '8801041987654',
                    'category_id' => $catHap->id,
                    'brand_id' => $brLg->id,
                    'unit' => 'pcs',
                    'cost_price' => '142000.00',
                    'cash_price' => '169500.00',
                    'reorder_level' => 4,
                    'serial_tracked' => true,
                    'active' => true,
                ]
            );

            // 7. Vehicles
            Vehicle::firstOrCreate(
                ['registration_number' => 'WP-CAD-8924'],
                [
                    'branch_id' => $cmb->id,
                    'make' => 'Isuzu',
                    'model' => 'NPR 71 Cargo Truck 14ft',
                    'chassis_number' => 'ISZ-NPR71-992314',
                    'insurance_expiry' => '2026-11-15',
                    'licence_expiry' => '2026-10-27',
                    'active' => true,
                ]
            );

            Vehicle::firstOrCreate(
                ['registration_number' => 'CP-NB-4412'],
                [
                    'branch_id' => $kdy->id,
                    'make' => 'Toyota',
                    'model' => 'Dyna 250 Medium Truck',
                    'chassis_number' => 'TOY-DYN250-104921',
                    'insurance_expiry' => '2026-10-25',
                    'licence_expiry' => '2026-12-30',
                    'active' => true,
                ]
            );

            // 8. Routes
            DeliveryRoute::firstOrCreate(
                ['code' => 'RT-CMB-01'],
                ['branch_id' => $cmb->id, 'name' => 'Colombo North — Gampaha Express', 'active' => true]
            );
            DeliveryRoute::firstOrCreate(
                ['code' => 'RT-KDY-01'],
                ['branch_id' => $kdy->id, 'name' => 'Kandy — Matale — Dambulla Corridor', 'active' => true]
            );

            // 9. Customers
            Customer::firstOrCreate(
                ['code' => 'CUST-00101'],
                [
                    'branch_id' => $cmb->id,
                    'name' => 'Kavinda Perera',
                    'identity_number' => '198921503418',
                    'phone' => '077 452 8910',
                    'email' => 'kavinda.perera@gmail.com',
                    'address' => 'No. 12/B, Flower Road, Colombo 07',
                    'sms_consent' => true,
                    'blocked' => false,
                    'active' => true,
                ]
            );

            // 10. Installment Schemes
            $admin = User::where('email', 'owner@example.com')->first();
            $adminId = $admin?->id ?? 1;

            $schemeFlat = InstallmentScheme::firstOrCreate(
                ['name' => 'Standard Flat 12 Months'],
                ['active' => true]
            );
            if ($schemeFlat->versions()->count() === 0) {
                $schemeFlat->versions()->create([
                    'version' => 1,
                    'interest_method' => 'flat',
                    'period_interest_rate' => '1.5000',
                    'installments' => 12,
                    'frequency' => 'monthly',
                    'minimum_deposit_percent' => '15.0000',
                    'created_by' => $adminId,
                ]);
            }

            $schemeZero = InstallmentScheme::firstOrCreate(
                ['name' => 'Zero-Interest 6 Months Promo'],
                ['active' => true]
            );
            if ($schemeZero->versions()->count() === 0) {
                $schemeZero->versions()->create([
                    'version' => 1,
                    'interest_method' => 'zero',
                    'period_interest_rate' => '0.0000',
                    'installments' => 6,
                    'frequency' => 'monthly',
                    'minimum_deposit_percent' => '25.0000',
                    'created_by' => $adminId,
                ]);
            }

            // 11. Expense Categories
            ExpenseCategory::firstOrCreate(['name' => 'Vehicle Fuel & Tolls']);
            ExpenseCategory::firstOrCreate(['name' => 'Vehicle Maintenance & Repairs']);
            ExpenseCategory::firstOrCreate(['name' => 'Warehouse Facility Overheads']);
            ExpenseCategory::firstOrCreate(['name' => 'Staff Travel & Road Allowances']);
        });
    }
}
