<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use App\Models\User;
use Illuminate\Support\Facades\Hash;

return new class extends Migration
{
    public function up(): void
    {
        // 1. Remove dangling sanctum permissions that violate Spatie web guard consistency
        DB::table('permissions')->where('guard_name', 'sanctum')->delete();

        // 2. Clear cached permissions
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        // 3. Ensure Super Administrator role exists (in case seeder hasn't run yet)
        $superAdmin = Role::findOrCreate('Super Administrator', 'web');

        // 4. Sync all permissions to Super Administrator
        $allPerms = Permission::all();
        $superAdmin->syncPermissions($allPerms);

        // 5. Ensure default admin user exists and has Super Administrator role
        $user = User::firstOrCreate(
            ['email' => 'owner@example.com'],
            [
                'name' => 'Company Owner',
                'password' => Hash::make('password'),
                'active' => true,
                'max_discount_percent' => 0,
                'mobile_only' => false,
            ]
        );
        if (!$user->hasRole('Super Administrator')) {
            $user->assignRole('Super Administrator');
        }
    }

    public function down(): void
    {
        // No-op rollback: permissions are declarative
    }
};

