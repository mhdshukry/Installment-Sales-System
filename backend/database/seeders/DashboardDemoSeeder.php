<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\Customer;
use App\Models\DeliveryRoute;
use App\Models\InstallmentAccount;
use App\Models\InstallmentPayment;
use App\Models\InstallmentSchedule;
use App\Models\InstallmentSchemeVersion;
use App\Models\InventoryLocation;
use App\Models\Product;
use App\Models\Sale;
use App\Models\Staff;
use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\Warehouse;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class DashboardDemoSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function () {
            $user = User::first();
            $cmbBranch = Branch::where('code', 'CMB-01')->first() ?? Branch::first();
            $kdyBranch = Branch::where('code', 'KDY-01')->first() ?? Branch::first();

            // 1. Staff
            $staffAshan = Staff::firstOrCreate(
                ['code' => 'STF-CMB-01'],
                [
                    'branch_id' => $cmbBranch->id,
                    'name' => 'Ashan Dilshan',
                    'designation' => 'Senior Collection Officer',
                    'phone' => '077 123 4567',
                    'active' => true,
                ]
            );

            $staffKamal = Staff::firstOrCreate(
                ['code' => 'STF-CMB-02'],
                [
                    'branch_id' => $cmbBranch->id,
                    'name' => 'Kamal Bandara',
                    'designation' => 'Lead Fleet Driver',
                    'phone' => '071 987 6543',
                    'active' => true,
                ]
            );

            $staffSuneth = Staff::firstOrCreate(
                ['code' => 'STF-KDY-01'],
                [
                    'branch_id' => $kdyBranch->id,
                    'name' => 'Suneth Silva',
                    'designation' => 'Field Sales Specialist',
                    'phone' => '076 555 1234',
                    'active' => true,
                ]
            );

            // 2. Extra customers
            $cust5 = Customer::firstOrCreate(
                ['code' => 'CUST-00105'],
                [
                    'branch_id' => $cmbBranch->id,
                    'name' => 'Priyantha Kumara',
                    'identity_number' => '198412309876',
                    'phone' => '077 334 5566',
                    'email' => 'priyantha.k@gmail.com',
                    'address' => 'No. 45/A, Kandy Road, Kadawatha',
                    'sms_consent' => true,
                    'active' => true,
                ]
            );

            $cust6 = Customer::firstOrCreate(
                ['code' => 'CUST-00106'],
                [
                    'branch_id' => $cmbBranch->id,
                    'name' => 'Dilani Jayasinghe',
                    'identity_number' => '199276543210',
                    'phone' => '071 445 6677',
                    'email' => 'dilani.j@yahoo.com',
                    'address' => 'No. 18, Station Road, Ragama',
                    'sms_consent' => true,
                    'active' => true,
                ]
            );

            $cust7 = Customer::firstOrCreate(
                ['code' => 'CUST-00107'],
                [
                    'branch_id' => $cmbBranch->id,
                    'name' => 'Ruwan Fernando',
                    'identity_number' => '197965432198',
                    'phone' => '072 889 9001',
                    'email' => 'ruwan.fernando@gmail.com',
                    'address' => 'No. 88, Negombo Road, Wattala',
                    'sms_consent' => true,
                    'active' => true,
                ]
            );

            $cust8 = Customer::firstOrCreate(
                ['code' => 'CUST-00108'],
                [
                    'branch_id' => $cmbBranch->id,
                    'name' => 'Chaminda Silva',
                    'identity_number' => '198644556677',
                    'phone' => '075 112 2334',
                    'email' => 'chaminda.silva@gmail.com',
                    'address' => 'No. 102, High Level Road, Nugegoda',
                    'sms_consent' => true,
                    'active' => true,
                ]
            );

            // 3. Vehicles & Routes
            $veh1 = Vehicle::where('registration_number', 'WP-CAD-8924')->first();
            $veh2 = Vehicle::where('registration_number', 'CP-NB-4412')->first();
            $route1 = DeliveryRoute::where('code', 'RT-CMB-01')->first();
            $route2 = DeliveryRoute::where('code', 'RT-KDY-01')->first();
            $wh1 = Warehouse::where('branch_id', $cmbBranch->id)->first();
            $wh2 = Warehouse::where('branch_id', $kdyBranch->id)->first() ?? $wh1;

            // Route stops
            if ($route1) {
                DB::table('route_stops')->insertOrIgnore([
                    ['route_id' => $route1->id, 'customer_id' => 1, 'sequence' => 1],
                    ['route_id' => $route1->id, 'customer_id' => $cust5->id, 'sequence' => 2],
                    ['route_id' => $route1->id, 'customer_id' => $cust6->id, 'sequence' => 3],
                    ['route_id' => $route1->id, 'customer_id' => $cust7->id, 'sequence' => 4],
                ]);
            }

            // 4. Trips
            if ($veh1 && $route1 && $wh1) {
                $trip1 = Trip::firstOrCreate(
                    ['reference' => 'TRP-REF-2026-1001'],
                    [
                        'branch_id' => $cmbBranch->id,
                        'vehicle_id' => $veh1->id,
                        'warehouse_id' => $wh1->id,
                        'route_id' => $route1->id,
                        'created_by' => $user->id,
                        'scheduled_date' => Carbon::now()->toDateString(),
                        'status' => 'in_progress',
                        'opening_mileage' => 78420,
                        'started_at' => Carbon::now()->subHours(2),
                    ]
                );
                DB::table('trip_staff')->insertOrIgnore([
                    ['trip_id' => $trip1->id, 'user_id' => $user->id],
                ]);
            }

            if ($veh2 && $route2 && $wh2) {
                Trip::firstOrCreate(
                    ['reference' => 'TRP-REF-2026-1002'],
                    [
                        'branch_id' => $kdyBranch->id,
                        'vehicle_id' => $veh2->id,
                        'warehouse_id' => $wh2->id,
                        'route_id' => $route2->id,
                        'created_by' => $user->id,
                        'scheduled_date' => Carbon::now()->toDateString(),
                        'status' => 'loading',
                        'opening_mileage' => 42150,
                        'started_at' => null,
                    ]
                );
            }

            // 5. Products & Schemes
            $schemeVer1 = InstallmentSchemeVersion::where('id', 1)->first();
            $schemeVer2 = InstallmentSchemeVersion::where('id', 2)->first() ?? $schemeVer1;
            $locWarehouse = InventoryLocation::where('warehouse_id', $wh1->id)->first() ?? InventoryLocation::first();
            $tvProduct = Product::where('sku', 'SAM-TV-55C700')->first();
            $fridgeProduct = Product::where('sku', 'LG-REF-260L-INV')->first();

            // 6. Installment Sales & Accounts Setup
            $customerList = [1, 2, 3, 4, $cust5->id, $cust6->id, $cust7->id, $cust8->id];
            
            // Check if installment accounts already exist
            if (InstallmentAccount::count() === 0) {
                $today = Carbon::now();

                foreach ($customerList as $idx => $custId) {
                    $docYear = $today->year;
                    $saleNum = sprintf('INV-%d-INST-%04d', $docYear, $idx + 1);
                    $totalAmount = ($idx % 2 === 0) ? 215000.00 : 185000.00;
                    $depositAmount = ($idx % 2 === 0) ? 32250.00 : 27750.00;
                    $financedPrincipal = $totalAmount - $depositAmount;
                    $interestRate = 0.18; // 18% total interest
                    $totalInterest = round($financedPrincipal * $interestRate, 2);
                    $contractTotal = $financedPrincipal + $totalInterest;
                    $months = 12;
                    $monthlyInstallment = round($contractTotal / $months, 2);
                    $saleDate = Carbon::now()->subMonths($idx + 1)->startOfMonth()->addDays(5);

                    // Create Sale
                    $sale = Sale::create([
                        'reference' => (string) Str::uuid(),
                        'document_number' => $saleNum,
                        'branch_id' => $cmbBranch->id,
                        'inventory_location_id' => $locWarehouse->id,
                        'customer_id' => $custId,
                        'created_by' => $user->id,
                        'subtotal' => $totalAmount,
                        'discount_total' => 0.00,
                        'tax_total' => 0.00,
                        'total' => $totalAmount,
                        'status' => 'posted',
                        'created_at' => $saleDate,
                        'updated_at' => $saleDate,
                    ]);

                    // Add Sale Item
                    $sale->items()->create([
                        'product_id' => ($idx % 2 === 0) ? ($tvProduct->id ?? 1) : ($fridgeProduct->id ?? 2),
                        'quantity' => 1.000,
                        'unit_price' => $totalAmount,
                        'line_total' => $totalAmount,
                        'unit_cost' => ($idx % 2 === 0) ? 165000.00 : 142000.00,
                        'discount' => 0.00,
                        'tax' => 0.00,
                        'tax_rate' => 0.0000,
                        'pricing_snapshot' => json_encode(['gross' => (string) $totalAmount]),
                        'created_at' => $saleDate,
                        'updated_at' => $saleDate,
                    ]);

                    // Add Deposit Payment
                    $sale->payments()->create([
                        'amount' => $depositAmount,
                        'method' => 'cash',
                        'created_at' => $saleDate,
                        'updated_at' => $saleDate,
                    ]);

                    // Create Installment Account
                    $accountStatus = ($idx === 6) ? 'settled' : 'active';
                    $account = InstallmentAccount::create([
                        'reference' => (string) Str::uuid(),
                        'document_number' => sprintf('AGR-%d-%04d', $docYear, $idx + 1),
                        'sale_id' => $sale->id,
                        'branch_id' => $cmbBranch->id,
                        'customer_id' => $custId,
                        'installment_scheme_version_id' => $schemeVer1 ? $schemeVer1->id : 1,
                        'terms' => [
                            'version' => 1,
                            'interest_method' => 'flat',
                            'period_interest_rate' => '1.5000',
                            'installments' => $months,
                            'frequency' => 'monthly',
                            'minimum_deposit_percent' => '15.0000',
                        ],
                        'principal' => $financedPrincipal,
                        'interest' => $totalInterest,
                        'deposit' => $depositAmount,
                        'status' => $accountStatus,
                        'created_at' => $saleDate,
                        'updated_at' => $saleDate,
                    ]);

                    // Ledger origination entry
                    DB::table('receivable_ledger')->insert([
                        'installment_account_id' => $account->id,
                        'debit' => $contractTotal,
                        'credit' => '0.00',
                        'type' => 'origination',
                        'created_at' => $saleDate,
                    ]);

                    // Generate Schedules
                    $principalPerMonth = round($financedPrincipal / $months, 2);
                    $interestPerMonth = round($totalInterest / $months, 2);

                    for ($m = 1; $m <= $months; $m++) {
                        if ($m === $months) {
                            $principalPerMonth = round($financedPrincipal - $principalPerMonth * ($months - 1), 2);
                            $interestPerMonth = round($totalInterest - $interestPerMonth * ($months - 1), 2);
                        }
                        $monthlyInstallment = round($principalPerMonth + $interestPerMonth, 2);
                        $dueDate = (clone $saleDate)->addMonths($m)->format('Y-m-d');
                        
                        $schedule = InstallmentSchedule::create([
                            'installment_account_id' => $account->id,
                            'number' => $m,
                            'due_date' => $dueDate,
                            'principal' => $principalPerMonth,
                            'interest' => $interestPerMonth,
                        ]);

                        // Determine if paid or partially paid or overdue
                        $dueDateObj = Carbon::parse($dueDate);
                        
                        // If settled account: pay all
                        if ($accountStatus === 'settled') {
                            $payDate = $dueDateObj->copy()->subDays(2);
                            $payment = InstallmentPayment::create([
                                'receipt' => (string) Str::uuid(),
                                'document_number' => sprintf('RCT-%d-%04d-%02d', $docYear, $idx + 1, $m),
                                'installment_account_id' => $account->id,
                                'actor_id' => $user->id,
                                'amount' => $monthlyInstallment,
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
                                'debit' => '0.00',
                                'credit' => $monthlyInstallment,
                                'type' => 'collection',
                                'created_at' => $payDate,
                            ]);
                        } elseif ($dueDateObj->lt(Carbon::now()->subDays(15))) {
                            // Old installment: paid
                            $payDate = $dueDateObj->copy()->addDays(1);
                            $payment = InstallmentPayment::create([
                                'receipt' => (string) Str::uuid(),
                                'document_number' => sprintf('RCT-%d-%04d-%02d', $docYear, $idx + 1, $m),
                                'installment_account_id' => $account->id,
                                'actor_id' => $user->id,
                                'amount' => $monthlyInstallment,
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
                                'debit' => '0.00',
                                'credit' => $monthlyInstallment,
                                'type' => 'collection',
                                'created_at' => $payDate,
                            ]);
                        } elseif ($idx === 0 && $m === 2) {
                            // Today's collection: payment collected today!
                            $payDate = Carbon::now();
                            $payment = InstallmentPayment::create([
                                'receipt' => (string) Str::uuid(),
                                'document_number' => sprintf('RCT-%d-TODAY-01', $docYear),
                                'installment_account_id' => $account->id,
                                'actor_id' => $user->id,
                                'amount' => $monthlyInstallment,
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
                                'debit' => '0.00',
                                'credit' => $monthlyInstallment,
                                'type' => 'collection',
                                'created_at' => $payDate,
                            ]);
                        }
                        // Other schedules past due become overdue (arrears) naturally!
                        // Other schedules in the future become upcoming!
                    }
                }

                // Add another collection payment today to make Today's Collections substantial (e.g. 185,000 + 45,000)
                $firstAcc = InstallmentAccount::where('status', 'active')->first();
                if ($firstAcc) {
                    $sched = $firstAcc->schedules()->where('number', 3)->first();
                    if ($sched) {
                        $payToday = InstallmentPayment::create([
                            'receipt' => (string) Str::uuid(),
                            'document_number' => sprintf('RCT-%d-TODAY-02', Carbon::now()->year),
                            'installment_account_id' => $firstAcc->id,
                            'actor_id' => $user->id,
                            'amount' => 15000.00,
                            'method' => 'cash',
                            'created_at' => Carbon::now(),
                        ]);
                        DB::table('payment_allocations')->insert([
                            'installment_payment_id' => $payToday->id,
                            'installment_schedule_id' => $sched->id,
                            'principal' => 12000.00,
                            'interest' => 3000.00,
                        ]);
                        DB::table('receivable_ledger')->insert([
                            'installment_account_id' => $firstAcc->id,
                            'installment_payment_id' => $payToday->id,
                            'debit' => '0.00',
                            'credit' => 15000.00,
                            'type' => 'collection',
                            'created_at' => Carbon::now(),
                        ]);
                    }
                }
            }
        });
    }
}
