<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\RegisterRequest;
use App\Http\Requests\UpdatePasswordRequest;
use App\Models\User;
use App\Rules\PasswordComplexity;
use App\Services\AuditService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use App\Models\Role;
use Spatie\Permission\Models\Permission;

class AdministrationController extends Controller
{
    private function authorizeAdministrator(Request $r): void
    {
        $user = $r->user();
        if (! $user) {
            abort(401, 'Unauthenticated.');
        }

        $authorized = false;
        try {
            $authorized = $user->hasRole('Super Administrator') ||
                $user->hasRole('Company Administrator') ||
                $user->can('users.view') ||
                $user->can('users.create') ||
                $user->can('users.update');
        } catch (\Throwable) {
            $authorized = DB::table('model_has_roles')
                ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
                ->where('model_has_roles.model_id', $user->id)
                ->where('model_has_roles.model_type', get_class($user))
                ->whereIn('roles.name', ['Super Administrator', 'Company Administrator'])
                ->exists();
        }

        abort_unless(
            $authorized,
            403,
            'Security administration requires administrator access.'
        );
    }

    public function users(Request $r)
    {
        $this->authorizeAdministrator($r);

        $query = User::with('roles', 'branches')->orderBy('id');

        if ($r->filled('branch_id')) {
            $bId = $r->integer('branch_id');
            $query->whereHas('branches', fn ($q) => $q->where('branches.id', $bId));
        }

        return $query->paginate($r->integer('per_page', 50));
    }

    public function saveUser(Request $r, ?int $id = null)
    {
        $this->authorizeAdministrator($r);

        if ($r->has('role') && ! $r->has('roles')) {
            $roleVal = (string) $r->input('role');
            // Map legacy or UI role titles to seeded roles if needed
            $roleMap = [
                'Field Sales Officer' => 'Sales Representative',
                'Credit Risk Analyst' => 'Auditor',
                'Admin' => 'Company Administrator',
                'Administrator' => 'Company Administrator',
                'Staff' => 'Cashier',
            ];
            $mappedRole = $roleMap[$roleVal] ?? $roleVal;
            $r->merge(['roles' => [$mappedRole]]);
        }
        if ($r->has('branch_name') && ! $r->has('branch_ids') && ! $r->has('branch_id')) {
            $bId = DB::table('branches')->where('name', $r->input('branch_name'))->value('id');
            if ($bId) {
                $r->merge(['branch_ids' => [$bId]]);
            }
        }
        if ($r->has('branch_id') && ! $r->has('branch_ids')) {
            $r->merge(['branch_ids' => [(int) $r->input('branch_id')]]);
        }
        if (! $id && ! $r->has('active')) {
            $r->merge(['active' => true]);
        }
        if (! $id && ! $r->has('branch_ids')) {
            $firstBranch = DB::table('branches')->value('id');
            $r->merge(['branch_ids' => $firstBranch ? [$firstBranch] : []]);
        }
        if (! $id && ! $r->has('roles')) {
            $r->merge(['roles' => ['Cashier']]);
        }

        $req = $id ? 'sometimes|required' : 'required';
        $present = $id ? 'sometimes|array' : 'present|array';

        $data = $r->validate([
            'name' => "$req|string|max:255",
            'email' => [$req, 'email', 'max:255', Rule::unique('users', 'email')->ignore($id)],
            'password' => [$id ? 'sometimes' : 'required', 'string', new PasswordComplexity()],
            'active' => "$req|boolean",
            'branch_ids' => "$present|max:100",
            'branch_ids.*' => 'integer|distinct|exists:branches,id',
            'roles' => "$present|max:20",
            'roles.*' => ['string', 'distinct', Rule::exists('roles', 'name')->where('guard_name', 'web')],
        ]);

        abort_if($id === $r->user()->id && isset($data['active']) && ! $data['active'], 422, 'Cannot remove your own administrator access.');
        abort_if($id === $r->user()->id && isset($data['roles']) && ! in_array('Super Administrator', $data['roles']), 422, 'Cannot remove your own administrator access.');

        return DB::transaction(function () use ($r, $id, $data) {
            $user = $id ? User::whereKey($id)->lockForUpdate()->firstOrFail() : new User;
            $user->fill(collect($data)->only('name', 'email', 'password')->all());
            if (array_key_exists('active', $data)) {
                $user->active = $data['active'];
            }
            $user->save();
            if (array_key_exists('branch_ids', $data)) {
                $user->branches()->sync($data['branch_ids']);
            }
            if (array_key_exists('roles', $data)) {
                $user->syncRoles($data['roles']);
            }
            if ($id && isset($data['password'])) {
                $user->tokens()->delete();
            }
            app(AuditService::class)->record($r->user()->id, null, 'users.'.($id ? 'update' : 'create'), 'user', $user->id, [
                'roles' => $data['roles'] ?? $user->roles->pluck('name')->all(),
                'branch_ids' => $data['branch_ids'] ?? $user->branches->pluck('id')->all(),
                'active' => $user->active,
            ]);

            return response()->json($user->load('roles', 'branches'), $id ? 200 : 201);
        });
    }

    public function register(RegisterRequest $request, AuditService $audit)
    {
        $data = $request->validated();

        return DB::transaction(function () use ($data, $request, $audit) {
            $deviceName = $request->input('device_name') ?? 'Unknown Device';

            $user = User::create([
                'name' => $data['name'],
                'email' => $data['email'],
                'password' => $data['password'],
                'active' => true,
            ]);

            // Assign default role and branch
            $defaultBranch = DB::table('branches')->value('id');
            if ($defaultBranch) {
                $user->branches()->attach($defaultBranch);
            }
            $user->assignRole('Cashier');

            $accessToken = $user->createToken($deviceName, ['*'], now()->addHours(2));

            $audit->record($user->id, null, 'users.create', 'user', $user->id, ['roles' => ['Cashier']]);

            return response()->json([
                'access_token' => $accessToken->plainTextToken,
                'access_token_type' => 'Bearer',
                'access_token_expires_at' => $accessToken->accessToken->expires_at,
                'user' => $user->load('roles', 'branches'),
            ], 201);
        });
    }

