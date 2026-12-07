<?php

namespace App\Support;

/**
 * Every permission the app knows, grouped for the Roles page, and the defaults
 * each seeded role starts with.
 *
 * Adding a permission later: add it here (covers fresh installs) AND write a
 * migration that creates it and grants it to existing roles — the seeder never
 * changes roles that already exist, so admins' edits survive.
 */
final class Permissions
{
    public const GROUPS = [
        'Users' => [
            'users:view' => 'See staff',
            'users:create' => 'Add staff',
            'users:edit' => 'Edit staff, reset passwords, deactivate',
            'sessions:manage' => "See and sign out other people's devices",
        ],
        'Access' => [
            'roles:manage' => 'Edit roles and their permissions',
        ],
        'Branches' => [
            'branches:manage' => 'Add and edit branches',
            'branches:all' => 'Work in every branch (without being assigned)',
        ],
        'Settings' => [
            'settings:view' => 'See settings',
            'settings:edit' => 'Change settings',
        ],
        'Audit' => [
            'activity:view' => 'See the activity log',
        ],
    ];

    /** super-admin passes every check (Gate::before) and needs no list. */
    public const ROLE_DEFAULTS = [
        'super-admin' => [],
        'admin' => '*',
        'branch-manager' => ['users:view', 'activity:view', 'settings:view'],
        'pharmacist' => [],
        'cashier' => [],
        'store-keeper' => [],
    ];

    /** @return string[] */
    public static function all(): array
    {
        return array_merge(...array_map('array_keys', array_values(self::GROUPS)));
    }

    /** @return string[] */
    public static function forRole(string $role): array
    {
        $defaults = self::ROLE_DEFAULTS[$role] ?? [];

        return $defaults === '*' ? self::all() : $defaults;
    }
}
