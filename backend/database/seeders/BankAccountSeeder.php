<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class BankAccountSeeder extends Seeder
{
    public function run(): void
    {
        $accounts = [
            [
                'bank_name' => 'Commercial Bank of Ceylon PLC',
                'account_number' => '1000-8492-9901',
                'branch' => 'Kollupitiya Branch',
                'account_type' => 'current',
                'current_balance' => 14850000.00,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'bank_name' => 'Hatton National Bank (HNB)',
                'account_number' => '0340-1928-4412',
                'branch' => 'City Office',
                'account_type' => 'collection_escrow',
                'current_balance' => 6420000.00,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'bank_name' => 'Sampath Bank PLC',
                'account_number' => '0029-6000-1123',
                'branch' => 'Colombo Fort Corporate Branch',
                'account_type' => 'current',
                'current_balance' => 8950000.00,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ];

        foreach ($accounts as $acc) {
            DB::table('bank_accounts')->updateOrInsert(
                ['account_number' => $acc['account_number']],
                $acc
            );
        }
    }
}

