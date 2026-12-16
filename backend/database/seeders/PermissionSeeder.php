<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class PermissionSeeder extends Seeder
{
    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        // 1. Define standard resource permissions
        foreach (['settings', 'branches', 'warehouses', 'catalog', 'products', 'pricing', 'customers', 'suppliers', 'vehicles', 'routes', 'staff', 'users', 'roles'] as $module) {
            foreach (['view', 'create', 'update'] as $action) {
                Permission::findOrCreate($module.'.'.$action, 'web');
            }
        }
        Permission::findOrCreate('pricing.configure', 'web');
        Permission::findOrCreate('pricing.override', 'web');
        Permission::findOrCreate('products.view_cost', 'web');
        Permission::findOrCreate('products.update_cost', 'web');
        Permission::findOrCreate('inventory.view_cost', 'web');
        foreach (['inventory.view', 'inventory.adjust', 'inventory.transfer', 'inventory.approve', 'inventory.investigate', 'sales.view', 'sales.create', 'reports.view', 'audit.view'] as $name) {
            Permission::findOrCreate($name, 'web');
        }
        foreach (['installments.view', 'installments.create', 'installments.update', 'installments.configure', 'installments.adjust.create', 'installments.adjust.approve', 'collections.create', 'collections.reverse'] as $name) {
            Permission::findOrCreate($name, 'web');
        }
        foreach (['trips.view', 'trips.manage', 'trips.approve', 'trips.operate'] as $name) {
            Permission::findOrCreate($name, 'web');
        }
        foreach (['purchases.view', 'purchases.create', 'purchases.approve'] as $name) {
            Permission::findOrCreate($name, 'web');
        }
        foreach (['documents.view', 'documents.create', 'documents.delete', 'sms.configure', 'sms.view'] as $name) {
            Permission::findOrCreate($name, 'web');
        }
        foreach (['returns.view', 'returns.create', 'returns.approve', 'expenses.view', 'expenses.create', 'expenses.update', 'expenses.approve', 'assets.view', 'assets.create', 'assets.update', 'warranties.view', 'warranties.create', 'warranties.update'] as $name) {
            Permission::findOrCreate($name, 'web');
        }
        foreach (['quotations', 'pre_orders'] as $module) {
            foreach (['view', 'create', 'convert', 'cancel'] as $action) {
                Permission::findOrCreate($module.'.'.$action, 'web');
            }
        }
        foreach (['gps.capture', 'gps.view'] as $name) {
            Permission::findOrCreate($name, 'web');
        }
        foreach (['wallets.view', 'wallets.create', 'wallets.approve', 'supplier_payments.create', 'supplier_payments.approve'] as $name) {
            Permission::findOrCreate($name, 'web');
        }
        foreach (['finance.view', 'finance.manage', 'finance.approve', 'service.view', 'service.create', 'service.update', 'service.delete'] as $name) {
            Permission::findOrCreate($name, 'web');
        }
        Permission::findOrCreate('reports.export', 'web');
        foreach (['backups.view', 'backups.create', 'backups.verify', 'backups.purge'] as $name) {
            Permission::findOrCreate($name, 'web');
        }

        // 2. Create Roles and sync permissions
        $allPerms = Permission::all();

        $admin = Role::findOrCreate('Super Administrator', 'web');
        $admin->syncPermissions($allPerms);

        $companyAdmin = Role::findOrCreate('Company Administrator', 'web');
        $companyAdmin->syncPermissions($allPerms);

        $branchManager = Role::findOrCreate('Branch Manager', 'web');
        $branchManager->syncPermissions(Permission::whereIn('name', [
            'branches.view', 'warehouses.view', 'catalog.view', 'products.view', 'pricing.view',
            'products.view_cost', 'inventory.view_cost',
            'customers.view', 'customers.create', 'customers.update',
            'documents.view', 'documents.create',
            'inventory.view', 'inventory.transfer', 'inventory.adjust',
            'sales.view', 'sales.create',
            'installments.view', 'installments.create', 'installments.update', 'collections.create',
            'returns.view', 'returns.create', 'returns.approve',
            'expenses.view', 'expenses.create', 'expenses.update',
            'finance.view', 'finance.manage',
            'reports.view', 'reports.export',
            'warranties.view', 'warranties.create', 'warranties.update',
            'quotations.view', 'quotations.create', 'quotations.convert',
            'pre_orders.view', 'pre_orders.create', 'pre_orders.convert',
            'trips.view', 'trips.manage', 'routes.view', 'vehicles.view',
            'users.view',
        ])->get());

        $cashier = Role::findOrCreate('Cashier', 'web');
        $cashier->syncPermissions(Permission::whereIn('name', [
            'catalog.view', 'products.view', 'pricing.view', 'inventory.view',
            'customers.view', 'customers.create',
            'documents.view', 'documents.create',
            'sales.view', 'sales.create',
            'installments.view', 'installments.create', 'collections.create',
            'finance.view',
            'returns.view', 'returns.create',
            'warranties.view',
            'quotations.view', 'quotations.create',
            'reports.view',
        ])->get());

        $salesRep = Role::findOrCreate('Sales Representative', 'web');
        $salesRep->syncPermissions(Permission::whereIn('name', [
            'catalog.view', 'products.view', 'pricing.view', 'inventory.view',
            'customers.view', 'customers.create', 'customers.update',
            'documents.view', 'documents.create',
            'sales.view', 'sales.create',
            'installments.view', 'installments.create',
            'quotations.view', 'quotations.create', 'quotations.convert',
            'pre_orders.view', 'pre_orders.create', 'pre_orders.convert',
            'trips.view',
        ])->get());

        $accountant = Role::findOrCreate('Accountant', 'web');
        $accountant->syncPermissions(Permission::whereIn('name', [
            'branches.view', 'staff.view', 'purchases.view',
            'finance.view', 'finance.manage', 'finance.approve',
            'products.view_cost', 'inventory.view_cost',
            'expenses.view', 'expenses.create', 'expenses.update', 'expenses.approve',
            'wallets.view', 'wallets.create', 'wallets.approve',
            'supplier_payments.create', 'supplier_payments.approve',
            'reports.view', 'reports.export',
            'sales.view', 'installments.view', 'suppliers.view',
        ])->get());

        $auditor = Role::findOrCreate('Auditor', 'web');
        $auditor->syncPermissions(Permission::whereIn('name', [
            'branches.view', 'audit.view', 'reports.view', 'reports.export',
            'finance.view', 'inventory.view', 'sales.view', 'installments.view',
        ])->get());

        $whManager = Role::findOrCreate('Warehouse Manager', 'web');
        $whManager->syncPermissions(Permission::whereIn('name', [
            'branches.view', 'suppliers.view',
            'warehouses.view', 'warehouses.create', 'warehouses.update',
            'catalog.view', 'products.view', 'pricing.view',
            'products.view_cost', 'inventory.view_cost',
            'inventory.view', 'inventory.adjust', 'inventory.transfer', 'inventory.approve', 'inventory.investigate',
            'purchases.view', 'purchases.create', 'vehicles.view', 'trips.view',
        ])->get());

        $colOfficer = Role::findOrCreate('Collection Officer', 'web');
        $colOfficer->syncPermissions(Permission::whereIn('name', [
            'installments.view', 'collections.create',
            'customers.view', 'trips.view', 'trips.operate', 'routes.view', 'vehicles.view', 'gps.capture',
        ])->get());

        $salesManager = Role::findOrCreate('Sales Manager', 'web');
        $salesManager->syncPermissions(Permission::whereIn('name', [
            'branches.view', 'warehouses.view', 'catalog.view', 'products.view', 'pricing.view', 'pricing.override',
            'customers.view', 'customers.create', 'customers.update',
            'documents.view', 'documents.create',
            'inventory.view', 'sales.view', 'sales.create',
            'installments.view', 'installments.create', 'installments.update', 'installments.adjust.create', 'collections.create',
            'returns.view', 'returns.create', 'returns.approve',
            'quotations.view', 'quotations.create', 'quotations.convert', 'quotations.cancel',
            'pre_orders.view', 'pre_orders.create', 'pre_orders.convert', 'pre_orders.cancel',
            'warranties.view', 'warranties.create', 'warranties.update',
            'reports.view', 'reports.export', 'trips.view', 'routes.view', 'vehicles.view', 'staff.view',
        ])->get());

        $vehicleSupervisor = Role::findOrCreate('Vehicle Supervisor', 'web');
        $vehicleSupervisor->syncPermissions(Permission::whereIn('name', [
            'branches.view', 'warehouses.view',
            'vehicles.view', 'vehicles.create', 'vehicles.update',
            'routes.view', 'routes.create', 'routes.update',
            'trips.view', 'trips.manage', 'trips.approve', 'trips.operate',
            'inventory.view', 'inventory.transfer',
            'gps.view', 'gps.capture',
            'expenses.view', 'expenses.create', 'staff.view', 'reports.view',
        ])->get());

        $driver = Role::findOrCreate('Driver', 'web');
        $driver->syncPermissions(Permission::whereIn('name', [
            'vehicles.view', 'routes.view',
            'trips.view', 'trips.operate', 'gps.capture',
            'customers.view', 'inventory.view', 'products.view', 'catalog.view',
            'installments.view', 'collections.create',
            'sales.view', 'sales.create', 'service.view',
        ])->get());

        $hrOfficer = Role::findOrCreate('HR Officer', 'web');
        $hrOfficer->syncPermissions(Permission::whereIn('name', [
            'branches.view', 'staff.view', 'staff.create', 'staff.update',
            'wallets.view', 'wallets.create', 'wallets.approve',
            'users.view', 'expenses.view', 'reports.view',
        ])->get());

        // 3. Seed Standard Demo System Users
        $defaultPassword = Hash::make('password');
        $mainBranch = Branch::first();

        $demoUsers = [
            [
                'email' => 'owner@example.com',
                'name' => 'Company Owner',
                'role' => 'Super Administrator',
            ],
            [
                'email' => 'admin@installment365.com',
                'name' => 'System Administrator',
                'role' => 'Company Administrator',
            ],
            [
                'email' => 'manager.cmb@installment365.com',
                'name' => 'Nuwan Pradeep',
                'role' => 'Branch Manager',
            ],
            [
                'email' => 'cashier.cmb@installment365.com',
                'name' => 'Ashan Dilshan',
                'role' => 'Cashier',
            ],
            [
                'email' => 'cashier2.cmb@installment365.com',
                'name' => 'Niluka Fernando',
                'role' => 'Cashier',
            ],
            [
                'email' => 'rep.cmb@installment365.com',
                'name' => 'Kavinda Perera',
                'role' => 'Sales Representative',
            ],
            [
                'email' => 'accountant@installment365.com',
                'name' => 'Dilani Silva',
                'role' => 'Accountant',
            ],
            [
                'email' => 'auditor@installment365.com',
                'name' => 'Ruwan Jayasinghe',
                'role' => 'Auditor',
            ],
            [
                'email' => 'warehouse.cmb@installment365.com',
                'name' => 'Chaminda Bandara',
                'role' => 'Warehouse Manager',
            ],
            [
                'email' => 'collection.cmb@installment365.com',
                'name' => 'Prasanna Wickrama',
                'role' => 'Collection Officer',
            ],
        ];

        foreach ($demoUsers as $ud) {
            $u = User::firstOrCreate(
                ['email' => $ud['email']],
                [
                    'name' => $ud['name'],
                    'password' => $defaultPassword,
                    'active' => true,
                    'max_discount_percent' => 0,
                    'mobile_only' => false,
                ]
            );
            $u->syncRoles([$ud['role']]);
            if ($mainBranch) {
                $u->branches()->syncWithoutDetaching([$mainBranch->id]);
            }
        }
    }
}
