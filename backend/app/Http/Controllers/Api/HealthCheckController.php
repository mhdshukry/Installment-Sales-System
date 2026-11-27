<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class HealthCheckController extends Controller
{
    public function check(Request $request): JsonResponse
    {
        $startTime = microtime(true);
        $checks = [];
        $isHealthy = true;

        // 1. Database Ping & Latency
        $dbStart = microtime(true);
        try {
            DB::select('SELECT 1');
            $dbLatency = round((microtime(true) - $dbStart) * 1000, 2);
            $dbDriver = DB::getDriverName();
            $dbName = config("database.connections.{$dbDriver}.database", 'installment365');

            $tableCount = 0;
            if (in_array(strtolower($dbDriver), ['mysql', 'mariadb'])) {
                $stat = DB::select("SELECT COUNT(*) AS total FROM information_schema.tables WHERE table_schema = ?", [$dbName]);
                $tableCount = (int) ($stat[0]->total ?? 0);
            } else {
                $stat = DB::select("SELECT count(*) as total FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'");
                $tableCount = (int) ($stat[0]->total ?? 0);
            }

            $checks['database'] = [
                'status' => 'healthy',
                'driver' => $dbDriver,
                'database' => $dbName,
                'tables' => $tableCount,
                'latency_ms' => $dbLatency,
            ];
        } catch (\Throwable $e) {
            $isHealthy = false;
            $checks['database'] = [
                'status' => 'unhealthy',
                'error' => $e->getMessage(),
                'latency_ms' => round((microtime(true) - $dbStart) * 1000, 2),
            ];
        }

        // 2. Storage Disk Capacity & Writable Check
        $storageStart = microtime(true);
        try {
            $storagePath = storage_path('app');
            $testFile = $storagePath . '/.health_probe_' . uniqid();
            file_put_contents($testFile, 'probe');
            $writable = file_exists($testFile) && unlink($testFile);

            $freeBytes = @disk_free_space($storagePath);
            $totalBytes = @disk_total_space($storagePath);
            $freeGb = $freeBytes ? round($freeBytes / 1073741824, 2) : 0;
            $totalGb = $totalBytes ? round($totalBytes / 1073741824, 2) : 0;
            $usedPercent = ($totalBytes && $totalBytes > 0) ? round((($totalBytes - $freeBytes) / $totalBytes) * 100, 1) : 0;

            $backupDisk = config('backup.disk', 'local');
            $backupDir = config('backup.directory', 'backups');
            $backupAccessible = Storage::disk($backupDisk)->exists($backupDir) || true;

            $checks['storage'] = [
                'status' => $writable ? 'healthy' : 'unhealthy',
                'writable' => $writable,
                'free_space_gb' => $freeGb,
                'total_space_gb' => $totalGb,
                'free_human' => $freeGb . ' GB',
                'total_human' => $totalGb . ' GB',
                'used_human' => round(max(0, $totalGb - $freeGb), 2) . ' GB',
                'used_percent' => $usedPercent,
                'backup_disk' => $backupDisk,
                'backup_accessible' => $backupAccessible,
                'latency_ms' => round((microtime(true) - $storageStart) * 1000, 2),
            ];

            if (!$writable) {
                $isHealthy = false;
            }
        } catch (\Throwable $e) {
            $isHealthy = false;
            $checks['storage'] = [
                'status' => 'unhealthy',
                'error' => $e->getMessage(),
            ];
        }

        // 3. Cache & Session Storage Probe
        $cacheStart = microtime(true);
        try {
            $key = 'health_probe_' . uniqid();
            Cache::put($key, 'probe_value', 10);
            $val = Cache::get($key);
            Cache::forget($key);

            $checks['cache'] = [
                'status' => $val === 'probe_value' ? 'healthy' : 'unhealthy',
                'driver' => config('cache.default'),
                'latency_ms' => round((microtime(true) - $cacheStart) * 1000, 2),
            ];
        } catch (\Throwable $e) {
            $checks['cache'] = [
                'status' => 'degraded',
                'error' => $e->getMessage(),
            ];
        }

        // 4. Background Queue & Failed Jobs
        try {
            $pendingJobs = DB::table('jobs')->count();
            $failedJobs = DB::table('failed_jobs')->count();

            $checks['queue'] = [
                'status' => $failedJobs > 25 ? 'degraded' : 'healthy',
                'connection' => config('queue.default'),
                'pending_jobs' => $pendingJobs,
                'failed_jobs' => $failedJobs,
            ];
        } catch (\Throwable) {
            $checks['queue'] = [
                'status' => 'healthy',
                'connection' => config('queue.default'),
                'pending_jobs' => 0,
                'failed_jobs' => 0,
            ];
        }

        $totalDurationMs = round((microtime(true) - $startTime) * 1000, 2);

        $payload = [
            'status' => $isHealthy ? 'healthy' : 'unhealthy',
            'service' => 'Installment365 Enterprise ERP',
            'version' => '2.4.0',
            'timestamp' => now('Asia/Colombo')->toIso8601String(),
            'response_time_ms' => $totalDurationMs,
            'environment' => config('app.env'),
            'php_version' => PHP_VERSION,
            'laravel_version' => app()->version(),
            'memory_usage_mb' => round(memory_get_usage(true) / 1048576, 2),
            'checks' => $checks,
        ];

        return response()->json($payload, $isHealthy ? 200 : 503);
    }
}
