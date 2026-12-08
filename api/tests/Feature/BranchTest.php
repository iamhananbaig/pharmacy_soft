<?php

namespace Tests\Feature;

use Tests\TestCase;

class BranchTest extends TestCase
{
    public function test_creates_and_updates_a_branch_with_unique_codes(): void
    {
        $id = $this->postJson('/api/v1/branches', ['code' => 'BR4', 'name' => 'Test Branch'], $this->admin())
            ->assertCreated()->assertJsonPath('type', 'store')->json('id');
        $this->postJson('/api/v1/branches', ['code' => 'BR4', 'name' => 'Again'], $this->admin())
            ->assertStatus(422)->assertJsonValidationErrors('code');
        $this->putJson("/api/v1/branches/{$id}", ['phone' => '042-1234567'], $this->admin())
            ->assertOk()->assertJsonPath('phone', '042-1234567');

        $b = $this->putJson("/api/v1/branches/{$id}", ['opening_date' => '2027-01-15', 'latitude' => 31.5204, 'longitude' => 74.3587], $this->admin())->assertOk();
        $this->assertSame(['2027-01-15', 31.5204, 74.3587], [$b->json('opening_date'), $b->json('latitude'), $b->json('longitude')]);
        $this->putJson("/api/v1/branches/{$id}", ['latitude' => 31.5], $this->admin())->assertStatus(422)->assertJsonValidationErrors('longitude');
        $this->putJson("/api/v1/branches/{$id}", ['latitude' => 95, 'longitude' => 74], $this->admin())->assertStatus(422)->assertJsonValidationErrors('latitude');
        $this->putJson("/api/v1/branches/{$id}", ['latitude' => null, 'longitude' => null, 'opening_date' => null], $this->admin())
            ->assertOk()->assertJsonPath('latitude', null)->assertJsonPath('opening_date', null);
    }

    public function test_branch_scoped_routes_need_x_branch_id_and_access(): void
    {
        $cashier = $this->makeUser(['cashier'], ['BR1']);
        $this->getJson('/api/v1/branches/current', $this->bearer($cashier['token']))->assertStatus(422);
        $this->getJson('/api/v1/branches/current', $this->bearer($cashier['token'], $this->branches['BR1']))
            ->assertOk()->assertJsonPath('code', 'BR1');
        $this->getJson('/api/v1/branches/current', $this->bearer($cashier['token'], $this->branches['BR2']))
            ->assertForbidden()->assertJsonPath('message', 'You do not have access to this branch.');
        $this->getJson('/api/v1/branches/current', ['Authorization' => "Bearer {$cashier['token']}", 'X-Branch-Id' => 99999])
            ->assertStatus(422);
        // branches:all (super-admin / admin) may use any branch
        $this->getJson('/api/v1/branches/current', $this->admin($this->branches['BR2']))->assertJsonPath('code', 'BR2');
    }

    public function test_inactive_branches_are_refused(): void
    {
        $this->branches['BR3']->update(['is_active' => false]);
        $this->getJson('/api/v1/branches/current', $this->admin($this->branches['BR3']))->assertStatus(422);
    }

    public function test_staff_only_see_their_own_branches(): void
    {
        $cashier = $this->makeUser(['cashier'], ['BR3']);
        $this->assertSame(['BR3'], collect($this->getJson('/api/v1/branches', $this->bearer($cashier['token']))->json())->pluck('code')->all());
        $this->assertSame(['BR3'], collect($this->getJson('/api/v1/auth/me', $this->bearer($cashier['token']))->json('branches'))->pluck('code')->all());
    }

    public function test_settings_have_defaults_and_typed_updates(): void
    {
        $this->getJson('/api/v1/settings', $this->admin())->assertJsonPath('general.near_expiry_days', [30, 60, 90]);
        $this->putJson('/api/v1/settings/general', ['pharmacy_name' => 'Shifa Pharmacy'], $this->admin())
            ->assertOk()->assertJsonPath('pharmacy_name', 'Shifa Pharmacy');
        // Clearing a text field (arrives as null after ConvertEmptyStringsToNull) stores ''.
        $this->putJson('/api/v1/settings/general', ['address' => '12 Mall Road', 'phone' => '042-111'], $this->admin())->assertOk();
        $this->putJson('/api/v1/settings/general', ['address' => '', 'phone' => null], $this->admin())
            ->assertOk()->assertJsonPath('address', '')->assertJsonPath('phone', '');
        $this->putJson('/api/v1/settings/general', ['near_expiry_days' => 'soon'], $this->admin())
            ->assertStatus(422)->assertJsonValidationErrors('near_expiry_days');
    }

    public function test_health(): void
    {
        $this->getJson('/api/v1/health')->assertOk()->assertExactJson(['status' => 'ok']);
    }
}
