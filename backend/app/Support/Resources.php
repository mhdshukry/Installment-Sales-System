<?php

namespace App\Support;

use App\Models\Branch;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Company;
use App\Models\Customer;
use App\Models\DeliveryRoute;
use App\Models\ExpenseCategory;
use App\Models\Product;
use App\Models\Staff;
use App\Models\Supplier;
use App\Models\Vehicle;
use App\Models\Warehouse;
use App\Models\Guarantor;
use Illuminate\Validation\Rule;

class Resources
{
    public static function definitions(): array
    {
        return [
            'promotions'=>[\App\Models\Promotion::class,'pricing',false],
            'expense_categories' => [ExpenseCategory::class, 'expenses', false],
            'expense-categories' => [ExpenseCategory::class, 'expenses', false],
            'companies' => [Company::class, 'settings', false], 'branches' => [Branch::class, 'branches', false],
            'warehouses' => [Warehouse::class, 'warehouses', true], 'categories' => [Category::class, 'catalog', false],
            'brands' => [Brand::class, 'catalog', false], 'products' => [Product::class, 'products', false],
            'customers' => [Customer::class, 'customers', true], 'suppliers' => [Supplier::class, 'suppliers', true],
            'vehicles' => [Vehicle::class, 'vehicles', true], 'routes' => [DeliveryRoute::class, 'routes', true],
            'staff' => [Staff::class, 'staff', true],
            'guarantors' => [Guarantor::class, 'installments', true],
        ];
    }

