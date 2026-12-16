<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class ServiceRecordSeeder extends Seeder
{
    public function run(): void
    {
        $records = [
            [
                'service_job_number' => 'SRV-2026-0089',
                'warranty_claim_number' => 'CLM-2026-0042',
                'warranty_number' => 'WAR-2026-0082',
                'customer_id' => 1,
                'customer_name' => 'Fathima Rizna',
                'customer_phone' => '071 890 2341',
                'customer_nic' => '199554302144',
                'customer_address' => 'No. 88, Temple Road, Kandy',
                'product_id' => 2,
                'product_name' => 'LG Inverter Linear Refrigerator 260L',
                'brand_name' => 'LG',
                'sku' => 'LG-REF-260L-INV',
                'serial_number' => 'SN-LG-881920',
                'branch_name' => 'Kandy Central Branch',
                'service_type' => 'part_replacement',
                'service_location' => 'in_house_workshop',
                'workshop_bay' => 'Kandy Central In-House Workshop Bay 2',
                'technician' => 'Niroshan Perera (Lead Technician)',
                'technician_phone' => '077 341 8890',
                'service_date' => '2026-10-14',
                'completed_date' => '2026-10-15',
                'customer_reported_issue' => 'Excessive frost buildup in bottom freezer compartment with periodic ticking noise from rear sensor',
                'diagnostic_findings' => 'Defrost bi-metal thermostat sensor failure (open circuit); defrost heating element fully functional.',
                'action_taken' => 'Replaced defrost bi-metal thermostat sensor and recharged R600a refrigerant gas to 55g factory specification. Calibrated automatic defrost timer.',
                'resolution' => 'Replaced defrost bi-metal thermostat and recharged R600a refrigerant gas to 55g specification. Bench tested 24h at -18°C.',
                'parts_replaced' => json_encode([
                    [
                        'id' => 'P-1',
                        'part_name' => 'LG OEM Defrost Thermostat Sensor',
                        'part_code' => '6615JB2005H',
                        'quantity' => 1,
                        'unit_cost' => 4500,
                        'total_cost' => 4500,
                    ],
                    [
                        'id' => 'P-2',
                        'part_name' => 'R600a Refrigerant Gas Recharge 55g',
                        'part_code' => 'GAS-R600A-55G',
                        'quantity' => 1,
                        'unit_cost' => 2500,
                        'total_cost' => 2500,
                    ],
                ]),
                'labor_cost' => 3500.00,
                'parts_total_cost' => 7000.00,
                'discount_amount' => 0.00,
                'net_total_cost' => 10500.00,
                'billing_type' => 'free_under_warranty',
                'payment_status' => 'settled',
                'status' => 'completed',
                'warranty_extended_months' => 6,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'service_job_number' => 'SRV-2026-0090',
                'warranty_claim_number' => 'CLM-2026-0041',
                'warranty_number' => 'WAR-2026-0081',
                'customer_id' => 1,
                'customer_name' => 'Kavinda Perera',
                'customer_phone' => '077 452 8910',
                'customer_nic' => '198921503418',
                'customer_address' => 'No. 12/B, Flower Road, Colombo 07',
                'product_id' => 1,
                'product_name' => 'Samsung 55" Crystal 4K UHD Smart TV',
                'brand_name' => 'Samsung',
                'sku' => 'SAM-TV-55C700',
                'serial_number' => 'SN-SAM-994821',
                'branch_name' => 'Colombo Main Hub',
                'service_type' => 'repair',
                'service_location' => 'in_house_workshop',
                'workshop_bay' => 'Main Electronics Bay 1',
                'technician' => 'Sunil Shantha (Audio/Video Specialist)',
                'technician_phone' => '071 884 9912',
                'service_date' => '2026-10-18',
                'completed_date' => null,
                'customer_reported_issue' => 'Horizontal jitter line across lower third of display panel on cold boot',
                'diagnostic_findings' => 'Oxidized T-Con board ribbon cable contacts and cold solder joint on timing controller SMD capacitor C104.',
                'action_taken' => 'Cleaned gold fingers on twin FFC ribbon cables with deoxidizer solution and reflowed micro-soldering on SMD cap C104.',
                'resolution' => 'Signal transmission stabilized. Color bar sweep and 4K 60fps video test running for thermal burn-in inspection.',
                'parts_replaced' => json_encode([
                    [
                        'id' => 'P-3',
                        'part_name' => 'High-Speed T-Con FFC Ribbon Cable 68-pin Pair',
                        'part_code' => 'BN96-45924A',
                        'quantity' => 1,
                        'unit_cost' => 3800,
                        'total_cost' => 3800,
                    ],
                ]),
                'labor_cost' => 4500.00,
                'parts_total_cost' => 3800.00,
                'discount_amount' => 500.00,
                'net_total_cost' => 7800.00,
                'billing_type' => 'free_under_warranty',
                'payment_status' => 'settled',
                'status' => 'in_progress',
                'warranty_extended_months' => 3,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ];

        foreach ($records as $record) {
            DB::table('service_records')->updateOrInsert(
                ['service_job_number' => $record['service_job_number']],
                $record
            );
        }
    }
}

