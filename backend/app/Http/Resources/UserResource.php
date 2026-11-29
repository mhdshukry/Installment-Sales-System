<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class UserResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $user = $request->user();
        $isSelf = $user && $user->id === $this->id;
        $isAdmin = $user && $user->hasRole('Super Administrator');

        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'active' => $this->active,
            'roles' => $this->whenLoaded('roles', fn() => $this->roles->pluck('name')),
            'permissions' => $isSelf || $isAdmin ? $this->whenLoaded('permissions', fn() => $this->permissions->pluck('name')) : [],
            'branches' => $this->whenLoaded('branches', fn() => $this->branches->pluck('id', 'name')),
            // Never expose password hash, remember_token, or two_factor_secret
            'two_factor_enabled' => (bool) $this->two_factor_confirmed_at,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}