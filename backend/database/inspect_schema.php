<?php
require __DIR__ . '/../vendor/autoload.php';
$app = require_once __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

$tables = DB::select('SHOW TABLES');
echo "ALL MATCHING TABLES:\n";
foreach ($tables as $t) {
    $tableName = array_values((array)$t)[0];
    echo $tableName . "\n";
}
