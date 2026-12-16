<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('expense_categories', function (Blueprint $table) {
            if (!Schema::hasColumn('expense_categories', 'code')) {
                $table->string('code', 50)->nullable()->unique()->after('name');
            }
            if (!Schema::hasColumn('expense_categories', 'gl_code')) {
                $table->string('gl_code', 50)->nullable()->after('code');
            }
            if (!Schema::hasColumn('expense_categories', 'monthly_budget_cap')) {
                $table->decimal('monthly_budget_cap', 18, 2)->default(0)->after('gl_code');
            }
            if (!Schema::hasColumn('expense_categories', 'description')) {
                $table->text('description')->nullable()->after('monthly_budget_cap');
            }
            if (!Schema::hasColumn('expense_categories', 'active')) {
                $table->boolean('active')->default(true)->after('description');
            }
        });

        Schema::table('expenses', function (Blueprint $table) {
            if (!Schema::hasColumn('expenses', 'payee')) {
                $table->string('payee', 255)->nullable()->after('amount');
            }
            if (!Schema::hasColumn('expenses', 'receipt_url')) {
                $table->string('receipt_url', 500)->nullable()->after('description');
            }
            if (!Schema::hasColumn('expenses', 'vehicle_id')) {
                $table->foreignId('vehicle_id')->nullable()->after('trip_id')->constrained('vehicles')->nullOnDelete();
            }
        });

        // Seed / backfill standard configurable categories with GL codes and budget caps
        $defaults = [
            'Vehicle Fuel & Tolls' => [
                'code' => 'EXP-FUEL',
                'gl_code' => '6100',
                'cap' => 150000.00,
                'desc' => 'Fuel, petrol, diesel, and expressway toll charges for fleet vehicles and transport.'
            ],
            'Vehicle Maintenance & Repairs' => [
                'code' => 'EXP-VEH-MAINT',
                'gl_code' => '6110',
                'cap' => 200000.00,
                'desc' => 'Scheduled lubrication, tire replacements, body maintenance, and mechanical repairs.'
            ],
            'Warehouse Facility Overheads' => [
                'code' => 'EXP-FACILITY',
                'gl_code' => '6200',
                'cap' => 180000.00,
                'desc' => 'Warehouse operational costs, warehouse electricity, security fees, and material handling upkeep.'
            ],
            'Staff Travel & Road Allowances' => [
                'code' => 'EXP-TRAVEL',
                'gl_code' => '6300',
                'cap' => 100000.00,
                'desc' => 'Field recovery agent meal allowances, transport per diem, and overnight route lodging.'
            ],
            'Showroom Electricity & Utilities' => [
                'code' => 'EXP-UTIL',
                'gl_code' => '6210',
                'cap' => 85000.00,
                'desc' => 'Branch showroom electricity, municipal water, high-speed fiber internet, and telephone bills.'
            ],
            'Stationery & Office Supplies' => [
                'code' => 'EXP-STAT',
                'gl_code' => '6400',
                'cap' => 45000.00,
                'desc' => 'Thermal POS roll printing, A4 paper, document binders, pens, and customer contract folders.'
            ],
            'Staff Welfare & Refreshments' => [
                'code' => 'EXP-WELFARE',
                'gl_code' => '6310',
                'cap' => 50000.00,
                'desc' => 'Branch tea, drinking water, staff refreshments, and team welfare disbursements.'
            ],
            'Legal & Professional Fees' => [
                'code' => 'EXP-LEGAL',
                'gl_code' => '6500',
                'cap' => 120000.00,
                'desc' => 'Legal retainer, installment debt recovery counsel, stamp duty, and external audit fees.'
            ],
            'Marketing & Promotional Campaigns' => [
                'code' => 'EXP-MKT',
                'gl_code' => '6600',
                'cap' => 150000.00,
                'desc' => 'Promotional leaflets, local banner displays, festive campaigns, and regional sponsorships.'
            ],
            'Petty Cash & Miscellaneous' => [
                'code' => 'EXP-MISC',
                'gl_code' => '6900',
                'cap' => 50000.00,
                'desc' => 'Sundry disbursements, courier charges, urgent hardware supplies, and emergency petty cash.'
            ],
        ];

        foreach ($defaults as $name => $meta) {
            $existing = DB::table('expense_categories')->where('name', $name)->first();
            if ($existing) {
                DB::table('expense_categories')->where('id', $existing->id)->update([
                    'code' => $existing->code ?: $meta['code'],
                    'gl_code' => $existing->gl_code ?: $meta['gl_code'],
                    'monthly_budget_cap' => $existing->monthly_budget_cap ?: $meta['cap'],
                    'description' => $existing->description ?: $meta['desc'],
                    'active' => true,
                    'updated_at' => now(),
                ]);
            } else {
                DB::table('expense_categories')->insert([
                    'name' => $name,
                    'code' => $meta['code'],
                    'gl_code' => $meta['gl_code'],
                    'monthly_budget_cap' => $meta['cap'],
                    'description' => $meta['desc'],
                    'active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('expenses', function (Blueprint $table) {
            if (Schema::hasColumn('expenses', 'vehicle_id')) {
                $table->dropForeign(['vehicle_id']);
                $table->dropColumn('vehicle_id');
            }
            if (Schema::hasColumn('expenses', 'receipt_url')) {
                $table->dropColumn('receipt_url');
            }
            if (Schema::hasColumn('expenses', 'payee')) {
                $table->dropColumn('payee');
            }
        });

        Schema::table('expense_categories', function (Blueprint $table) {
            $table->dropColumn(['code', 'gl_code', 'monthly_budget_cap', 'description', 'active']);
        });
    }
};