    public static function rules(string $resource, ?int $id = null): array
    {
        $table = str_replace('-', '_', $resource);
        $unique = fn ($column) => Rule::unique($table, $column)->ignore($id);
        $req = $id ? 'sometimes|required' : 'required';
        $reqArr = $id ? ['sometimes', 'required'] : ['required'];
        $rules = ['name' => "$req|string|max:255", 'active' => 'sometimes|boolean'];
        if (in_array($resource, ['branches', 'warehouses', 'customers', 'suppliers', 'routes', 'staff'])) {
            $rules['code'] = $resource === 'customers' && ! $id
                ? ['sometimes', 'nullable', 'string', 'max:30', $unique('code')]
                : [...$reqArr, 'string', 'max:30', $unique('code')];
        }
        if (self::definitions()[$resource][2]) {
            $rules['branch_id'] = "$req|integer|exists:branches,id";
        }
        if (in_array($resource, ['companies', 'branches', 'warehouses', 'customers', 'suppliers'])) {
            $rules['address'] = 'nullable|string|max:2000';
        }
        if (in_array($resource, ['companies', 'branches', 'customers', 'suppliers', 'staff'])) {
            $rules['phone'] = 'nullable|string|max:30';
        }
        if (in_array($resource, ['customers', 'suppliers'])) {
            $rules['email'] = 'nullable|email|max:255';
        }
        if ($resource === 'guarantors') {
            return [
                'branch_id' => "$req|integer|exists:branches,id",
                'name' => "$req|string|max:255",
                'identity_number' => [...$reqArr, 'string', 'max:40', $unique('identity_number')],
                'phone' => "$req|string|max:30",
                'address' => 'nullable|string|max:500',
                'employer_name' => 'nullable|string|max:255',
                'occupation' => 'nullable|string|max:255',
                'monthly_income' => 'nullable|numeric|min:0',
                'relationship' => 'nullable|string|max:100',
                'notes' => 'nullable|string|max:2000',
                'active' => 'sometimes|boolean',
            ];
        }

        return match ($resource) {
            'promotions' => [
                'code' => [...$reqArr, 'string', 'max:40', $unique('code')],
                'name' => [...$reqArr, 'string', 'max:255'],
                'type' => 'sometimes|string|in:product_discount,flat_discount,free_issue,bxgy',
                'description' => 'nullable|string|max:2000',
                'product_id' => 'nullable|integer|exists:products,id',
                'category_id' => 'nullable|integer|exists:categories,id',
                'branch_id' => 'nullable|integer|exists:branches,id',
                'min_quantity' => 'sometimes|numeric|min:0',
                'min_order_amount' => 'sometimes|numeric|min:0',
                'discount_percent' => 'sometimes|numeric|between:0,100',
                'discount_amount' => 'sometimes|numeric|min:0',
                'free_product_id' => 'nullable|integer|exists:products,id',
                'free_quantity' => 'sometimes|numeric|min:0',
                'buy_product_id' => 'nullable|integer|exists:products,id',
                'buy_quantity' => 'sometimes|numeric|min:0',
                'get_product_id' => 'nullable|integer|exists:products,id',
                'get_quantity' => 'sometimes|numeric|min:0',
                'get_discount_percent' => 'sometimes|numeric|between:0,100',
                'customer_group' => 'sometimes|string|in:all,retail,wholesale,vip',
                'usage_limit' => 'nullable|integer|min:1',
                'usage_count' => 'sometimes|integer|min:0',
                'starts_on' => "$req|date_format:Y-m-d",
                'ends_on' => "$req|date_format:Y-m-d|after_or_equal:starts_on",
                'active' => 'sometimes|boolean',
            ],
            'companies' => ['name' => $rules['name'], 'address' => $rules['address'], 'phone' => $rules['phone'], 'email' => 'nullable|email|max:255', 'tax_number' => 'nullable|string|max:255', 'registration_number' => 'nullable|string|max:255', 'currency' => "$req|in:LKR", 'timezone' => "$req|in:Asia/Colombo"],
            'branches' => $rules + [
                'company_id' => "$req|integer|exists:companies,id",
                'branch_type' => 'sometimes|string|in:head_office,showroom,depot',
                'email' => 'nullable|email|max:255',
                'manager_name' => 'nullable|string|max:255',
            ],
            'warehouses' => $rules + [
                'warehouse_type' => 'nullable|string|in:showroom,warehouse,central_hub,branch_store',
                'manager' => 'nullable|string|max:255',
                'phone' => 'nullable|string|max:40',
                'email' => 'nullable|email|max:255',
                'bin_capacity' => 'nullable|string|max:120',
                'operating_hours' => 'nullable|string|max:120',
                'security_type' => 'nullable|string|max:120',
            ],
            'routes' => $rules + [
                'planning' => 'nullable|array:selling_corridor,approx_distance_km,assigned_vehicle,description,start_location_name,start_lat,start_lng,end_location_name,end_lat,end_lng,selling_target_lkr,stops,repayment_customers',
                'planning.selling_corridor' => 'nullable|string|max:255',
                'planning.approx_distance_km' => 'nullable|numeric|min:0|max:100000',
                'planning.assigned_vehicle' => 'nullable|string|max:100',
                'planning.description' => 'nullable|string|max:2000',
                'planning.start_location_name' => 'nullable|string|max:255',
                'planning.end_location_name' => 'nullable|string|max:255',
                'planning.start_lat' => 'nullable|numeric|between:-90,90',
                'planning.start_lng' => 'nullable|numeric|between:-180,180',
                'planning.end_lat' => 'nullable|numeric|between:-90,90',
                'planning.end_lng' => 'nullable|numeric|between:-180,180',
                'planning.selling_target_lkr' => 'nullable|numeric|min:0|max:9999999999',
                'planning.stops' => 'nullable|array|max:500',
                'planning.repayment_customers' => 'nullable|array',
                'planning.stops.*' => 'array:id,name,sequence,city,lat,lng,estimated_minutes,scheduled_time,customer_count,selling_focus',
                'planning.stops.*.id' => 'required|integer|min:0',
                'planning.stops.*.name' => 'required|string|max:255',
                'planning.stops.*.sequence' => 'required|integer|min:1',
                'planning.stops.*.city' => 'required|string|max:255',
                'planning.stops.*.lat' => 'required|numeric|between:-90,90',
                'planning.stops.*.lng' => 'required|numeric|between:-180,180',
                'planning.stops.*.estimated_minutes' => 'required|integer|min:0|max:100000',
                'planning.stops.*.scheduled_time' => 'required|string|max:100',
                'planning.stops.*.customer_count' => 'required|integer|min:0|max:100000',
                'planning.stops.*.selling_focus' => 'nullable|string|max:255',
            ],
            'categories' => [
                'name' => [...$reqArr, 'string', 'max:255', $unique('name')],
                'code' => ['nullable', 'string', 'max:40', $unique('code')],
                'description' => 'nullable|string|max:2000',
                'active' => 'sometimes|boolean',
            ],
            'brands' => [
                'name' => [...$reqArr, 'string', 'max:255', $unique('name')],
                'country' => 'nullable|string|max:100',
                'website' => 'nullable|string|max:255',
                'support_contact' => 'nullable|string|max:120',
                'description' => 'nullable|string|max:2000',
                'active' => 'sometimes|boolean',
            ],
            'expense_categories', 'expense-categories' => [
                'name' => [...$reqArr, 'string', 'max:255', $unique('name')],
                'code' => ['nullable', 'string', 'max:50', $unique('code')],
                'gl_code' => ['nullable', 'string', 'max:50'],
                'monthly_budget_cap' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
                'description' => ['nullable', 'string', 'max:2000'],
                'active' => ['sometimes', 'boolean'],
            ],
            'customers' => $rules + ['identity_number' => ['nullable', 'string', 'max:40', $unique('identity_number')], 'secondary_phone' => 'nullable|string|max:30', 'blocked' => 'sometimes|boolean', 'sms_consent' => 'sometimes|boolean',
                'credit_limit' => 'nullable|numeric|min:0|max:9999999999.99', 'credit_score' => 'nullable|integer|min:0|max:1000',
                'date_of_birth' => 'nullable|date_format:Y-m-d|before_or_equal:today', 'birthday_sms_consent' => 'sometimes|boolean',
                'employer' => 'nullable|string|max:255', 'designation' => 'nullable|string|max:120', 'employment_type' => 'nullable|string|max:60', 'monthly_income' => 'nullable|numeric|min:0|max:9999999999.99',
                'guarantor_name' => 'nullable|string|max:255', 'guarantor_nic' => 'nullable|string|max:40',
                'guarantor_phone' => 'nullable|string|max:30', 'guarantor_relation' => 'nullable|string|max:255', 'guarantor_address' => 'nullable|string|max:2000', 'notes' => 'nullable|string|max:4000'],
            'products' => $rules + ['sku' => [...$reqArr, 'string', 'max:60', $unique('sku')], 'barcode' => ['nullable', 'string', 'max:80', $unique('barcode')], 'model_number' => 'nullable|string|max:120', 'description' => 'nullable|string|max:4000', 'warranty_period' => 'nullable|string|max:60', 'category_id' => 'nullable|integer|exists:categories,id', 'brand_id' => 'nullable|integer|exists:brands,id', 'unit' => "$req|string|max:20", 'cost_price' => "$req|decimal:0,2|numeric|min:0|max:99999999", 'cash_price' => "$req|decimal:0,2|numeric|min:0|max:99999999", 'wholesale_price' => 'nullable|decimal:0,2|numeric|min:0|max:99999999', 'installment_price' => 'nullable|decimal:0,2|numeric|min:0|max:99999999', 'reorder_level' => 'sometimes|numeric|min:0|max:99999999|decimal:0,3', 'serial_tracked' => 'sometimes|boolean','batch_tracked'=>'sometimes|boolean','tax_rate_id'=>'nullable|integer|exists:tax_rates,id', 'pos_eligible' => 'sometimes|boolean', 'stock' => 'nullable|numeric|min:0|max:99999999', 'warehouse_id' => 'nullable|integer|exists:warehouses,id', 'location_id' => 'nullable|integer|exists:inventory_locations,id', 'serials' => 'sometimes|array|max:10000', 'serials.*' => 'required|string|max:100', 'auto_generate_serials' => 'sometimes|boolean', 'batch_number' => 'nullable|string|max:80', 'batch_expires_on' => 'nullable|date_format:Y-m-d', 'auto_generate_batch' => 'sometimes|boolean'],
            'vehicles' => ['branch_id' => $rules['branch_id'], 'active' => $rules['active'], 'registration_number' => [...$reqArr, 'string', 'max:30', $unique('registration_number')], 'make' => 'nullable|string|max:255', 'model' => 'nullable|string|max:255', 'type' => 'nullable|string|max:40', 'capacity_kg' => 'nullable|integer|min:0|max:1000000', 'mileage' => 'nullable|integer|min:0|max:10000000', 'chassis_number' => ['nullable', 'string', 'max:255', $unique('chassis_number')], 'insurance_expiry' => 'nullable|date_format:Y-m-d', 'licence_expiry' => 'nullable|date_format:Y-m-d'],
            'staff' => $rules + [
                'user_id' => ['nullable', 'integer', 'exists:users,id', $unique('user_id')],
                'vehicle_id' => 'nullable|integer|exists:vehicles,id',
                'assigned_vehicle' => 'nullable|string|max:64',
                'designation' => "$req|string|max:255",
                'email' => 'nullable|email|max:255',
                'monthly_sales_target' => 'nullable|numeric|min:0|max:999999999.99',
                'identity_number' => 'nullable|string|max:40',
                'joined_date' => 'nullable|date_format:Y-m-d',
                'address' => 'nullable|string|max:2000',
                'notes' => 'nullable|string|max:4000',
            ],
            'suppliers' => $rules + [
                'contact_person' => 'nullable|string|max:255',
                'tax_number' => 'nullable|string|max:80',
                'payment_terms' => 'nullable|string|max:80',
                'notes' => 'nullable|string|max:4000',
            ],
            default => $rules,
        };
    }
}
