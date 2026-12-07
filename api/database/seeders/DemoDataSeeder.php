<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\User;
use Illuminate\Database\Seeder;

/** Three branches and a few staff for local development. Never runs in production. */
class DemoDataSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->isProduction() || Branch::exists()) {
            return;
        }

        $branches = collect([
            ['code' => 'BR1', 'name' => 'Main Branch'],
            ['code' => 'BR2', 'name' => 'Branch 2'],
            ['code' => 'BR3', 'name' => 'Branch 3'],
        ])->map(fn ($b) => Branch::create($b));

        $staff = [
            ['Areeba Manager', 'manager@pharmacy.local', 'branch-manager', ['BR1']],
            ['Bilal Pharmacist', 'pharmacist@pharmacy.local', 'pharmacist', ['BR1', 'BR2']],
            ['Sana Cashier', 'cashier@pharmacy.local', 'cashier', ['BR3']],
        ];
        foreach ($staff as [$name, $email, $role, $codes]) {
            $user = User::create(['name' => $name, 'email' => $email, 'password' => 'password']);
            $user->assignRole($role);
            $user->branches()->sync($branches->whereIn('code', $codes)->pluck('id'));
        }
    }
}
