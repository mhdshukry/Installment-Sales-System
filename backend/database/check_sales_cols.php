<?php
require __DIR__ . '/../vendor/autoload.php';
$app = require_once __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

use Illuminate\Support\Facades\Schema;

echo "sales columns: " . implode(', ', Schema::getColumnListing('sales')) . "\n";
echo "sale_items columns: " . implode(', ', Schema::getColumnListing('sale_items')) . "\n";
