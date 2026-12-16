<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class SystemSettingsController extends Controller
{
    public function shopGps(Request $request)
    {
        Gate::authorize('settings.view');
        $value = DB::table('system_settings')->where('key', 'shop_gps')->value('value');

        return response()->json($value ? json_decode($value, true) : null);
    }

    public function saveShopGps(Request $request)
    {
        Gate::authorize('settings.update');
        $data = $request->validate([
            'shop_name' => 'required|string|max:255',
            'shop_code' => 'required|string|max:50',
            'shop_address' => 'required|string|max:2000',
            'lat' => 'required|numeric|between:-90,90',
            'lng' => 'required|numeric|between:-180,180',
        ]);
        DB::table('system_settings')->updateOrInsert(
            ['key' => 'shop_gps'],
            ['value' => json_encode($data, JSON_THROW_ON_ERROR), 'updated_at' => now(), 'created_at' => now()]
        );

        return response()->json($data);
    }

    public static function getDefaults(): array
    {
        return [
            // Financial Localization & Currency
            'currency' => 'LKR',
            'currency_symbol' => 'Rs.',
            'timezone' => 'Asia/Colombo',
            'fiscal_year_start' => '01-01',
            'date_format' => 'YYYY-MM-DD',
            'decimal_places' => '2',

            // Installment Policies & Arrears
            'grace_period_days' => '7',
            'grace_period_base' => 'calendar', // calendar or business
            'penalty_percent' => '2.5',
            'penalty_mode' => 'percentage', // percentage or fixed
            'penalty_fixed_amount' => '500',
            'penalty_max_cap_percent' => '25',
            'compound_penalty_interest' => '0',
            'early_settlement_rebate_mode' => 'rule_of_78', // rule_of_78, flat_prorata, none
            'settlement_admin_fee' => '0',
            'min_down_payment_percent' => '10',
            'max_installment_tenor_months' => '24',
            'waiver_approval_level' => 'Branch Manager',
            'waiver_limit_branch_mgr' => '2500',
            'waiver_require_justification' => '1',
            'maker_checker_waivers' => '1',

            // Document Numbering Sequences
            'invoice_prefix' => 'INV-',
            'agreement_prefix' => 'AGR-',
            'quotation_prefix' => 'QUO-',
            'trip_prefix' => 'TRP-',
            'customer_prefix' => 'CUST-',
            'grn_prefix' => 'GRN-',

            // Communication / SMS Automation
            'sms_on_pos_sale' => '1',
            'sms_on_agreement' => '1',
            'sms_on_collection' => '1',
            'sms_on_arrears' => '1',
            'sms_on_birthday' => '1',

            // POS & Thermal Receipt Branding
            'company_display_name' => '',
            'receipt_subtitle' => 'Authorized Retail & Hire Purchase Dealer',
            'tax_registration_no' => '',
            'support_phone' => '',
            'receipt_footer_note' => 'Thank you for your business! Goods sold on hire purchase remain company property until final settlement.',
            'auto_print_receipt' => '1',
            'a5_format_mode' => 'with_format',
        ];
    }

    private static function resolveCompanyDefaults(): array
    {
        $defaults = self::getDefaults();
        $company = DB::table('companies')->first();

        if ($company) {
            if (! empty($company->name)) {
                $defaults['company_display_name'] = strtoupper((string) $company->name);
            }
            if (! empty($company->phone)) {
                $defaults['support_phone'] = (string) $company->phone;
            }
            if (! empty($company->registration_number)) {
                $defaults['tax_registration_no'] = (string) $company->registration_number;
            }
            if (! empty($company->currency)) {
                $defaults['currency'] = (string) $company->currency;
            }
            if (! empty($company->timezone)) {
                $defaults['timezone'] = (string) $company->timezone;
            }
        }

        return $defaults;
    }

    public function show(Request $request)
    {
        // Active authenticated operators need system policies, prefixes, currency, and print settings across modules.
        abort_unless($request->user() !== null, 401);

        $stored = DB::table('system_settings')->pluck('value', 'key')->all();

        return response()->json(array_merge(self::resolveCompanyDefaults(), $stored));
    }

    public function update(Request $request)
    {
        Gate::authorize('settings.update');

        $allowedKeys = array_keys(self::getDefaults());
        $input = $request->only($allowedKeys);

        $validated = validator($input, [
            'currency' => 'nullable|string|max:10',
            'currency_symbol' => 'nullable|string|max:10',
            'timezone' => 'nullable|string|max:100',
            'fiscal_year_start' => ['nullable', 'regex:/^(0[1-9]|1[0-2])-(0[1-9]|[12][0-9]|3[01])$/'],
            'date_format' => 'nullable|string|max:20',
            'decimal_places' => 'nullable|integer|min:0|max:4',

            'grace_period_days' => 'nullable|integer|min:0|max:180',
            'grace_period_base' => 'nullable|string|in:calendar,business',
            'penalty_percent' => 'nullable|numeric|min:0|max:100',
            'penalty_mode' => 'nullable|string|in:percentage,fixed,daily',
            'penalty_fixed_amount' => 'nullable|numeric|min:0',
            'penalty_max_cap_percent' => 'nullable|numeric|min:0|max:100',
            'compound_penalty_interest' => 'nullable',
            'early_settlement_rebate_mode' => 'nullable|string|in:rule_of_78,flat_prorata,none',
            'settlement_admin_fee' => 'nullable|numeric|min:0',
            'min_down_payment_percent' => 'nullable|numeric|min:0|max:100',
            'max_installment_tenor_months' => 'nullable|integer|min:1|max:120',
            'waiver_approval_level' => 'nullable|string|max:100',
            'waiver_limit_branch_mgr' => 'nullable|numeric|min:0',
            'waiver_require_justification' => 'nullable',
            'maker_checker_waivers' => 'nullable',

            'invoice_prefix' => 'nullable|string|max:20',
            'agreement_prefix' => 'nullable|string|max:20',
            'quotation_prefix' => 'nullable|string|max:20',
            'trip_prefix' => 'nullable|string|max:20',
            'customer_prefix' => 'nullable|string|max:20',
            'grn_prefix' => 'nullable|string|max:20',

            'sms_on_pos_sale' => 'nullable',
            'sms_on_agreement' => 'nullable',
            'sms_on_collection' => 'nullable',
            'sms_on_arrears' => 'nullable',
            'sms_on_birthday' => 'nullable',

            'company_display_name' => 'nullable|string|max:255',
            'receipt_subtitle' => 'nullable|string|max:255',
            'tax_registration_no' => 'nullable|string|max:100',
            'support_phone' => 'nullable|string|max:100',
            'receipt_footer_note' => 'nullable|string|max:1000',
            'auto_print_receipt' => 'nullable',
            'a5_format_mode' => 'nullable|string|in:with_format,without_format',
        ])->validate();

        DB::transaction(function () use ($validated) {
            foreach ($validated as $key => $value) {
                if (is_bool($value)) {
                    $value = $value ? '1' : '0';
                }
                DB::table('system_settings')->updateOrInsert(
                    ['key' => $key],
                    ['value' => (string) ($value ?? ''), 'updated_at' => now(), 'created_at' => now()]
                );
            }
        });

        return $this->show($request);
    }

    public function reset(Request $request)
    {
        Gate::authorize('settings.update');

        $defaults = self::resolveCompanyDefaults();

        DB::transaction(function () use ($defaults) {
            foreach ($defaults as $key => $value) {
                DB::table('system_settings')->updateOrInsert(
                    ['key' => $key],
                    ['value' => (string) ($value ?? ''), 'updated_at' => now(), 'created_at' => now()]
                );
            }
        });

        return $this->show($request);
    }

    public function getCompanyProfile(Request $request)
    {
        // Active authenticated operators need corporate letterhead, logo, and receipt branding across printouts.
        abort_unless($request->user() !== null, 401);

        $company = DB::table('companies')->first();
        $settings = DB::table('system_settings')->pluck('value', 'key')->all();

        $branchesCount = DB::table('branches')->where('active', true)->count();
        $warehousesCount = DB::table('warehouses')->count();
        $vehiclesCount = DB::table('vehicles')->count();

        $shopGps = null;
        if (!empty($settings['shop_gps'])) {
            $shopGps = json_decode($settings['shop_gps'], true);
        }

        $companyName = trim((string) ($company->name ?? ''));
        $companyReg = trim((string) ($company->registration_number ?? ''));
        $companyTax = trim((string) ($company->tax_number ?? ''));
        $companyPhone = trim((string) ($company->phone ?? ''));
        $companyEmail = trim((string) ($company->email ?? ''));
        $companyAddress = trim((string) ($company->address ?? ''));

        return response()->json([
            'company_id' => $company->id ?? 1,
            // Corporate & Legal Identity (derived from system_settings & companies table; no fake personal/tax strings)
            'company_legal_name' => $settings['company_legal_name'] ?? $companyName,
            'company_display_name' => $settings['company_display_name'] ?? ($companyName !== '' ? strtoupper($companyName) : ''),
            'trade_name' => $settings['trade_name'] ?? $companyName,
            'registration_number' => $settings['registration_number'] ?? ($settings['tax_registration_no'] ?? $companyReg),
            'tax_number' => $settings['vat_tin_no'] ?? $companyTax,
            'business_type' => $settings['business_type'] ?? 'Private Limited Company (Hire Purchase & Retail)',
            'incorporation_date' => $settings['incorporation_date'] ?? '',

            // Contact & Communications
            'official_hotline' => $settings['official_hotline'] ?? $companyPhone,
            'support_phone' => $settings['support_phone'] ?? $companyPhone,
            'company_email' => $settings['company_email'] ?? $companyEmail,
            'billing_email' => $settings['billing_email'] ?? '',
            'official_website' => $settings['official_website'] ?? '',

            // Registered Corporate Address
            'head_office_address' => $settings['head_office_address'] ?? $companyAddress,
            'head_office_city' => $settings['head_office_city'] ?? '',
            'head_office_postal_code' => $settings['head_office_postal_code'] ?? '',
            'head_office_country' => $settings['head_office_country'] ?? 'Sri Lanka',

            // Corporate Branding & Document Letterhead
            'company_logo' => $settings['company_logo'] ?? '',
            'company_seal' => $settings['company_seal'] ?? '',
            'receipt_subtitle' => $settings['receipt_subtitle'] ?? '',
            'receipt_footer_note' => $settings['receipt_footer_note'] ?? '',
            'brand_primary_color' => $settings['brand_primary_color'] ?? '#F92A00',
            'brand_accent_color' => $settings['brand_accent_color'] ?? '#111827',

            // Banking & Settlement Accounts
            'bank_name' => $settings['bank_name'] ?? '',
            'bank_branch' => $settings['bank_branch'] ?? '',
            'bank_account_name' => $settings['bank_account_name'] ?? '',
            'bank_account_no' => $settings['bank_account_no'] ?? '',
            'bank_swift_code' => $settings['bank_swift_code'] ?? '',

            // Authorized Executive Signatories
            'director_name' => $settings['director_name'] ?? '',
            'accountant_name' => $settings['accountant_name'] ?? '',
            'operations_head' => $settings['operations_head'] ?? '',

            // Localization & Defaults
            'currency' => $company->currency ?? ($settings['currency'] ?? 'LKR'),
            'currency_symbol' => $settings['currency_symbol'] ?? 'Rs.',
            'timezone' => $company->timezone ?? ($settings['timezone'] ?? 'Asia/Colombo'),

            // Enterprise Hierarchy Metrics
            'branches_count' => $branchesCount,
            'warehouses_count' => $warehousesCount,
            'vehicles_count' => $vehiclesCount,
            'shop_gps' => $shopGps,
        ]);
    }

    public function uploadCompanyMedia(Request $request)
    {
        Gate::authorize('settings.update');

        $validated = $request->validate([
            'file' => 'required|file|image|mimes:png,jpg,jpeg,webp|max:4096',
            'type' => 'required|string|in:company_logo,company_seal',
        ]);

        $file = $request->file('file');
        $type = $validated['type'];
        $ext = strtolower($file->extension() ?: $file->getClientOriginalExtension() ?: 'png');
        $filename = $type . '_' . time() . '_' . Str::random(8) . '.' . $ext;

        // Clean up any previously uploaded branding media file for this slot
        $previousValue = (string) DB::table('system_settings')->where('key', $type)->value('value');
        $prefix = '/api/v1/company-profile/media/';
        if (str_starts_with($previousValue, $prefix)) {
            $oldName = basename(substr($previousValue, strlen($prefix)));
            if (preg_match('/^[A-Za-z0-9_]+\.(png|jpe?g|webp)$/i', $oldName)) {
                Storage::disk('local')->delete('company-branding/' . $oldName);
            }
        }

        Storage::disk('local')->putFileAs('company-branding', $file, $filename);
        $url = $prefix . $filename;

        DB::table('system_settings')->updateOrInsert(
            ['key' => $type],
            ['value' => $url, 'updated_at' => now(), 'created_at' => now()]
        );

        return response()->json([
            'type' => $type,
            'url' => $url,
            'filename' => $file->getClientOriginalName(),
        ], 201);
    }

    public function showCompanyMedia(string $filename)
    {
        if (! preg_match('/^[A-Za-z0-9_]+\.(png|jpe?g|webp)$/i', $filename)) {
            abort(404);
        }

        $relativePath = 'company-branding/' . $filename;
        if (! Storage::disk('local')->exists($relativePath)) {
            abort(404);
        }

        return Storage::disk('local')->response($relativePath, $filename, [
            'Cache-Control' => 'public, max-age=86400',
        ]);
    }

    public function saveCompanyProfile(Request $request)
    {
        Gate::authorize('settings.update');

        $validated = $request->validate([
            'company_legal_name' => 'required|string|max:255',
            'company_display_name' => 'required|string|max:255',
            'trade_name' => 'nullable|string|max:255',
            'registration_number' => 'required|string|max:100',
            'tax_number' => 'nullable|string|max:100',
            'business_type' => 'nullable|string|max:150',
            'incorporation_date' => 'nullable|string|max:50',

            'official_hotline' => 'required|string|max:50',
            'support_phone' => 'nullable|string|max:100',
            'company_email' => 'required|email|max:255',
            'billing_email' => 'nullable|email|max:255',
            'official_website' => 'nullable|string|max:255',

            'head_office_address' => 'required|string|max:1000',
            'head_office_city' => 'nullable|string|max:100',
            'head_office_postal_code' => 'nullable|string|max:20',
            'head_office_country' => 'nullable|string|max:100',

            'company_logo' => 'nullable|string',
            'company_seal' => 'nullable|string',
            'receipt_subtitle' => 'nullable|string|max:255',
            'receipt_footer_note' => 'nullable|string|max:2000',
            'brand_primary_color' => 'nullable|string|max:30',
            'brand_accent_color' => 'nullable|string|max:30',

            'bank_name' => 'nullable|string|max:150',
            'bank_branch' => 'nullable|string|max:150',
            'bank_account_name' => 'nullable|string|max:255',
            'bank_account_no' => 'nullable|string|max:100',
            'bank_swift_code' => 'nullable|string|max:50',

            'director_name' => 'nullable|string|max:255',
            'accountant_name' => 'nullable|string|max:255',
            'operations_head' => 'nullable|string|max:255',

            'currency' => 'nullable|string|max:10',
            'currency_symbol' => 'nullable|string|max:10',
            'timezone' => 'nullable|string|max:100',
            'shop_gps' => 'nullable|array',
        ]);

        DB::transaction(function () use ($validated) {
            $keysMap = [
                'company_legal_name',
                'company_display_name',
                'trade_name',
                'business_type',
                'incorporation_date',
                'official_hotline',
                'support_phone',
                'company_email',
                'billing_email',
                'official_website',
                'head_office_address',
                'head_office_city',
                'head_office_postal_code',
                'head_office_country',
                'company_logo',
                'company_seal',
                'receipt_subtitle',
                'receipt_footer_note',
                'brand_primary_color',
                'brand_accent_color',
                'bank_name',
                'bank_branch',
                'bank_account_name',
                'bank_account_no',
                'bank_swift_code',
                'director_name',
                'accountant_name',
                'operations_head',
                'currency',
                'currency_symbol',
                'timezone',
            ];

            foreach ($keysMap as $k) {
                if (array_key_exists($k, $validated)) {
                    DB::table('system_settings')->updateOrInsert(
                        ['key' => $k],
                        ['value' => (string) ($validated[$k] ?? ''), 'updated_at' => now(), 'created_at' => now()]
                    );
                }
            }

            if (isset($validated['registration_number'])) {
                DB::table('system_settings')->updateOrInsert(
                    ['key' => 'registration_number'],
                    ['value' => $validated['registration_number'], 'updated_at' => now(), 'created_at' => now()]
                );
            }

            if (isset($validated['tax_number'])) {
                DB::table('system_settings')->updateOrInsert(
                    ['key' => 'vat_tin_no'],
                    ['value' => $validated['tax_number'], 'updated_at' => now(), 'created_at' => now()]
                );
            }

            if (isset($validated['shop_gps']) && is_array($validated['shop_gps'])) {
                DB::table('system_settings')->updateOrInsert(
                    ['key' => 'shop_gps'],
                    ['value' => json_encode($validated['shop_gps'], JSON_THROW_ON_ERROR), 'updated_at' => now(), 'created_at' => now()]
                );
            }

            // Sync with companies table (record #1)
            $company = DB::table('companies')->first();
            $companyData = [
                'name' => $validated['company_legal_name'] ?? $validated['company_display_name'],
                'registration_number' => $validated['registration_number'],
                'tax_number' => $validated['tax_number'] ?? '',
                'phone' => $validated['official_hotline'],
                'email' => $validated['company_email'],
                'address' => $validated['head_office_address'],
                'currency' => $validated['currency'] ?? 'LKR',
                'timezone' => $validated['timezone'] ?? 'Asia/Colombo',
                'updated_at' => now(),
            ];

            if ($company) {
                DB::table('companies')->where('id', $company->id)->update($companyData);
            } else {
                $companyData['created_at'] = now();
                DB::table('companies')->insert($companyData);
            }
        });

        return $this->getCompanyProfile($request);
    }
}
