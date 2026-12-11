<?php
require __DIR__ . '/../vendor/autoload.php';
$app = require_once __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

use Illuminate\Support\Facades\DB;

$col = DB::select("SHOW COLUMNS FROM product_serials LIKE 'status'");
print_r($col);

$accCol = DB::select("SHOW COLUMNS FROM installment_accounts LIKE 'status'");
print_r($accCol);
