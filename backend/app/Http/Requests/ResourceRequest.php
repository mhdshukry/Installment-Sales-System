<?php

namespace App\Http\Requests;

use App\Support\Resources;
use Illuminate\Foundation\Http\FormRequest;

class ResourceRequest extends FormRequest
{
    public function authorize(): bool
    {
        $definition = Resources::definitions()[$this->route('resource')];

        return $this->user()->can($definition[1].'.'.($this->route('id') ? 'update' : 'create'));
    }

    public function rules(): array
    {
        return Resources::rules($this->route('resource'), $this->route('id') ? (int) $this->route('id') : null);
    }

    public function messages(): array
    {
        if ($this->route('resource') === 'customers') {
            return [
                'identity_number.unique' => 'Customer already exists with this NIC.',
            ];
        }

        return [];
    }
}
