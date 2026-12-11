<?php
require __DIR__ . '/../vendor/autoload.php';
$app = require_once __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

use Illuminate\Support\Facades\Schema;

echo "product_serials columns: " . implode(', ', Schema::getColumnListing('product_serials')) . "\n";
echo "stock_balances columns: " . implode(', ', Schema::getColumnListing('stock_balances')) . "\n";
echo "installment_schedules columns: " . implode(', ', Schema::getColumnListing('installment_schedules')) . "\n";
echo "installment_accounts columns: " . implode(', ', Schema::getColumnListing('installment_accounts')) . "\n";
echo "tax_rates columns: " . implode(', ', Schema::getColumnListing('tax_rates')) . "\n";
