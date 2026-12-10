<?php

use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\PermissionRegistrar;

/** Cashiers give discounts up to the branch limit too (above it a manager approves). */
return new class extends Migration
{
    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Role::where('name', 'cashier')->where('guard_name', 'api')->first()?->givePermissionTo('sales:discount');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Role::where('name', 'cashier')->where('guard_name', 'api')->first()?->revokePermissionTo('sales:discount');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
