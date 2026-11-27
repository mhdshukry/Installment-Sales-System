<?php

namespace App\Console\Commands;

use App\Services\AuditService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class VerifyDatabaseBackup extends Command
{
    protected $signature = 'backup:verify 
                            {backup_id? : Specific backup UUID to verify} 
                            {--all : Verify all unverified backups} 
                            {--latest : Verify the latest backup}';

    protected $description = 'Verify database backup checksum integrity and test dump restorability in an isolated sandbox';

    public function handle(): int
    {
        $backupId = $this->argument('backup_id');
        $verifyAll = $this->option('all');

        $query = DB::table('backup_records');

        if ($backupId) {
            $records = $query->where('backup_id', $backupId)->get();
            if ($records->isEmpty()) {
                $this->error("Backup record '{$backupId}' not found.");
                return self::FAILURE;
            }
        } elseif ($verifyAll) {
            $records = $query->where('status', '!=', 'verified')->orderByDesc('id')->get();
            if ($records->isEmpty()) {
                $this->info('No unverified backups found.');
                return self::SUCCESS;
            }
        } else {
            // Default or --latest: pick the latest backup
            $latest = $query->latest('id')->first();
            if (! $latest) {
                $this->warn('No backup records exist in database to verify.');
                return self::SUCCESS;
            }
            $records = collect([$latest]);
        }

        $overallSuccess = true;

        foreach ($records as $record) {
            $this->info("Verifying backup [{$record->backup_id}] ({$record->filename})...");

            $disk = Storage::disk($record->disk);
            $storedPath = trim(config('backup.directory'), '/') . '/' . $record->filename;

            if (! $disk->exists($storedPath)) {
                $this->error("Backup file '{$record->filename}' does not exist on disk '{$record->disk}'.");
                DB::table('backup_records')->where('id', $record->id)->update([
                    'status' => 'failed',
                    'updated_at' => now(),
                ]);
                $overallSuccess = false;
                continue;
            }

            $absolutePath = $disk->path($storedPath);

            // 1. Verify Checksum
            $currentHash = hash_file('sha256', $absolutePath);
            if (! hash_equals($record->sha256, $currentHash)) {
                $this->error("Checksum mismatch on [{$record->backup_id}]: expected {$record->sha256}, got {$currentHash}.");
                DB::table('backup_records')->where('id', $record->id)->update([
                    'status' => 'failed',
                    'updated_at' => now(),
                ]);
                $overallSuccess = false;
                continue;
            }

            $this->line("  ✓ Checksum verified: {$currentHash}");

            // 2. Execute Isolated Restore Verification
            $restoreExit = Artisan::call('backup:restore', [
                'backup_id' => $record->backup_id,
                '--verify-only' => true,
            ]);

            $restoreOutput = trim(Artisan::output());
            $restoreOk = ($restoreExit === 0);

            if ($restoreOk) {
                DB::table('backup_records')->where('id', $record->id)->update([
                    'status' => 'verified',
                    'verified_at' => now(),
                    'updated_at' => now(),
                ]);

                $actorId = $record->created_by ?: DB::table('users')->orderBy('id')->value('id');
                if ($actorId) {
                    try {
                        app(AuditService::class)->record(
                            $actorId,
                            null,
                            'backups.verify',
                            'backup',
                            $record->backup_id,
                            [
                                'valid' => true,
                                'checksum_valid' => true,
                                'sandbox_restore' => 'passed',
                                'verified_via' => 'cli_artisan',
                            ]
                        );
                    } catch (\Throwable) {
                        // Suppress audit failure in test sandbox
                    }
                }

                $this->info("  ✓ Isolated sandbox restore test passed.");
                $this->info("✓ Backup [{$record->backup_id}] successfully marked VERIFIED.");
            } else {
                DB::table('backup_records')->where('id', $record->id)->update([
                    'status' => 'failed',
                    'updated_at' => now(),
                ]);

                $this->error("  ✗ Sandbox restore failed: {$restoreOutput}");
                $overallSuccess = false;
            }
        }

        return $overallSuccess ? self::SUCCESS : self::FAILURE;
    }
}
