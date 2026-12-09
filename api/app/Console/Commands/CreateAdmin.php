<?php

namespace App\Console\Commands;

use App\Models\Role;
use App\Models\User;
use App\Support\Activity;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * The first super-admin on a new server, or a way back in when locked out: creates the
 * account, or makes an existing one an active super-admin with a new password (and signs
 * it out everywhere). The password is typed at the prompt, never passed on the command line.
 */
#[Signature('app:create-admin {email} {--name=Administrator}')]
#[Description('Create a super-admin (or reset an existing account to an active super-admin) with a password typed at the prompt')]
class CreateAdmin extends Command
{
    public function handle(): int
    {
        $email = strtolower(trim((string) $this->argument('email')));
        $password = (string) $this->secret('Password (at least 8 characters)');

        $validator = Validator::make(
            ['email' => $email, 'password' => $password],
            ['email' => ['required', 'email'], 'password' => ['required', 'string', 'min:8']],
        );
        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }
        if (! Role::where('name', User::SUPER_ADMIN)->exists()) {
            $this->error('Roles are missing. Run: php artisan db:seed --class=RolesAndPermissionSeeder --force');

            return self::FAILURE;
        }

        [$user, $existed] = DB::transaction(function () use ($email, $password) {
            $user = User::firstOrNew(['email' => $email]);
            $existed = $user->exists;
            $user->fill(['name' => $user->name ?: $this->option('name'), 'password' => $password, 'is_active' => true])->save();
            if (! $user->hasRole(User::SUPER_ADMIN)) {
                $user->assignRole(User::SUPER_ADMIN);
            }
            if ($existed) {
                $user->signOutEverywhere();
            }
            Activity::log($existed ? 'user.admin-reset' : 'user.admin-created',
                ($existed ? 'Reset ' : 'Created ')."super-admin {$user->email} from the server console", $user);

            return [$user, $existed];
        });

        $this->info(($existed ? 'Updated' : 'Created')." super-admin {$user->email}.");

        return self::SUCCESS;
    }
}
