<?php

use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/**
 * Purchasing permissions for databases whose roles already exist (the seeder only sets up
 * roles it creates). Fresh installs get the same through RolesAndPermissionSeeder.
 */
return new class extends Migration
{
    private const GRANTS = [
        'admin' => ['purchases:view', 'purchases:order', 'purchases:receive', 'purchases:return', 'suppliers:ledger', 'suppliers:payments'],
        'branch-manager' => ['purchases:view', 'purchases:order', 'purchases:receive', 'purchases:return', 'suppliers:ledger', 'suppliers:payments'],
        'pharmacist' => ['purchases:view', 'purchases:receive'],
        'store-keeper' => ['purchases:view', 'purchases:order', 'purchases:receive', 'purchases:return'],
    ];

    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        foreach (self::GRANTS['admin'] as $name) {
            Permission::findOrCreate($name, 'api');
        }
        foreach (self::GRANTS as $roleName => $permissions) {
            Role::where('name', $roleName)->where('guard_name', 'api')->first()?->givePermissionTo($permissions);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::whereIn('name', self::GRANTS['admin'])->where('guard_name', 'api')->get()->each->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
