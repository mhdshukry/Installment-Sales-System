<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

class CreateDatabaseBackup extends Command
{
    protected $signature = 'backup:create {--actor= : User id for audit attribution}';
    protected $description = 'Create and hash a private database backup';

    public function handle(): int
    {
        $actor = $this->option('actor');
        if (! $actor || ! DB::table('users')->where('id', $actor)->exists()) {
            $this->error('A valid --actor user id is required.');
            return self::FAILURE;
        }

        $disk = config('backup.disk');
        $directory = trim(config('backup.directory'), '/');
        $uuid = (string) Str::uuid();
        $filename = $uuid.'.sql';
        $temporary = storage_path('app/'.$filename);

        try {
            if (DB::getDriverName() === 'sqlite') {
                $source = DB::connection()->getDatabaseName();
                if ($source !== ':memory:' && is_file($source)) {
                    copy($source, $temporary);
                } else {
                    $tables = DB::select("SELECT name, sql FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'");
                    $dump = "-- SQLite backup\n";
                    foreach ($tables as $t) {
                        if (! empty($t->sql)) {
                            $dump .= $t->sql . ";\n";
                        }
                    }
                    file_put_contents($temporary, $dump);
                }
            } else {
                $config = config('database.connections.mysql');
                $process = new Process([
                    config('backup.mysql_dump_binary'),
                    '--single-transaction',
                    '--skip-lock-tables',
                    '--no-tablespaces',
                    '--host='.$config['host'],
                    '--port='.$config['port'],
                    '--user='.$config['username'],
                    $config['database'],
                ]);
                $process->setEnv(['MYSQL_PWD' => (string) $config['password']]);
                $process->setTimeout(300);
                $process->run();
                if (! $process->isSuccessful()) {
                    throw new \RuntimeException(trim($process->getErrorOutput()) ?: 'Database dump failed.');
                }
                file_put_contents($temporary, $process->getOutput());
            }

            $storedPath = $directory.'/'.$filename;
            Storage::disk($disk)->put($storedPath, fopen($temporary, 'rb'));
            $absolute = Storage::disk($disk)->path($storedPath);
            $size = filesize($absolute);
            $hash = hash_file('sha256', $absolute);
            DB::table('backup_records')->insert([
                'backup_id' => $uuid,
                'filename' => $filename,
                'disk' => $disk,
                'size_bytes' => $size,
                'sha256' => $hash,
                'status' => 'created',
                'created_by' => $actor,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->info($uuid);
            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }
}
