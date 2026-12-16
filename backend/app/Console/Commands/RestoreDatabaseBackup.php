<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PDO;
use Symfony\Component\Process\Process;

class RestoreDatabaseBackup extends Command
{
    protected $signature = 'backup:restore 
                            {backup_id? : UUID of the backup record} 
                            {--file= : Path to backup SQL file} 
                            {--verify-only : Restore into an isolated database without modifying live data} 
                            {--force : Force restore without interactive confirmation} 
                            {--actor= : User id performing the restore}';

    protected $description = 'Restore or verify a database backup using an isolated sandbox test';

    public function handle(): int
    {
        $backupId = $this->argument('backup_id');
        $filePath = $this->option('file');
        $verifyOnly = $this->option('verify-only');
        $force = $this->option('force');

        $record = null;
        $tempSource = null;

        if ($backupId) {
            $record = DB::table('backup_records')->where('backup_id', $backupId)->first();
            if (! $record) {
                $this->error("Backup record '{$backupId}' not found.");
                return self::FAILURE;
            }

            $disk = Storage::disk($record->disk);
            $storedPath = trim(config('backup.directory'), '/') . '/' . $record->filename;
            if (! $disk->exists($storedPath)) {
                $this->error("Backup file '{$record->filename}' does not exist on disk '{$record->disk}'.");
                return self::FAILURE;
            }

            $absolutePath = $disk->path($storedPath);

            // 1. Verify Checksum
            $currentHash = hash_file('sha256', $absolutePath);
            if (! hash_equals($record->sha256, $currentHash)) {
                $this->error("Checksum mismatch: Expected {$record->sha256}, got {$currentHash}.");
                DB::table('backup_records')->where('id', $record->id)->update([
                    'status' => 'failed',
                    'updated_at' => now(),
                ]);
                return self::FAILURE;
            }

            $sourceSqlPath = $absolutePath;
        } elseif ($filePath && is_file($filePath)) {
            $sourceSqlPath = $filePath;
        } else {
            $this->error('Either a valid backup_id or an existing --file path must be provided.');
            return self::FAILURE;
        }

        // ==========================================
        // ISOLATED DATABASE RESTORE VERIFICATION
        // ==========================================
        if ($verifyOnly) {
            $this->info('Starting isolated sandbox database restoration test...');

            try {
                $sql = file_get_contents($sourceSqlPath);
                if ($sql === false || trim($sql) === '') {
                    throw new \RuntimeException('Backup SQL archive is empty.');
                }

                $pdo = new PDO('sqlite::memory:');
                $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
                $pdo->exec('PRAGMA foreign_keys = OFF;');

                $cleanedSql = str_contains($sql, '-- SQLite backup')
                    ? $sql
                    : $this->translateMysqlDumpToSqlite($sql);

                $pdo->exec($cleanedSql);
                $stmt = $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'");
                $tables = $stmt ? $stmt->fetchAll(PDO::FETCH_COLUMN) : [];
                $stmt = null;

                if (count($tables) === 0) {
                    throw new \RuntimeException('No valid database tables found in backup archive.');
                }

                if ($record) {
                    DB::table('backup_records')->where('id', $record->id)->update([
                        'status' => 'verified',
                        'verified_at' => now(),
                        'updated_at' => now(),
                    ]);
                }

                $this->info("Isolated restore verification successful. Sandbox verified {$record?->filename}.");
                return self::SUCCESS;
            } catch (\Throwable $e) {
                $this->error('Isolated restore verification failed: ' . $e->getMessage());
                if ($record) {
                    DB::table('backup_records')->where('id', $record->id)->update([
                        'status' => 'failed',
                        'updated_at' => now(),
                    ]);
                }
                return self::FAILURE;
            } finally {
                $pdo = null;
            }
        }

        // ==========================================
        // LIVE RESTORATION
        // ==========================================
        if (! $force && ! $this->confirm('WARNING: Live restoration will overwrite current database records. Proceed?')) {
            $this->comment('Restoration cancelled.');
            return self::FAILURE;
        }

        try {
            $driver = DB::getDriverName();
            if ($driver === 'sqlite') {
                $dbPath = DB::connection()->getDatabaseName();
                if ($dbPath !== ':memory:' && is_file($sourceSqlPath)) {
                    copy($sourceSqlPath, $dbPath);
                } else {
                    DB::unprepared(file_get_contents($sourceSqlPath));
                }
            } else {
                $config = config('database.connections.mysql');
                $binary = (string) config('backup.mysql_binary', 'mysql');
                if ($binary === 'mysql' && DIRECTORY_SEPARATOR === '\\') {
                    foreach (['D:\\xampp\\mysql\\bin\\mysql.exe', 'C:\\xampp\\mysql\\bin\\mysql.exe'] as $candidate) {
                        if (is_file($candidate)) {
                            $binary = $candidate;
                            break;
                        }
                    }
                }
                $process = new Process([
                    $binary,
                    '--host=' . $config['host'],
                    '--port=' . $config['port'],
                    '--user=' . $config['username'],
                    $config['database'],
                ]);
                $process->setEnv(['MYSQL_PWD' => (string) $config['password']]);
                $process->setInput(file_get_contents($sourceSqlPath));
                $process->setTimeout(600);
                $process->run();

                if (! $process->isSuccessful()) {
                    throw new \RuntimeException(trim($process->getErrorOutput()) ?: 'Database restore command failed.');
                }
            }

            $this->info("Database restored successfully from {$sourceSqlPath}.");
            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error('Database restoration failed: ' . $e->getMessage());
            return self::FAILURE;
        }
    }

