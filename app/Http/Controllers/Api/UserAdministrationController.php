<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

class UserAdministrationController extends Controller
{
    public function index(Request $request)
    {
        $actor = $request->user();
        $allowedCompanyIds = $actor->is_group_admin
            ? null
            : $actor->companies()->pluck('companies.id')->all();

        $perPage = max(1, min(100, $request->integer('per_page', 15)));

        $users = User::with('roles:id,name')->with('companies:id,name,code')
            ->where('group_id', $actor->group_id)
            ->when($allowedCompanyIds !== null, fn ($query) => $query
                ->where('is_group_admin', false)
                ->whereHas('companies', fn ($companies) => $companies->whereIn('companies.id', $allowedCompanyIds)))
            ->when($request->search, fn ($query, $search) => $query->where(
                fn ($nested) => $nested->where('name', 'like', "%{$search}%")->orWhere('email', 'like', "%{$search}%")
            ))
            ->orderBy('name')
            ->paginate($perPage);

        return $this->ok($users);
    }

    public function roles()
    {
        return $this->ok(Role::with('permissions:id,name')->where('guard_name', 'sanctum')->orderBy('name')->get());
    }

    public function store(Request $request)
    {
        $actor = $request->user();
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'confirmed', Password::min(8)->letters()->numbers()],
            'role' => ['required', Rule::exists('roles', 'name')->where('guard_name', 'sanctum')],
            'is_active' => ['required', 'boolean'],
            'company_ids' => ['required', 'array', 'min:1'],
            'company_ids.*' => ['integer', $this->companyRule($actor)],
        ]);

        if ($data['role'] === 'Administrator' && ! $actor->hasRole('Administrator') && ! $actor->is_group_admin) {
            throw ValidationException::withMessages(['role' => 'Only an Administrator can assign the Administrator role.']);
        }

        $user = User::create([
            'group_id' => $actor->group_id,
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => $data['password'],
            'is_active' => $data['is_active'],
        ]);
        $user->assignRole(Role::where('name', $data['role'])->where('guard_name', 'sanctum')->firstOrFail());
        $user->companies()->sync($data['company_ids']);

        return $this->ok($user->load('roles:id,name', 'companies:id,name,code'), 'User created successfully.', 201);
    }

    public function update(Request $request, User $user)
    {
        $actor = $request->user();
        abort_unless($user->group_id === $actor->group_id, 403);
        abort_if($user->is_group_admin && ! $actor->is_group_admin, 403, 'Only a group administrator can modify a group administrator account.');

        if (! $actor->is_group_admin) {
            $actorCompanyIds = $actor->companies()->pluck('companies.id')->all();
            $sharesCompany = $user->companies()->whereIn('companies.id', $actorCompanyIds)->exists();
            abort_unless($sharesCompany, 403, 'You can only manage users within your assigned companies.');
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user)],
            'password' => ['nullable', 'confirmed', Password::min(8)->letters()->numbers()],
            'role' => ['required', Rule::exists('roles', 'name')->where('guard_name', 'sanctum')],
            'is_active' => ['required', 'boolean'],
            'company_ids' => ['required', 'array', 'min:1'],
            'company_ids.*' => ['integer', $this->companyRule($actor)],
        ]);

        if ($data['role'] === 'Administrator' && ! $actor->hasRole('Administrator') && ! $actor->is_group_admin) {
            throw ValidationException::withMessages(['role' => 'Only an Administrator can assign the Administrator role.']);
        }

        if ($actor->is($user) && ! $data['is_active']) {
            throw ValidationException::withMessages(['is_active' => 'You cannot deactivate your own account.']);
        }

        $removingAdminAccess = $user->is_active
            && $user->hasRole('Administrator')
            && ($data['role'] !== 'Administrator' || ! $data['is_active']);

        if ($removingAdminAccess) {
            $activeAdminCount = User::where('group_id', $actor->group_id)
                ->where('is_active', true)
                ->role('Administrator')
                ->count();
            if ($activeAdminCount <= 1) {
                throw ValidationException::withMessages(['role' => 'At least one active Administrator account is required.']);
            }
        }

        $user->update([
            'name' => $data['name'],
            'email' => $data['email'],
            'is_active' => $data['is_active'],
            ...(! empty($data['password']) ? ['password' => $data['password']] : []),
        ]);
        $user->syncRoles([Role::where('name', $data['role'])->where('guard_name', 'sanctum')->firstOrFail()]);
        if ($actor->is_group_admin) {
            $user->companies()->sync($data['company_ids']);
        } else {
            // Preserve assignments to companies outside the non-group-admin actor's visibility
            $actorCompanyIds = $actor->companies()->pluck('companies.id')->all();
            $otherCompanyIds = $user->companies()->whereNotIn('companies.id', $actorCompanyIds)->pluck('companies.id')->all();
            $user->companies()->sync(array_values(array_unique(array_merge($otherCompanyIds, $data['company_ids']))));
        }

        if (! $user->is_active) {
            $user->tokens()->delete();
        }

        return $this->ok($user->fresh()->load('roles:id,name', 'companies:id,name,code'), 'User updated successfully.');
    }

    private function companyRule(User $actor)
    {
        $rule = Rule::exists('companies', 'id')->where('group_id', $actor->group_id);
        if (! $actor->is_group_admin) {
            $allowedIds = $actor->companies()->pluck('companies.id')->all();
            $rule->whereIn('id', $allowedIds ?: [-1]);
        }

        return $rule;
    }

    private function ok($data, string $message = 'Users retrieved successfully.', int $status = 200)
    {
        return response()->json(['success' => true, 'message' => $message, 'data' => $data], $status);
    }
}
