<?php

namespace Tests\Feature;

use Tests\TestCase;

class AuthTest extends TestCase
{
    private function refreshWith(?string $cookie)
    {
        // JSON test requests only send cookies with credentials, like a browser's `withCredentials`.
        return $this->withCredentials()->withUnencryptedCookie('refresh_token', (string) $cookie)->postJson('/api/v1/auth/refresh');
    }

    public function test_web_login_returns_access_token_and_sets_httponly_refresh_cookie(): void
    {
        $res = $this->login('admin@test.local');
        $res->assertJsonStructure(['access_token', 'expires_in', 'user' => ['roles', 'permissions', 'branches', 'all_branches']])
            ->assertJsonMissingPath('refresh_token')
            ->assertJsonPath('user.all_branches', true);

        $cookie = $res->getCookie('refresh_token', false);
        $this->assertNotNull($cookie);
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame('strict', $cookie->getSameSite());
        $this->assertSame('/api/v1/auth', $cookie->getPath());
    }

    public function test_bad_credentials_give_422_in_laravel_shape(): void
    {
        $this->postJson('/api/v1/auth/login', ['email' => 'admin@test.local', 'password' => 'nope'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'These credentials do not match our records.')
            ->assertJsonValidationErrors('email');
    }

    public function test_login_validates_input(): void
    {
        $this->postJson('/api/v1/auth/login', ['email' => 'not-an-email'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['email', 'password']);
    }

    public function test_routes_need_a_valid_token(): void
    {
        $this->getJson('/api/v1/auth/me')->assertUnauthorized()->assertJsonPath('message', 'Unauthenticated.');
        $this->getJson('/api/v1/auth/me', ['Authorization' => 'Bearer garbage'])->assertUnauthorized();
        $this->getJson('/api/v1/auth/me', $this->admin())
            ->assertOk()
            ->assertJsonPath('all_branches', true)
            ->assertJsonCount(3, 'branches');
    }

    public function test_refresh_rotates_the_cookie_and_detects_reuse(): void
    {
        $first = $this->refreshCookie($this->login('admin@test.local'));

        $r1 = $this->refreshWith($first)->assertOk()->assertJsonStructure(['access_token']);
        $second = $this->refreshCookie($r1);
        $this->assertNotSame($first, $second);

        // Replaying the rotated token revokes the whole session…
        $this->refreshWith($first)->assertUnauthorized();
        // …so the newest token no longer works either.
        $this->refreshWith($second)->assertUnauthorized();
        $this->assertDatabaseHas('activity_logs', ['action' => 'auth.refresh-reuse']);
    }

    public function test_android_gets_the_refresh_token_in_the_body(): void
    {
        $login = $this->login('admin@test.local', android: true);
        $token = $login->json('refresh_token');
        $this->assertNotEmpty($token);
        $this->assertNull($login->getCookie('refresh_token', false));

        $res = $this->postJson('/api/v1/auth/refresh', ['refresh_token' => $token], ['X-Client' => 'android'])->assertOk();
        $this->assertNotEmpty($res->json('refresh_token'));
        $this->assertNotSame($token, $res->json('refresh_token'));
    }

    public function test_logout_revokes_the_sessions_refresh_token(): void
    {
        $login = $this->login('admin@test.local');
        $this->postJson('/api/v1/auth/logout', [], $this->bearer($login->json('access_token')))->assertNoContent();
        $this->refreshWith($this->refreshCookie($login))->assertUnauthorized();
    }

    public function test_password_change_signs_out_other_sessions_but_keeps_this_one(): void
    {
        $user = $this->makeUser(['cashier']);
        $other = $this->login($user['email'], 'password1')->json('access_token');

        $res = $this->putJson('/api/v1/auth/password', [
            'current_password' => 'password1', 'password' => 'password2', 'password_confirmation' => 'password2',
        ], $this->bearer($user['token']))->assertOk();

        $this->getJson('/api/v1/auth/me', $this->bearer($other))->assertUnauthorized();
        $this->getJson('/api/v1/auth/me', $this->bearer($user['token']))->assertUnauthorized();
        $this->getJson('/api/v1/auth/me', $this->bearer($res->json('access_token')))->assertOk();
        $this->login($user['email'], 'password2');
    }

    public function test_password_change_checks_current_password_and_confirmation(): void
    {
        $user = $this->makeUser(['cashier']);
        $this->putJson('/api/v1/auth/password', ['current_password' => 'nope', 'password' => 'password2', 'password_confirmation' => 'password2'], $this->bearer($user['token']))
            ->assertStatus(422)->assertJsonValidationErrors('current_password');
        $this->putJson('/api/v1/auth/password', ['current_password' => 'password1', 'password' => 'password2', 'password_confirmation' => 'password3'], $this->bearer($user['token']))
            ->assertStatus(422)->assertJsonValidationErrors('password');
    }

    public function test_lists_and_revokes_own_sessions(): void
    {
        $user = $this->makeUser(['cashier']);
        $second = $this->login($user['email'], 'password1');

        $list = $this->getJson('/api/v1/auth/sessions', $this->bearer($user['token']))->assertOk()->assertJsonCount(2);
        $other = collect($list->json())->firstWhere('current', false);
        $this->deleteJson("/api/v1/auth/sessions/{$other['id']}", [], $this->bearer($user['token']))->assertNoContent();
        $this->refreshWith($this->refreshCookie($second))->assertUnauthorized();
    }
}
