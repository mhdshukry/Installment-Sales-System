<?php
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$tables = DB::select('SHOW TABLES');
$key = 'Tables_in_' . config('database.connections.mysql.database');

echo "=== MYSQL DATABASE TABLES & ROW COUNTS ===\n";
$totalTables = 0;
foreach ($tables as $t) {
    $tableName = $t->$key;
    try {
        $count = DB::table($tableName)->count();
        printf("%-35s : %6d rows\n", $tableName, $count);
        $totalTables++;
    } catch (\Throwable $e) {
        printf("%-35s : ERROR (%s)\n", $tableName, $e->getMessage());
    }
}
echo "Total Tables: $totalTables\n";
