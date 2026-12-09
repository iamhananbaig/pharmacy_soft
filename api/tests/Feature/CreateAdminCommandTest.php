<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class CreateAdminCommandTest extends TestCase
{
    public function test_creates_a_super_admin(): void
    {
        $this->artisan('app:create-admin', ['email' => 'Owner@Pharmacy.PK', '--name' => 'Owner'])
            ->expectsQuestion('Password (at least 8 characters)', 'long-enough-1')
            ->expectsOutputToContain('Created super-admin owner@pharmacy.pk')
            ->assertSuccessful();

        $user = User::where('email', 'owner@pharmacy.pk')->firstOrFail();
        $this->assertTrue($user->hasRole(User::SUPER_ADMIN));
        $this->assertTrue(Hash::check('long-enough-1', $user->password));
        $this->assertSame('Owner', $user->name);
    }

    public function test_resets_an_existing_account_and_signs_it_out(): void
    {
        $user = User::create(['name' => 'Locked', 'email' => 'locked@pharmacy.pk', 'password' => 'old-password', 'is_active' => false]);

        $this->artisan('app:create-admin', ['email' => 'locked@pharmacy.pk'])
            ->expectsQuestion('Password (at least 8 characters)', 'new-password-1')
            ->assertSuccessful();

        $user->refresh();
        $this->assertTrue($user->is_active);
        $this->assertTrue($user->hasRole(User::SUPER_ADMIN));
        $this->assertTrue(Hash::check('new-password-1', $user->password));
        $this->assertSame(1, $user->token_version);
        $this->assertSame('Locked', $user->name);
    }

    public function test_refuses_a_short_password(): void
    {
        $this->artisan('app:create-admin', ['email' => 'owner@pharmacy.pk'])
            ->expectsQuestion('Password (at least 8 characters)', 'short')
            ->assertFailed();

        $this->assertFalse(User::where('email', 'owner@pharmacy.pk')->exists());
    }
}
