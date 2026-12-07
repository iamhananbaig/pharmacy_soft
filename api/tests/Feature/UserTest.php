<?php

namespace Tests\Feature;

use App\Models\Role;
use Tests\TestCase;

class UserTest extends TestCase
{
    public function test_creates_staff_with_roles_and_branches_and_lists_them_paginated(): void
    {
        $this->postJson('/api/v1/users', [
            'name' => 'Nadia', 'email' => 'nadia@test.local', 'password' => 'password1',
            'roles' => ['pharmacist'], 'branch_ids' => [$this->branches['BR1']->id, $this->branches['BR2']->id],
        ], $this->admin())
            ->assertCreated()
            ->assertJsonPath('roles', ['pharmacist'])
            ->assertJsonCount(2, 'branches');

        $this->getJson('/api/v1/users?search=Nadia&per_page=5', $this->admin())
            ->assertOk()
            ->assertJsonPath('current_page', 1)
            ->assertJsonPath('per_page', 5)
            ->assertJsonPath('data.0.email', 'nadia@test.local');
    }

    public function test_rejects_duplicate_emails_and_unknown_roles(): void
    {
        $this->postJson('/api/v1/users', ['name' => 'Dup', 'email' => 'admin@test.local', 'password' => 'password1', 'roles' => []], $this->admin())
            ->assertStatus(422)->assertJsonValidationErrors('email');
        $this->postJson('/api/v1/users', ['name' => 'Xavier', 'email' => 'x@test.local', 'password' => 'password1', 'roles' => ['wizard']], $this->admin())
            ->assertStatus(422)->assertJsonValidationErrors('roles');
    }

    public function test_enforces_permissions(): void
    {
        $cashier = $this->makeUser(['cashier']);
        $this->getJson('/api/v1/users', $this->bearer($cashier['token']))->assertForbidden();
        $this->getJson('/api/v1/activity', $this->bearer($cashier['token']))->assertForbidden();
    }

    public function test_only_a_super_admin_may_grant_or_edit_super_admin(): void
    {
        $admin = $this->makeUser(['admin']);
        $this->postJson('/api/v1/users', ['name' => 'Yasir', 'email' => 'y@test.local', 'password' => 'password1', 'roles' => ['super-admin']], $this->bearer($admin['token']))
            ->assertForbidden();
        $this->putJson("/api/v1/users/{$this->admin->id}", ['name' => 'Hacked'], $this->bearer($admin['token']))
            ->assertForbidden();
    }

    public function test_deactivating_a_user_signs_them_out_immediately(): void
    {
        $user = $this->makeUser(['cashier']);
        $this->getJson('/api/v1/auth/me', $this->bearer($user['token']))->assertOk();
        $this->putJson("/api/v1/users/{$user['id']}", ['is_active' => false], $this->admin())->assertOk();
        $this->getJson('/api/v1/auth/me', $this->bearer($user['token']))->assertUnauthorized();
        $this->postJson('/api/v1/auth/login', ['email' => $user['email'], 'password' => 'password1'])->assertForbidden();
        $this->assertDatabaseHas('activity_logs', ['action' => 'user.deactivated', 'subject_id' => $user['id']]);
    }

    public function test_cannot_deactivate_yourself(): void
    {
        $this->putJson("/api/v1/users/{$this->admin->id}", ['is_active' => false], $this->admin())->assertStatus(422);
    }

    public function test_admin_password_reset_signs_the_user_out_everywhere(): void
    {
        $user = $this->makeUser(['cashier']);
        $this->putJson("/api/v1/users/{$user['id']}/password", ['password' => 'newpassword', 'password_confirmation' => 'newpassword'], $this->admin())
            ->assertOk();
        $this->getJson('/api/v1/auth/me', $this->bearer($user['token']))->assertUnauthorized();
        $this->login($user['email'], 'newpassword');
    }

    public function test_role_permission_edits_apply_on_the_next_request(): void
    {
        $user = $this->makeUser();
        $role = $this->postJson('/api/v1/roles', ['name' => 'auditor', 'permissions' => []], $this->admin())->assertCreated()->json();
        $this->putJson("/api/v1/users/{$user['id']}", ['roles' => ['auditor']], $this->admin())->assertOk();
        $this->getJson('/api/v1/activity', $this->bearer($user['token']))->assertForbidden();

        $this->putJson("/api/v1/roles/{$role['id']}", ['permissions' => ['activity:view']], $this->admin())->assertOk();
        $this->getJson('/api/v1/activity', $this->bearer($user['token']))->assertOk();

        // Still assigned → can't delete.
        $this->deleteJson("/api/v1/roles/{$role['id']}", [], $this->admin())->assertStatus(422);
    }

    public function test_super_admin_role_is_locked_and_built_in_roles_cannot_be_deleted(): void
    {
        $super = Role::where('name', 'super-admin')->first();
        $cashier = Role::where('name', 'cashier')->first();
        $this->putJson("/api/v1/roles/{$super->id}", ['permissions' => []], $this->admin())->assertForbidden();
        $this->deleteJson("/api/v1/roles/{$cashier->id}", [], $this->admin())->assertStatus(422);
    }

    public function test_records_changes_in_the_activity_log_with_before_and_after(): void
    {
        $user = $this->makeUser(['cashier']);
        $this->putJson("/api/v1/users/{$user['id']}", ['name' => 'Renamed Person'], $this->admin())->assertOk();
        $entry = collect($this->getJson('/api/v1/activity?action=user.updated', $this->admin())->json('data'))
            ->firstWhere('subject_id', $user['id']);
        $this->assertEquals(['from' => 'Test User', 'to' => 'Renamed Person'], $entry['changes']['name']);
        $this->assertSame($this->admin->id, $entry['user']['id']);
    }
}
