<?php

namespace App\Console\Commands;

use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

class CreateAdministrator extends Command
{
    protected $signature = 'erp:create-admin {email} {--name=Administrator} {--password= : Administrator password (prompts if omitted)}';

    protected $description = 'Provision an administrator with a prompted password; no default credentials.';

    public function handle(): int
    {
        $email = strtolower($this->argument('email'));
        $password = $this->option('password') ?: $this->secret('Password (at least 12 characters)');
        $validator = Validator::make(['email' => $email, 'password' => $password], ['email' => 'required|email|unique:users,email', 'password' => ['required', Password::min(12)->letters()->numbers()]]);
        if ($validator->fails()) {
            $this->error($validator->errors()->first());

            return self::FAILURE;
        }
        DB::transaction(function () use ($email, $password) {
            $this->callSilent('db:seed', ['--class' => PermissionSeeder::class, '--force' => true]);
            $user = User::create(['name' => $this->option('name'), 'email' => $email, 'password' => $password]);
            $user->assignRole('Super Administrator');
        });
        $this->info('Administrator created.');

        return self::SUCCESS;
    }
}
