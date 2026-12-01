<?php

namespace App\Traits;

use Illuminate\Http\Request;

trait HasFieldPermissions
{
    /**
     * Check if the current user can view a specific field.
     * Override in model to define custom field permissions.
     */
    public function canViewField(Request $request, string $field): bool
    {
        $user = $request->user();

        if (! $user) {
            return false;
        }

        // Super Administrator and Company Administrator can view all fields
        if ($user->hasAnyRole(['Super Administrator', 'Company Administrator'])) {
            return true;
        }

        // Check specific permissions (e.g. products.view_cost, inventory.view_cost)
        $prefix = strtolower($this->getPermissionPrefix());
        if ($user->hasPermissionTo("{$prefix}.view_{$field}")) {
            return true;
        }
        if ($field === 'cost_price' || $field === 'average_cost') {
            if ($user->hasPermissionTo('products.view_cost') || $user->hasPermissionTo('inventory.view_cost')) {
                return true;
            }
        }
        if ($field === 'wholesale_price' && $user->hasPermissionTo('pricing.view')) {
            return true;
        }

        // Check role-based field access
        return $this->checkRoleFieldAccess($user, $field);
    }

    /**
     * Get the permission prefix for this model.
     * Override in model if different from table name.
     */
    protected function getPermissionPrefix(): string
    {
        return str_replace('App\\Models\\', '', get_class($this));
    }

    /**
     * Check role-based field access.
     * Override in model for custom logic.
     */
    protected function checkRoleFieldAccess($user, string $field): bool
    {
        $roleFieldMap = [
            'User' => [
                'password' => ['Super Administrator'],
                'remember_token' => ['Super Administrator'],
                'two_factor_secret' => ['Super Administrator'],
                'two_factor_recovery_codes' => ['Super Administrator'],
            ],
            'Customer' => [
                'identity_number' => ['Super Administrator', 'Credit Analyst', 'Branch Manager'],
                'guarantor_nic' => ['Super Administrator', 'Credit Analyst', 'Branch Manager'],
                'monthly_income' => ['Super Administrator', 'Credit Analyst', 'Branch Manager'],
                'credit_limit' => ['Super Administrator', 'Credit Analyst', 'Branch Manager'],
                'credit_score' => ['Super Administrator', 'Credit Analyst', 'Branch Manager'],
            ],
            'Product' => [
                'cost_price' => ['Super Administrator', 'Company Administrator', 'Branch Manager', 'Warehouse Manager', 'Purchasing Manager', 'Finance Manager', 'Accountant', 'Inventory Manager'],
                'wholesale_price' => ['Super Administrator', 'Company Administrator', 'Branch Manager', 'Warehouse Manager', 'Purchasing Manager', 'Finance Manager', 'Accountant', 'Inventory Manager'],
                'average_cost' => ['Super Administrator', 'Company Administrator', 'Branch Manager', 'Warehouse Manager', 'Finance Manager', 'Accountant', 'Inventory Manager'],
            ],
            'Sale' => [
                'cost_price' => ['Super Administrator', 'Company Administrator', 'Branch Manager', 'Finance Manager', 'Accountant'],
                'total_cost' => ['Super Administrator', 'Company Administrator', 'Branch Manager', 'Finance Manager', 'Accountant'],
            ],
            'InstallmentAccount' => [
                'principal' => ['Super Administrator', 'Finance Manager', 'Collections Manager'],
                'interest' => ['Super Administrator', 'Finance Manager', 'Collections Manager'],
                'deposit' => ['Super Administrator', 'Finance Manager', 'Collections Manager'],
                'customer_identity_number' => ['Super Administrator', 'Credit Analyst', 'Collections Manager'],
            ],
            'StaffWalletEntry' => [
                'amount' => ['Super Administrator', 'HR Manager', 'Finance Manager'],
            ],
        ];

        $modelClass = class_basename($this);
        if (! isset($roleFieldMap[$modelClass][$field])) {
            return true; // Default allow if not configured
        }

        $allowedRoles = $roleFieldMap[$modelClass][$field];
        return $user->hasAnyRole($allowedRoles);
    }

    /**
     * Filter array data based on field permissions.
     */
    public function filterFields(array $data, Request $request): array
    {
        return array_filter($data, fn($key) => $this->canViewField($request, $key), ARRAY_FILTER_USE_KEY);
    }
}