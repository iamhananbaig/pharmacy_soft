<?php

namespace Database\Seeders;

use App\Models\Role;
use App\Support\Permissions;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/**
 * Idempotent: creates missing permissions, and creates roles that don't exist yet
 * with their defaults. Existing roles are never changed, so edits made on the Roles
 * page survive re-seeding.
 */
class RolesAndPermissionSeeder extends Seeder
{
    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (Permissions::all() as $name) {
            Permission::findOrCreate($name, 'api');
        }

        foreach (array_keys(Permissions::ROLE_DEFAULTS) as $name) {
            if (Role::where('name', $name)->exists()) {
                continue;
            }
            $role = Role::create(['name' => $name, 'guard_name' => 'api', 'is_system' => true]);
            $role->syncPermissions(Permissions::forRole($name));
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