    public function updatePassword(UpdatePasswordRequest $request, AuditService $audit)
    {
        $user = $request->user();
        $data = $request->validated();

        $user->password = $data['password'];
        $user->save();
        $user->tokens()->delete();

        $audit->record($user->id, null, 'auth.password.update', 'user', $user->id);

        return response()->json([
            'message' => 'Password updated successfully. Please log in again.',
        ]);
    }

    public function resetPassword(Request $r, int $id)
    {
        $this->authorizeAdministrator($r);
        $user = User::findOrFail($id);
        $tempPassword = 'Temp#' . bin2hex(random_bytes(4)) . 'A1';
        $user->password = $tempPassword;
        $user->save();
        $user->tokens()->delete();

        app(AuditService::class)->record(
            $r->user()->id,
            null,
            'users.reset_password',
            'user',
            $user->id,
            ['email' => $user->email]
        );

        return response()->json([
            'message' => 'Password reset completed and active sessions revoked.',
            'temporary_password' => $tempPassword,
            'email' => $user->email,
        ]);
    }

    public function destroyUser(Request $r, int $id)
    {
        $this->authorizeAdministrator($r);
        abort_if($id === $r->user()->id, 422, 'Cannot delete your own user account.');
        $user = User::findOrFail($id);
        abort_if($user->hasRole('Super Administrator') && User::role('Super Administrator')->count() <= 1, 422, 'Cannot delete the last Super Administrator.');

        DB::transaction(function () use ($r, $user) {
            $user->tokens()->delete();
            $user->branches()->detach();
            $user->syncRoles([]);
            $user->delete();
            app(AuditService::class)->record($r->user()->id, null, 'users.delete', 'user', $user->id, ['email' => $user->email]);
        });

        return response()->json(['message' => 'User account deleted successfully.']);
    }

    public function roles(Request $r)
    {
        $this->authorizeAdministrator($r);

        return [
            'roles' => Role::with('permissions')
                ->withCount('users')
                ->with(['users' => function ($q) {
                    $q->select('users.id', 'users.name', 'users.email', 'users.active')
                      ->with('branches:id,name,code');
                }])
                ->get(),
            'permissions' => Permission::orderBy('name')->get(),
        ];
    }

    public function showRole(Request $r, int $id)
    {
        $this->authorizeAdministrator($r);

        $role = Role::with(['permissions', 'users' => function ($q) {
            $q->select('users.id', 'users.name', 'users.email', 'users.active')
              ->with('branches:id,name,code');
        }])->withCount('users')->findOrFail($id);

        $allPermissions = Permission::orderBy('name')->get();

        return response()->json([
            'role' => $role,
            'all_permissions' => $allPermissions,
        ]);
    }

    public function saveRole(Request $r, int $id)
    {
        $this->authorizeAdministrator($r);
        $role = Role::findOrFail($id);
        abort_if($role->name === 'Super Administrator', 422, 'The administrator role is managed by deployment provisioning.');
        $data = $r->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255', Rule::unique('roles', 'name')->ignore($id)],
            'permissions' => 'present|array',
            'permissions.*' => ['string', 'distinct', Rule::exists('permissions', 'name')->where('guard_name', 'web')],
        ]);

        return DB::transaction(function () use ($r, $role, $data) {
            if (!empty($data['name']) && $role->name !== 'Company Administrator') {
                $role->name = $data['name'];
                $role->save();
            }
            $role->syncPermissions($data['permissions']);
            app(AuditService::class)->record($r->user()->id, null, 'roles.update', 'role', $role->id, $data);

            return $role->load('permissions', 'users');
        });
    }

    public function createRole(Request $r)
    {
        $this->authorizeAdministrator($r);
        $data = $r->validate(['name' => 'required|string|max:255|unique:roles,name', 'permissions' => 'present|array', 'permissions.*' => ['string', 'distinct', Rule::exists('permissions', 'name')->where('guard_name', 'web')]]);
        return DB::transaction(function () use ($r, $data) {
            $role = Role::create(['name' => $data['name'], 'guard_name' => 'web']);
            $role->syncPermissions($data['permissions']);
            app(AuditService::class)->record($r->user()->id, null, 'roles.create', 'role', $role->id, $data);
            return response()->json($role->load('permissions'), 201);
        });
    }

    public function deleteRole(Request $r, int $id)
    {
        $this->authorizeAdministrator($r);
        return DB::transaction(function () use ($r, $id) {
            $role = Role::whereKey($id)->lockForUpdate()->firstOrFail();
            abort_if($role->name === 'Super Administrator', 422, 'The administrator role cannot be deleted.');
            abort_if($role->users()->exists(), 409, 'Reassign users before deleting this role.');
            app(AuditService::class)->record($r->user()->id, null, 'roles.delete', 'role', $role->id, ['name' => $role->name]);
            $role->delete();
            return response()->noContent();
        });
    }

    public function audit(Request $r)
    {
        abort_unless($r->user()->can('audit.view'), 403);
        $query = DB::table('audit_events');
        if (! $r->user()->hasRole('Super Administrator')) {
            $query->whereIn('branch_id', $r->user()->branches()->select('branches.id'));
        }

        return $query->orderByDesc('id')->paginate(25);
    }
}