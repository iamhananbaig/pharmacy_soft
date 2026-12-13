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
            'devices:manage' => 'See the phones / handhelds that use the Android app; rename, lock to a branch, block',
        ],
        'Access' => [
            'roles:manage' => 'Edit roles and their permissions',
        ],
        'Branches' => [
            'branches:manage' => 'Add and edit branches',
            'branches:all' => 'Work in every branch (without being assigned)',
        ],
        'Catalogue' => [
            'products:view' => 'See products, prices and price lists',
            'products:edit' => 'Add and edit products, units, barcodes, generics, manufacturers, categories',
            'prices:edit' => 'Edit price lists',
            'catalog:import' => 'Import distributor product and price lists',
            'deals:manage' => 'Create and edit deals (buy X get Y, bundles, % off, bill offers)',
        ],
        'Stock' => [
            'stock:view' => 'See stock, batches, expiry and the stock ledger',
            'stock:view-cost' => 'See cost prices and stock value',
            'stock:levels' => 'Set minimum / maximum stock levels and rack locations',
            'stock:adjust' => 'Adjust stock and write off expired stock',
            'stock:opening-import' => 'Enter opening stock',
        ],
        'Sales' => [
            'sales:create' => 'Sell at the POS and ask for a sale to be voided',
            'sales:view' => 'See every sale of the branch (otherwise only your own)',
            'sales:discount' => 'Give discounts up to the branch limit (without it, every discount goes to a manager)',
            'sales:discount-override' => 'Give discounts above the branch limit, and approve cashiers’ discount requests',
            'sales:return' => 'Ask to take back sold items (a manager approves the refund)',
            'sales:return-approve' => 'Approve return requests, and take items back without asking',
            'sales:void-approve' => 'Approve or reject void requests',
            'cash:close' => 'Count and close cash drawers',
        ],
        'Customers' => [
            'customers:view' => 'See customers and their balances',
            'customers:manage' => 'Add and edit credit / corporate customers and their limits',
            'customers:payments' => 'Receive customer payments, enter opening balances and adjustments',
            'customers:credit-override' => 'Allow a credit sale over the limit, on hold or overdue',
        ],
        'Purchasing' => [
            'purchases:view' => 'See purchase orders, goods received and purchase returns (with costs)',
            'purchases:order' => 'Create and send purchase orders',
            'purchases:receive' => 'Receive goods (GRN) and reverse a GRN',
            'purchases:return' => 'Return stock to suppliers',
        ],
        'Suppliers' => [
            'suppliers:view' => 'See suppliers',
            'suppliers:manage' => 'Add and edit suppliers',
            'suppliers:ledger' => 'See what is owed to suppliers (balances and ledgers)',
            'suppliers:payments' => 'Record supplier opening balances and adjustments (payments are made by the accountant)',
        ],
        'Reports' => [
            'reports:view' => 'See the dashboard and reports of your branch (costs and profit also need “See cost prices”)',
            'reports:all-branches' => 'See reports for all branches together',
        ],
        'Accounts' => [
            'accounts:view' => 'See the chart of accounts, vouchers, ledgers, trial balance and financial statements',
            'accounts:post' => 'Record expenses, transfers, owner capital / drawings, journal vouchers and the opening entry; reverse them',
            'accounts:manage' => 'Edit the chart of accounts and bank accounts, the books’ start date, till payment-method accounts and closed months',
        ],
        'Settings' => [
            'settings:view' => 'See settings',
            'settings:edit' => 'Change settings',
            'backups:manage' => 'Download database backups (restoring is for the super-admin only)',
        ],
        'Audit' => [
            'activity:view' => 'See the activity log',
        ],
    ];

    /** super-admin passes every check (Gate::before) and needs no list. */
    public const ROLE_DEFAULTS = [
        'super-admin' => [],
        'admin' => '*',
        'branch-manager' => [
            'users:view', 'activity:view', 'settings:view', 'products:view', 'suppliers:view',
            'stock:view', 'stock:view-cost', 'stock:levels', 'stock:adjust', 'stock:opening-import',
            'purchases:view', 'purchases:order', 'purchases:receive', 'purchases:return',
            'suppliers:ledger', 'suppliers:payments',
            'sales:create', 'sales:view', 'sales:discount', 'sales:discount-override', 'sales:return', 'sales:return-approve', 'sales:void-approve', 'cash:close',
            'customers:view', 'customers:manage', 'customers:payments', 'customers:credit-override',
            'reports:view', 'deals:manage',
        ],
        'pharmacist' => [
            'products:view', 'products:edit', 'suppliers:view', 'stock:view', 'stock:levels', 'purchases:view', 'purchases:receive',
            'sales:create', 'sales:discount', 'sales:return', 'customers:view',
        ],
        'accountant' => [
            'accounts:view', 'accounts:post', 'accounts:manage', 'branches:all',
            'suppliers:view', 'suppliers:ledger', 'customers:view',
            'stock:view', 'stock:view-cost', 'reports:view', 'reports:all-branches',
        ],
        'cashier' => ['products:view', 'sales:create', 'sales:discount', 'customers:view'],
        'store-keeper' => [
            'products:view', 'products:edit', 'suppliers:view',
            'stock:view', 'stock:levels', 'stock:adjust', 'stock:opening-import',
            'purchases:view', 'purchases:order', 'purchases:receive', 'purchases:return',
        ],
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
