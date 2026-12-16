<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\Supplier;
use Illuminate\Database\Seeder;

class SupplierSeeder extends Seeder
{
    public function run(): void
    {
        $cmb = Branch::where('code', 'CMB-01')->first() ?? Branch::first();
        $kdy = Branch::where('code', 'KDY-01')->first() ?? Branch::first();

        $suppliers = [
            [
                'code' => 'SUP-SAM-01',
                'name' => 'Samsung Electronics Sri Lanka (Pvt) Ltd',
                'branch_id' => $cmb->id,
                'phone' => '+94 11 555 1000',
                'email' => 'b2b.sl@samsung.com',
                'address' => 'World Trade Center, West Tower, Level 24, Colombo 01',
                'active' => true,
            ],
            [
                'code' => 'SUP-ABN-01',
                'name' => 'Abans PLC - Wholesale Division',
                'branch_id' => $cmb->id,
                'phone' => '+94 11 257 5888',
                'email' => 'wholesale@abans.lk',
                'address' => 'No. 498 Galle Road, Colombo 03',
                'active' => true,
            ],
            [
                'code' => 'SUP-SNG-01',
                'name' => 'Singer Sri Lanka PLC',
                'branch_id' => $cmb->id,
                'phone' => '+94 11 243 4444',
                'email' => 'b2b@singersl.com',
                'address' => 'No. 112 Havelock Road, Colombo 05',
                'active' => true,
            ],
            [
                'code' => 'SUP-DAM-01',
                'name' => 'Damro Furniture (Pvt) Ltd',
                'branch_id' => $cmb->id,
                'phone' => '+94 11 254 5555',
                'email' => 'corporate@damro.lk',
                'address' => 'No. 250 High Level Road, Nugegoda',
                'active' => true,
            ],
            [
                'code' => 'SUP-SNY-01',
                'name' => 'Sony Siedles (Pvt) Ltd',
                'branch_id' => $kdy->id,
                'phone' => '+94 81 222 3344',
                'email' => 'info@siedles.com',
                'address' => 'No. 45 Dalada Veediya, Kandy',
                'active' => true,
            ],
        ];

        foreach ($suppliers as $s) {
            Supplier::firstOrCreate(
                ['code' => $s['code']],
                $s
            );
        }
    }
}

