<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

class InitializeEnvironment extends Command
{
    protected $signature = 'erp:initialize';

    protected $description = 'Generate an application key only when missing; preserve existing encrypted data.';

    public function handle(): int
    {
        if (empty(config('app.key'))) {
            return $this->call('key:generate');
        }
        $this->info('Existing application key preserved.');

        return self::SUCCESS;
    }
}
