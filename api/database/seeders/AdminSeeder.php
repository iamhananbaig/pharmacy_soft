<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;

/** First super-admin from ADMIN_* env vars — only when there are no users yet. */
class AdminSeeder extends Seeder
{
    public function run(): void
    {
        if (User::exists()) {
            return;
        }
        $email = env('ADMIN_EMAIL');
        $password = env('ADMIN_PASSWORD');
        if (! $email || ! $password) {
            $this->command?->warn('No users and no ADMIN_EMAIL/ADMIN_PASSWORD set — skipping the first admin.');

            return;
        }

        $user = User::create([
            'name' => env('ADMIN_NAME', 'Administrator'),
            'email' => strtolower($email),
            'password' => $password,
        ]);
        $user->assignRole(User::SUPER_ADMIN);
        $this->command?->info("Created super-admin {$user->email}");
    }
}
