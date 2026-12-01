<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

class BranchAccess
{
    public static function query(Builder $query, User $user): Builder
    {
        return $user->hasRole('Super Administrator') ? $query : $query->whereIn('branch_id', $user->branches()->select('branches.id'));
    }

    public static function ensure(User $user, int $branchId): void
    {
        abort_unless($user->active && ($user->hasRole('Super Administrator') || $user->branches()->whereKey($branchId)->exists()), 403, 'Branch access denied.');
    }
}
