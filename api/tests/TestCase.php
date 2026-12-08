<?php

namespace Tests;

use App\Models\Branch;
use App\Models\User;
use Database\Seeders\RolesAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * Feature tests run against MySQL (`pharmacy_test`). Each test starts with roles &
 * permissions, a super-admin and three branches (BR1–BR3).
 */
abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected string $adminToken;

    /** @var array<string, Branch> keyed by code */
    protected array $branches = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionSeeder::class);
        $this->admin = User::create(['name' => 'Admin', 'email' => 'admin@test.local', 'password' => 'password']);
        $this->admin->assignRole(User::SUPER_ADMIN);
        foreach (['BR1', 'BR2', 'BR3'] as $code) {
            $this->branches[$code] = Branch::create(['code' => $code, 'name' => "Branch {$code}"]);
        }
        $this->adminToken = $this->login('admin@test.local')->json('access_token');
    }

    /** Guards cache the user; every request must authenticate afresh, like production. */
    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        $this->app['auth']->forgetGuards();

        return parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
    }

    protected function login(string $email, string $password = 'password', bool $android = false): TestResponse
    {
        return $this->postJson('/api/v1/auth/login', compact('email', 'password'), $android ? $this->androidHeaders() : [])
            ->assertOk();
    }

    /** What the Android app sends with every request. */
    protected function androidHeaders(string $deviceId = 'test-device-1', string $version = '1.0'): array
    {
        return ['X-Client' => 'android', 'X-Device-Id' => $deviceId, 'X-App-Version' => $version, 'X-Device-Model' => 'Sunmi V2'];
    }

    protected function bearer(string $token, ?Branch $branch = null): array
    {
        return array_filter([
            'Authorization' => "Bearer {$token}",
            'X-Branch-Id' => $branch?->id,
        ]);
    }

    protected function admin(?Branch $branch = null): array
    {
        return $this->bearer($this->adminToken, $branch);
    }

    /** Creates a user through the API (as admin) and signs them in. @return array{id: int, email: string, token: string} */
    protected function makeUser(array $roles = [], array $branchCodes = []): array
    {
        $email = Str::lower(Str::random(10)).'@test.local';
        $id = $this->postJson('/api/v1/users', [
            'name' => 'Test User',
            'email' => $email,
            'password' => 'password1',
            'roles' => $roles,
            'branch_ids' => array_map(fn ($c) => $this->branches[$c]->id, $branchCodes),
        ], $this->admin())->assertCreated()->json('id');

        return ['id' => $id, 'email' => $email, 'token' => $this->login($email, 'password1')->json('access_token')];
    }

    protected function refreshCookie(TestResponse $response): ?string
    {
        return $response->getCookie('refresh_token', false)?->getValue();
    }
}
