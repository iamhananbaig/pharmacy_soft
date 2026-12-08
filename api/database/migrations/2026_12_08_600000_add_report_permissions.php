<?php

use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/** Report permissions for roles that already exist (fresh installs: the seeder). */
return new class extends Migration
{
    private const GRANTS = [
        'admin' => ['reports:view', 'reports:all-branches'],
        'branch-manager' => ['reports:view'],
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
