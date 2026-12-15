<?php

namespace App\Http\Requests;

use App\Models\InstallmentScheme;
use App\Models\InstallmentSchemeVersion;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;

class SaleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('sales.create');
    }

    protected function prepareForValidation(): void
    {
        if ($this->filled('installment_scheme_version_id')) {
            $val = (int) $this->input('installment_scheme_version_id');
            // If the ID isn't directly an installment_scheme_version, resolve it from installment_schemes
            if (! DB::table('installment_scheme_versions')->where('id', $val)->exists()) {
                $latest = DB::table('installment_scheme_versions')
                    ->where('installment_scheme_id', $val)
                    ->orderByDesc('version')
                    ->first();
                if ($latest) {
                    $this->merge(['installment_scheme_version_id' => $latest->id]);
                } else {
                    // If no version exists yet for this scheme, auto-create initial version 1
                    $scheme = InstallmentScheme::find($val);
                    if ($scheme) {
                        $version = InstallmentSchemeVersion::create([
                            'installment_scheme_id' => $scheme->id,
                            'version' => 1,
                            'interest_method' => 'flat',
                            'period_interest_rate' => '1.50',
                            'installments' => 12,
                            'frequency' => 'monthly',
                            'minimum_deposit_percent' => '20.00',
                            'created_by' => $this->user()?->id ?? 1,
                        ]);
                        $this->merge(['installment_scheme_version_id' => $version->id]);
                    }
                }
            }
        }
    }

    public function rules(): array
    {
        return ['inventory_location_id' => 'required|integer|exists:inventory_locations,id', 'customer_id' => 'nullable|integer|exists:customers,id',
            'installment_scheme_version_id' => 'nullable|integer|exists:installment_scheme_versions,id',
            'sale_type' => 'sometimes|nullable|in:cash,wholesale,installment',
            'trip_id' => 'nullable|integer|exists:trips,id',
            'first_due_date' => 'required_with:installment_scheme_version_id|date_format:Y-m-d|after_or_equal:today',
            'idempotency_key' => 'required|uuid', 'items' => 'required|array|min:1|max:100',
            'items.*.product_id' => 'required|integer|exists:products,id', 'items.*.quantity' => 'required|numeric|gt:0|max:100000|decimal:0,3',
            'items.*.is_free_gift' => 'sometimes|nullable|boolean',
            'items.*.promotion_id' => 'sometimes|nullable|integer',
            'items.*.promotion_code' => 'sometimes|nullable|string|max:50',
            'items.*.batch_id' => 'sometimes|nullable|integer|exists:product_batches,id',
            'items.*.batch_number' => 'sometimes|nullable|string|max:80',
            'payments' => 'present|array|max:10', 'payments.*.amount' => 'required|numeric|gt:0|max:99999999|decimal:0,2',
            'guarantor_ids' => 'sometimes|array|max:2', 'guarantor_ids.*' => 'integer|distinct|exists:guarantors,id',
            'order_discount' => 'sometimes|nullable|numeric|min:0|max:99999999|decimal:0,2',
            'tax_rate' => 'sometimes|nullable|numeric|min:0|max:1|decimal:0,4',
            'payments.*.method' => 'required|in:cash,card,bank_transfer,cheque', 'payments.*.external_reference' => 'nullable|string|max:255', 'items.*.discount_percent'=>'sometimes|numeric|between:0,100|decimal:0,4'] + \App\Support\TrackingRules::for('items.*.tracking');
    }
}
