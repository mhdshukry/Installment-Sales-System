<?php

namespace Database\Seeders;

use App\Models\Promotion;
use App\Models\Product;
use App\Models\Category;
use App\Models\Branch;
use Illuminate\Database\Seeder;

class PromotionSeeder extends Seeder
{
    public function run(): void
    {
        $tv = Product::where('sku', 'SAM-TV-55C700')->first() ?? Product::first();
        $fridge = Product::where('sku', 'LG-REF-260L-INV')->skip(1)->first() ?? Product::find(2);
        $wardrobe = Product::where('sku', 'DAM-WD-4D-MIR')->first() ?? Product::find(4);
        $cooker = Product::where('sku', 'SNG-GC-2BSS')->first() ?? Product::find(8);
        $sonyTv = Product::where('sku', 'SNY-TV-50X75K')->first() ?? Product::find(14) ?? Product::first();
        $phone = Product::where('sku', 'SAM-SMA54-5G')->first() ?? Product::where('sku', 'APL-IP15-128-BLK')->first() ?? Product::find(18);
        $branch = Branch::first();

        // 1. Product Discount (Percentage)
        Promotion::updateOrCreate(
            ['code' => 'SAM-TV-15OFF'],
            [
                'name' => 'Samsung 55" 4K TV Seasonal 15% Discount',
                'type' => 'product_discount',
                'description' => 'Save 15% on Samsung 55" Crystal 4K UHD Smart TV across all branches.',
                'product_id' => $tv?->id,
                'category_id' => null,
                'branch_id' => null, // All Branches
                'min_quantity' => 1.000,
                'min_order_amount' => 0.00,
                'discount_percent' => 15.0000,
                'discount_amount' => 0.00,
                'customer_group' => 'all',
                'starts_on' => now()->subDays(5)->toDateString(),
                'ends_on' => now()->addMonths(3)->toDateString(),
                'active' => true,
            ]
        );

        // 2. Flat Amount Discount (Cash Reduction)
        Promotion::updateOrCreate(
            ['code' => 'LG-FLAT-10K'],
            [
                'name' => 'LG Refrigerator Flat Rs. 10,000 Cash Discount',
                'type' => 'flat_discount',
                'description' => 'Get an instant Flat LKR 10,000 deduction on purchase of LG Inverter Linear 260L Refrigerator.',
                'product_id' => $fridge?->id,
                'category_id' => null,
                'branch_id' => $branch?->id,
                'min_quantity' => 1.000,
                'min_order_amount' => 100000.00,
                'discount_percent' => 0.0000,
                'discount_amount' => 10000.00,
                'customer_group' => 'all',
                'starts_on' => now()->subDays(2)->toDateString(),
                'ends_on' => now()->addMonths(2)->toDateString(),
                'active' => true,
            ]
        );

        // 3. Free Issue (Complimentary Gift Item)
        Promotion::updateOrCreate(
            ['code' => 'FREE-COOKER-DEAL'],
            [
                'name' => 'Buy Damro Luxury Wardrobe — Get Singer 2-Burner Gas Cooker FREE Issue',
                'type' => 'free_issue',
                'description' => 'Purchase a Damro Luxury 4-Door Teak Wardrobe and receive 1 complimentary Singer 2-Burner Gas Cooker completely free.',
                'product_id' => $wardrobe?->id,
                'category_id' => null,
                'branch_id' => null, // All Branches
                'min_quantity' => 1.000,
                'min_order_amount' => 0.00,
                'discount_percent' => 0.0000,
                'discount_amount' => 0.00,
                'free_product_id' => $cooker?->id,
                'free_quantity' => 1.000,
                'customer_group' => 'all',
                'starts_on' => now()->toDateString(),
                'ends_on' => now()->addMonths(4)->toDateString(),
                'active' => true,
            ]
        );

        // 4. Buy X Get Y (BXGY Bundle Deal)
        Promotion::updateOrCreate(
            ['code' => 'SONY-BXGY-PHONE'],
            [
                'name' => 'Buy Sony Bravia 50" 4K TV — Get Galaxy S24 Ultra at 25% OFF',
                'type' => 'bxgy',
                'description' => 'Bundle offer: Purchase 1 Sony Bravia 50" Google TV and get an assigned Samsung Galaxy S24 Ultra 256GB at 25% discount.',
                'product_id' => $sonyTv?->id,
                'category_id' => null,
                'branch_id' => null,
                'min_quantity' => 1.000,
                'min_order_amount' => 0.00,
                'discount_percent' => 0.0000,
                'discount_amount' => 0.00,
                'buy_product_id' => $sonyTv?->id,
                'buy_quantity' => 1.000,
                'get_product_id' => $phone?->id,
                'get_quantity' => 1.000,
                'get_discount_percent' => 25.0000,
                'customer_group' => 'all',
                'starts_on' => now()->subDays(1)->toDateString(),
                'ends_on' => now()->addMonths(1)->toDateString(),
                'active' => true,
            ]
        );
    }
}

