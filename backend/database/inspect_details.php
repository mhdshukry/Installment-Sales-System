<?php
require __DIR__ . '/../vendor/autoload.php';
$app = require_once __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

use Illuminate\Support\Facades\DB;

echo "=== BRANCHES ===\n";
$branches = DB::table('branches')->get();
foreach ($branches as $b) {
    echo "ID: {$b->id}, Name: {$b->name}, Code: {$b->code}\n";
}

echo "\n=== WAREHOUSES ===\n";
$warehouses = DB::table('warehouses')->get();
foreach ($warehouses as $w) {
    echo "ID: {$w->id}, BranchID: {$w->branch_id}, Code: {$w->code}, Name: {$w->name}\n";
}

echo "\n=== INVENTORY LOCATIONS ===\n";
$locations = DB::table('inventory_locations')->get();
foreach ($locations as $l) {
    echo "ID: {$l->id}, BranchID: {$l->branch_id}, WH_ID: {$l->warehouse_id}, Name: {$l->name}, Type: {$l->type}\n";
}

echo "\n=== ROUTES ===\n";
$routes = DB::table('routes')->get();
foreach ($routes as $r) {
    echo "ID: {$r->id}, BranchID: {$r->branch_id}, Code: {$r->code}, Name: {$r->name}\n";
}

echo "\n=== CATEGORIES ===\n";
$categories = DB::table('categories')->get();
foreach ($categories as $c) {
    echo "ID: {$c->id}, Name: {$c->name}\n";
}

echo "\n=== BRANDS ===\n";
$brands = DB::table('brands')->get();
foreach ($brands as $br) {
    echo "ID: {$br->id}, Name: {$br->name}\n";
}

echo "\n=== PRODUCTS ===\n";
$products = DB::table('products')->get();
foreach ($products as $p) {
    echo "ID: {$p->id}, SKU: {$p->sku}, Name: {$p->name}, CashPrice: {$p->cash_price}\n";
}
