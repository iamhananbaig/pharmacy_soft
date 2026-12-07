<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Models\Role;
use App\Models\User;
use App\Support\Activity;
use App\Support\Permissions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;

class RoleController extends Controller
{
    public function index()
    {
        return Role::with('permissions')->withCount('users')->orderBy('id')->get()->map(fn (Role $r) => $this->present($r));
    }

    /** Permission catalogue, grouped for the Roles page. */
    public function permissions()
    {
        return collect(Permissions::GROUPS)->map(fn ($items, $group) => [
            'group' => $group,
            'permissions' => collect($items)->map(fn ($description, $name) => compact('name', 'description'))->values(),
        ])->values();
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:50', 'regex:/^[a-z][a-z0-9-]*$/', 'unique:roles,name'],
            'permissions' => ['present', 'array'],
            'permissions.*' => ['string', 'distinct'],
        ], ['name.regex' => 'Role name: lowercase letters, digits and dashes.', 'name.unique' => 'That role already exists.']);
        $permissions = $this->resolvePermissions($data['permissions']);

        $role = DB::transaction(function () use ($data, $permissions) {
            $role = Role::create(['name' => $data['name'], 'guard_name' => 'api']);
            $role->syncPermissions($permissions);
            Activity::log('role.created', "Added role {$role->name}", $role);

            return $role;
        });

        return response()->json($this->present($role->load('permissions')->loadCount('users')), 201);
    }

    public function update(Request $request, Role $role): array
    {
        if ($role->name === User::SUPER_ADMIN) {
            abort(response()->json(['message' => 'The super-admin role always has every permission.'], 403));
        }
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:50', 'regex:/^[a-z][a-z0-9-]*$/', 'unique:roles,name,'.$role->id],
            'permissions' => ['sometimes', 'array'],
            'permissions.*' => ['string', 'distinct'],
        ], ['name.regex' => 'Role name: lowercase letters, digits and dashes.', 'name.unique' => 'That role already exists.']);

        $before = ['name' => $role->name, 'permissions' => $role->permissions->pluck('name')->sort()->values()->all()];
        if (isset($data['name']) && $data['name'] !== $role->name && $role->is_system) {
            throw new BusinessRuleException('Built-in roles cannot be renamed.');
        }

        DB::transaction(function () use ($role, $data, $before) {
            if (isset($data['name'])) {
                $role->update(['name' => $data['name']]);
            }
            if (array_key_exists('permissions', $data)) {
                $role->syncPermissions($this->resolvePermissions($data['permissions']));
            }
            $role->load('permissions');
            $after = ['name' => $role->name, 'permissions' => $role->permissions->pluck('name')->sort()->values()->all()];
            if ($changes = Activity::diff($before, $after)) {
                Activity::log('role.updated', "Changed role {$role->name}", $role, $changes);
            }
        });

        return $this->present($role->loadCount('users'));
    }

    public function destroy(Role $role): JsonResponse
    {
        if ($role->is_system) {
            throw new BusinessRuleException('Built-in roles cannot be deleted.');
        }
        if ($role->users()->exists()) {
            throw new BusinessRuleException('This role is still assigned to staff. Remove it from them first.');
        }
        Activity::log('role.deleted', "Deleted role {$role->name}", $role);
        $role->delete();

        return response()->json(null, 204);
    }

    private function present(Role $role): array
    {
        return [
            'id' => $role->id,
            'name' => $role->name,
            'is_system' => $role->is_system,
            // super-admin implicitly has every permission.
            'all_permissions' => $role->name === User::SUPER_ADMIN,
            'permissions' => $role->permissions->pluck('name')->sort()->values(),
            'users_count' => $role->users_count ?? 0,
        ];
    }

    /** @return string[] */
    private function resolvePermissions(array $names): array
    {
        $missing = array_diff($names, Permission::whereIn('name', $names)->pluck('name')->all());
        if ($missing) {
            throw new BusinessRuleException('Unknown permission: '.implode(', ', $missing), ['permissions' => ['Unknown permission: '.implode(', ', $missing)]]);
        }

        return $names;
    }
}
