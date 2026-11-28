<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StockRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('inventory.adjust');
    }

    public function rules(): array
    {
        return ['location_id' => 'required|integer|exists:inventory_locations,id', 'destination_id' => 'nullable|integer|different:location_id|exists:inventory_locations,id',
            'product_id' => 'required|integer|exists:products,id', 'quantity' => 'required|numeric|gt:0|max:9999999|decimal:0,3',
            'direction' => 'required|in:in,out', 'reason' => 'required|string|min:5|max:2000', 'idempotency_key' => 'required|uuid'] + \App\Support\TrackingRules::for('tracking');
    }
}
