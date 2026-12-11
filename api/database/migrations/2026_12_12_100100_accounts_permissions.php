<?php

use App\Models\Role;
use App\Support\Permissions;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/** `accounts:*` for admins, and the Accountant role. Branch managers get nothing in Accounts. */
return new class extends Migration
{
    private const PERMISSIONS = ['accounts:view', 'accounts:post', 'accounts:manage'];

    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        foreach (self::PERMISSIONS as $name) {
            Permission::findOrCreate($name, 'api');
        }
        Role::where('name', 'admin')->where('guard_name', 'api')->first()?->givePermissionTo(self::PERMISSIONS);
        if (Role::where('name', 'super-admin')->exists() && ! Role::where('name', 'accountant')->exists()) {
            // An install that already has its roles: add the new one (a fresh one gets it from the seeder).
            $names = Permissions::forRole('accountant');
            foreach ($names as $name) {
                Permission::findOrCreate($name, 'api');
            }
            Role::create(['name' => 'accountant', 'guard_name' => 'api', 'is_system' => true])->syncPermissions($names);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Role::where('name', 'accountant')->where('guard_name', 'api')->delete();
        Permission::whereIn('name', self::PERMISSIONS)->where('guard_name', 'api')->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
