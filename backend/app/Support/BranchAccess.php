<?php

namespace App\Support;

use App\Models\Branch;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

class BranchAccess
{
    public static function allows(User $user, int $branchId): bool
    {
        return $user->active && ($user->hasRole('Super Administrator') || $user->branches()->whereKey($branchId)->exists());
    }

    public static function sameCompanyEligible(User $user, int $targetBranchId, int $recordBranchId): bool
    {
        if ($targetBranchId === $recordBranchId) {
            return true;
        }
        if (! self::allows($user, $recordBranchId)) {
            return false;
        }

        $companies = Branch::whereIn('id', [$targetBranchId, $recordBranchId])->pluck('company_id', 'id');
        $targetCompany = $companies->get($targetBranchId);
        $recordCompany = $companies->get($recordBranchId);

        return $targetCompany !== null && $targetCompany === $recordCompany;
    }

    public static function query(Builder $query, User $user): Builder
    {
        return $user->hasRole('Super Administrator')
            ? $query
            : $query->whereIn($query->getModel()->qualifyColumn('branch_id'), $user->branches()->select('branches.id'));
    }

    public static function ensure(User $user, int $branchId): void
    {
        abort_unless(self::allows($user, $branchId), 403, 'Branch access denied.');
    }
}
