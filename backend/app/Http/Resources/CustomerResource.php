<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CustomerResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $user = $request->user();
        $canViewNic = $user && ($user->hasRole('Super Administrator') || $user->hasPermissionTo('customers.view_nic'));

        return [
            'id' => $this->id,
            'code' => $this->code,
            'name' => $this->name,
            'phone' => $this->phone,
            'email' => $this->email,
            'address' => $this->address,
            'identity_number' => $canViewNic ? $this->identity_number : null,
            'blocked' => $this->blocked,
            'active' => $this->active,
            'sms_consent' => $this->sms_consent,
            'birthday_sms_consent' => $this->birthday_sms_consent,
            'date_of_birth' => $this->date_of_birth,
            'employer' => $this->employer,
            'monthly_income' => $this->monthly_income,
            'guarantor_name' => $this->guarantor_name,
            'guarantor_nic' => $canViewNic ? $this->guarantor_nic : null,
            'guarantor_phone' => $this->guarantor_phone,
            'guarantor_relation' => $this->guarantor_relation,
            'guarantor_address' => $this->guarantor_address,
            'credit_limit' => $this->credit_limit,
            'credit_score' => $this->credit_score,
            'branch_id' => $this->branch_id,
            'branch_name' => $this->whenLoaded('branch', fn() => $this->branch?->name),
        ];
    }
}