<?php

namespace Tests\Feature;

use App\Models\Device;
use Tests\TestCase;

class DevicesTest extends TestCase
{
    public function test_the_app_registers_its_device_on_sign_in(): void
    {
        $login = $this->login('admin@test.local', android: true);
        $device = Device::where('uuid', 'test-device-1')->firstOrFail();
        $this->assertSame('Sunmi V2', $device->name);
        $this->assertSame('1.0', $device->app_version);
        $this->assertSame($this->admin->id, $device->last_user_id);
        $login->assertJsonPath('device.id', $device->id)->assertJsonPath('device.branch_id', null);
        $this->assertDatabaseHas('refresh_tokens', ['device_id' => $device->id, 'client' => 'android']);

        // Signing in again on the same phone reuses the row.
        $this->login('admin@test.local', android: true);
        $this->assertSame(1, Device::count());

        // Without a device id the app is told to update.
        $this->postJson('/api/v1/auth/login', ['email' => 'admin@test.local', 'password' => 'password'], ['X-Client' => 'android'])
            ->assertUnprocessable()->assertJsonValidationErrors('device');
    }

    public function test_blocking_a_device_signs_it_out_and_keeps_it_out(): void
    {
        $login = $this->login('admin@test.local', android: true);
        $device = Device::firstOrFail();
        $headers = [...$this->androidHeaders(), 'Authorization' => 'Bearer '.$login->json('access_token')];
        $this->getJson('/api/v1/auth/me', $headers)->assertOk();

        $this->putJson("/api/v1/devices/{$device->id}", ['is_active' => false], $this->admin())->assertOk()->assertJsonPath('is_active', false);
        $this->assertDatabaseHas('activity_logs', ['action' => 'device.blocked']);

        $this->getJson('/api/v1/auth/me', $headers)->assertForbidden()->assertJsonPath('code', 'device_blocked');
        $this->postJson('/api/v1/auth/refresh', ['refresh_token' => $login->json('refresh_token')], $this->androidHeaders())->assertForbidden();
        $this->postJson('/api/v1/auth/login', ['email' => 'admin@test.local', 'password' => 'password'], $this->androidHeaders())
            ->assertForbidden()->assertJsonPath('code', 'device_blocked');
        // The refresh token itself is revoked too (even sent without the device header).
        $this->postJson('/api/v1/auth/refresh', ['refresh_token' => $login->json('refresh_token')], ['X-Client' => 'android'])->assertUnauthorized();

        // Unblocked: signing in works again. Other phones were never affected.
        $this->putJson("/api/v1/devices/{$device->id}", ['is_active' => true], $this->admin())->assertOk();
        $this->login('admin@test.local', android: true);
        $this->postJson('/api/v1/auth/login', ['email' => 'admin@test.local', 'password' => 'password'], $this->androidHeaders('other-phone'))->assertOk();
    }

    public function test_a_device_locked_to_a_branch_only_works_there(): void
    {
        $this->login('admin@test.local', android: true);
        $device = Device::firstOrFail();
        $this->putJson("/api/v1/devices/{$device->id}", ['branch_id' => $this->branches['BR1']->id, 'name' => 'Counter 1 phone'], $this->admin())
            ->assertOk()->assertJsonPath('branch.code', 'BR1')->assertJsonPath('name', 'Counter 1 phone');

        $token = $this->login('admin@test.local', android: true)->assertJsonPath('device.branch_id', $this->branches['BR1']->id)->json('access_token');
        $h = fn ($code) => [...$this->androidHeaders(), ...$this->bearer($token, $this->branches[$code])];
        $this->getJson('/api/v1/stock/alerts', $h('BR1'))->assertOk();
        $this->getJson('/api/v1/stock/alerts', $h('BR2'))->assertForbidden();

        // A cashier of another branch can't sign in on it.
        $cashier = $this->makeUser(['cashier'], ['BR2']);
        $this->postJson('/api/v1/auth/login', ['email' => $cashier['email'], 'password' => 'password1'], $this->androidHeaders())->assertForbidden();
        // The web app isn't affected by device locks.
        $this->getJson('/api/v1/stock/alerts', $this->admin($this->branches['BR2']))->assertOk();
    }

    public function test_old_app_versions_must_update(): void
    {
        $this->putJson('/api/v1/settings/android', [
            'min_version' => '1.2', 'latest_version' => '1.3', 'download_url' => 'https://example.com/pharmacy-pos-1.3.apk', 'sha256' => str_repeat('a', 64), 'notes' => 'Faster search',
        ], $this->admin())->assertOk();

        $this->postJson('/api/v1/auth/login', ['email' => 'admin@test.local', 'password' => 'password'], $this->androidHeaders(version: '1.1'))
            ->assertStatus(426)->assertJsonPath('code', 'upgrade_required')->assertJsonPath('download_url', 'https://example.com/pharmacy-pos-1.3.apk');
        $this->postJson('/api/v1/auth/login', ['email' => 'admin@test.local', 'password' => 'password'], $this->androidHeaders(version: '1.10'))->assertOk();

        // The update info is public, and isn't blocked by the version gate.
        $this->getJson('/api/v1/app/android', $this->androidHeaders(version: '1.0'))->assertOk()
            ->assertJsonPath('latest_version', '1.3')->assertJsonPath('min_version', '1.2')->assertJsonPath('notes', 'Faster search');
        // The web app is never gated.
        $this->getJson('/api/v1/auth/me', $this->admin())->assertOk();
    }

    public function test_devices_list_needs_the_permission(): void
    {
        $this->login('admin@test.local', android: true);
        $this->getJson('/api/v1/devices', $this->admin())->assertOk()->assertJsonPath('0.model', 'Sunmi V2')->assertJsonPath('0.sessions', 1);
        $manager = $this->makeUser(['branch-manager'], ['BR1']);
        $this->getJson('/api/v1/devices', $this->bearer($manager['token']))->assertForbidden();
    }
}
