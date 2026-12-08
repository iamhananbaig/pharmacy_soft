<?php

use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/** Sales and customer permissions for roles that already exist (fresh installs: the seeder). */
return new class extends Migration
{
    private const ALL = [
        'sales:create', 'sales:view', 'sales:discount', 'sales:discount-override', 'sales:return', 'sales:void-approve', 'cash:close',
        'customers:view', 'customers:manage', 'customers:payments', 'customers:credit-override',
    ];

    private const GRANTS = [
        'admin' => self::ALL,
        'branch-manager' => self::ALL,
        'pharmacist' => ['sales:create', 'sales:discount', 'sales:return', 'customers:view'],
        'cashier' => ['sales:create', 'customers:view'],
    ];

    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        foreach (self::ALL as $name) {
            Permission::findOrCreate($name, 'api');
        }
        foreach (self::GRANTS as $roleName => $permissions) {
            Role::where('name', $roleName)->where('guard_name', 'api')->first()?->givePermissionTo($permissions);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::whereIn('name', self::ALL)->where('guard_name', 'api')->get()->each->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