    /**
     * Translate MariaDB/MySQL mysqldump SQL into executable SQLite DDL/DML for sandbox verification.
     */
    private function translateMysqlDumpToSqlite(string $sql): string
    {
        $sql = preg_replace('/^\s*DELIMITER\s+(?:;;|\$\$|\/\/)[\s\S]*?^\s*DELIMITER\s*;\s*$/mi', '', $sql) ?? $sql;
        $sql = preg_replace('/^\s*DELIMITER\b.*$/mi', '', $sql) ?? $sql;
        $sql = preg_replace('/\/\*![0-9]*[\s\S]*?\*\/;?/', '', $sql) ?? $sql;
        $sql = preg_replace('/^\s*SET\s+[^;]+;\s*$/mi', '', $sql) ?? $sql;
        $sql = preg_replace('/^\s*(LOCK|UNLOCK)\s+TABLES[^;]*;\s*$/mi', '', $sql) ?? $sql;
        $sql = preg_replace('/^\s*(DROP|CREATE)\s+(?:OR\s+REPLACE\s+)?(?:ALGORITHM\s*=\s*\S+\s+)?(?:DEFINER\s*=\s*\S+\s+)?(?:SQL\s+SECURITY\s+\S+\s+)?VIEW\b[^;]*;\s*$/mi', '', $sql) ?? $sql;
        $sql = preg_replace('/\)\s*ENGINE\s*=\s*[^;]+;/i', ');', $sql) ?? $sql;

        // Normalize column definitions & indexes inside CREATE TABLE blocks
        $sql = preg_replace_callback('/CREATE\s+TABLE\s+([`"]?[A-Za-z0-9_]+[`"]?)\s*\(([\s\S]*?)\)\s*;/i', function (array $matches) {
            $tableName = $matches[1];
            $body = $matches[2];
            $body = preg_replace('/\b(?:enum|set)\s*\((?:[^()]|\([^)]*\))*\)/i', 'TEXT', $body) ?? $body;
            $body = preg_replace('/\b(?:tinyint|smallint|mediumint|int|bigint)\(\d+\)/i', 'INTEGER', $body) ?? $body;
            $body = preg_replace('/\bunsigned\b|\bzerofill\b|\bauto_increment(?:=\d+)?\b/i', '', $body) ?? $body;
            $body = preg_replace('/\bCHARACTER\s+SET\s+[A-Za-z0-9_]+\b/i', '', $body) ?? $body;
            $body = preg_replace('/\bCOLLATE\s+[A-Za-z0-9_]+\b/i', '', $body) ?? $body;
            $body = preg_replace('/\bON\s+UPDATE\s+current_timestamp(?:\(\d*\))?/i', '', $body) ?? $body;
            $body = preg_replace('/\bcurrent_timestamp\(\d*\)/i', 'CURRENT_TIMESTAMP', $body) ?? $body;
            $body = preg_replace('/\bCHECK\s*\(\s*json_valid\s*\([^)]+\)\s*\)/i', '', $body) ?? $body;
            $body = preg_replace('/\bCOMMENT\s+\'(?:\'\'|\\\\\'|[^\'])*\'/i', '', $body) ?? $body;
            $body = preg_replace('/\bUSING\s+(?:BTREE|HASH)\b/i', '', $body) ?? $body;
            $body = preg_replace('/\bUNIQUE\s+KEY\s+[`"]?[A-Za-z0-9_]+[`"]?\s*\(/i', 'UNIQUE (', $body) ?? $body;

            $keptLines = [];
            foreach (preg_split('/\r?\n/', $body) ?: [] as $line) {
                $trimmed = trim($line);
                if ($trimmed === '') {
                    continue;
                }
                if (preg_match('/^(?:FULLTEXT\s+|SPATIAL\s+)?KEY\s+[`"]?[A-Za-z0-9_]+[`"]?\s*\(/i', $trimmed)) {
                    continue;
                }
                $keptLines[] = $trimmed;
            }
            $joined = implode("\n", $keptLines);
            $joined = preg_replace('/,\s*$/', '', $joined) ?? $joined;

            return "CREATE TABLE {$tableName} (\n{$joined}\n);";
        }, $sql) ?? $sql;

        // Convert mysqldump backslash escapes inside string literals into SQLite escapes
        $sql = str_replace(["\\'", '\\"', "\\r", "\\n"], ["''", '"', "\r", "\n"], $sql);

        return $sql;
    }
}
