<?php

namespace App\Support;

use App\Models\Account;
use App\Models\Branch;
use Illuminate\Support\Facades\DB;

/**
 * The starting chart of accounts and the accounts the app posts to by itself (`system_key`).
 * The accountant can rename, add and deactivate accounts; system accounts can't be
 * deactivated or moved to another type.
 */
final class ChartOfAccounts
{
    /** Control accounts: their detail lives elsewhere (customer / supplier ledgers, batches), so only automatic entries and the opening entry post to them. */
    public const CONTROL = ['receivables', 'payables', 'inventory', 'supplier_advances', 'expenses_payable'];

    /**
     * [code, name, type, parent code, is_group, system_key, kind]. Groups first, so parents
     * exist when children are made.
     */
    private const DEFAULT = [
        ['1000', 'Assets', 'asset', null, true, null, 'general'],
        ['1100', 'Cash in hand', 'asset', '1000', true, 'cash_group', 'general'],
        ['1200', 'Bank accounts', 'asset', '1000', true, 'bank_group', 'general'],
        ['1250', 'Mobile wallets', 'asset', '1000', true, 'wallet_group', 'general'],
        ['1251', 'JazzCash', 'asset', '1250', false, null, 'wallet'],
        ['1252', 'Easypaisa', 'asset', '1250', false, null, 'wallet'],
        ['1300', 'Card payments to receive', 'asset', '1000', false, null, 'general'],
        ['1310', 'Cheques to deposit', 'asset', '1000', false, null, 'general'],
        ['1390', 'Till payments to sort out', 'asset', '1000', false, 'till_suspense', 'general'],
        ['1400', 'Accounts receivable (customers)', 'asset', '1000', false, 'receivables', 'general'],
        ['1500', 'Inventory', 'asset', '1000', false, 'inventory', 'general'],
        ['1600', 'Advance income tax', 'asset', '1000', false, 'advance_tax', 'general'],
        ['1650', 'Advances to suppliers', 'asset', '1000', false, 'supplier_advances', 'general'],
        ['1700', 'Fixed assets', 'asset', '1000', true, 'fixed_assets_group', 'general'],
        ['1710', 'Furniture & fixtures — cost', 'asset', '1700', false, null, 'general'],
        ['1711', 'Furniture & fixtures — accumulated depreciation', 'asset', '1700', false, null, 'general'],
        ['1720', 'Equipment & appliances — cost', 'asset', '1700', false, null, 'general'],
        ['1721', 'Equipment & appliances — accumulated depreciation', 'asset', '1700', false, null, 'general'],
        ['1730', 'Computers & IT — cost', 'asset', '1700', false, null, 'general'],
        ['1731', 'Computers & IT — accumulated depreciation', 'asset', '1700', false, null, 'general'],
        ['1740', 'Vehicles — cost', 'asset', '1700', false, null, 'general'],
        ['1741', 'Vehicles — accumulated depreciation', 'asset', '1700', false, null, 'general'],
        ['2000', 'Liabilities', 'liability', null, true, null, 'general'],
        ['2100', 'Accounts payable (suppliers)', 'liability', '2000', false, 'payables', 'general'],
        ['2200', 'Sales tax payable', 'liability', '2000', false, 'sales_tax', 'general'],
        ['2300', 'Income tax withheld (to deposit)', 'liability', '2000', false, 'wht_income', 'general'],
        ['2310', 'Sales tax withheld (to deposit)', 'liability', '2000', false, 'wht_sales', 'general'],
        ['2350', 'Expenses payable', 'liability', '2000', false, 'expenses_payable', 'general'],
        ['3000', 'Equity', 'equity', null, true, null, 'general'],
        ['3100', "Owner's capital", 'equity', '3000', false, 'capital', 'general'],
        ['3200', "Owner's drawings", 'equity', '3000', false, 'drawings', 'general'],
        ['3300', 'Opening balances', 'equity', '3000', false, 'opening_balances', 'general'],
        ['3400', 'Retained earnings', 'equity', '3000', false, 'retained_earnings', 'general'],
        ['4000', 'Income', 'income', null, true, null, 'general'],
        ['4100', 'Sales', 'income', '4000', false, 'sales', 'general'],
        ['4200', 'Sales returns', 'income', '4000', false, 'sales_returns', 'general'],
        ['4300', 'Rounding', 'income', '4000', false, 'rounding', 'general'],
        ['4400', 'Balance adjustments (customers & suppliers)', 'income', '4000', false, 'balance_adjustments', 'general'],
        ['4900', 'Other income', 'income', '4000', false, null, 'general'],
        ['4910', 'Gain / loss on disposal of assets', 'income', '4000', false, 'asset_disposal', 'general'],
        ['4920', 'Discount received', 'income', '4000', false, 'discount_received', 'general'],
        ['5000', 'Cost of sales', 'expense', null, true, null, 'general'],
        ['5100', 'Cost of goods sold', 'expense', '5000', false, 'cogs', 'general'],
        ['5200', 'Stock loss & damage', 'expense', '5000', false, 'stock_loss', 'general'],
        ['5300', 'Expired stock written off', 'expense', '5000', false, 'expired_stock', 'general'],
        ['5400', 'Purchase return differences', 'expense', '5000', false, 'purchase_return_diff', 'general'],
        ['5410', 'Supplier invoice differences', 'expense', '5000', false, 'invoice_differences', 'general'],
        ['6000', 'Expenses', 'expense', null, true, 'expense_group', 'general'],
        ['6100', 'Rent', 'expense', '6000', false, null, 'general'],
        ['6110', 'Salaries & wages', 'expense', '6000', false, null, 'general'],
        ['6120', 'Electricity', 'expense', '6000', false, null, 'general'],
        ['6130', 'Gas & water', 'expense', '6000', false, null, 'general'],
        ['6140', 'Internet & phone', 'expense', '6000', false, null, 'general'],
        ['6150', 'Repairs & maintenance', 'expense', '6000', false, null, 'general'],
        ['6160', 'Bank charges', 'expense', '6000', false, 'bank_charges', 'general'],
        ['6170', 'Printing & stationery', 'expense', '6000', false, null, 'general'],
        ['6180', 'Transport & delivery', 'expense', '6000', false, null, 'general'],
        ['6190', 'Tea & refreshments', 'expense', '6000', false, null, 'general'],
        ['6200', 'Cash over / short', 'expense', '6000', false, 'cash_over_short', 'general'],
        ['6300', 'Depreciation', 'expense', '6000', false, 'depreciation', 'general'],
        ['6900', 'General expenses', 'expense', '6000', false, null, 'general'],
    ];

    /** Creates the missing default accounts (by code) and a cash account for every branch. */
    public static function install(): void
    {
        DB::transaction(function () {
            $ids = [];
            foreach (self::DEFAULT as [$code, $name, $type, $parent, $group, $key, $kind]) {
                $account = Account::firstOrCreate(['code' => $code], [
                    'name' => $name, 'type' => $type, 'parent_id' => $parent ? $ids[$parent] : null,
                    'is_group' => $group, 'system_key' => $key, 'kind' => $kind,
                ]);
                $ids[$code] = $account->id;
            }
            Branch::orderBy('id')->each(fn (Branch $b) => self::cashFor($b));
        });
    }

    /** The branch's cash account, made the first time it's needed (`11xx` under Cash in hand). */
    public static function cashFor(Branch $branch): Account
    {
        $existing = Account::where('branch_id', $branch->id)->first();
        if ($existing) {
            return $existing;
        }
        $group = self::system('cash_group');
        // 1101, 1102… for branch 1, 2…; past 99 branches (or if the accountant used the code) 11-<id>.
        $code = $branch->id < 100 ? (string) (1100 + $branch->id) : "11-{$branch->id}";
        if (Account::where('code', $code)->exists()) {
            $code = "11-{$branch->id}";
        }

        return Account::create([
            'code' => $code, 'name' => "Cash — {$branch->name}", 'type' => 'asset', 'parent_id' => $group->id,
            'kind' => 'cash', 'branch_id' => $branch->id,
        ]);
    }

    /** A system account by key. */
    public static function system(string $key): Account
    {
        return Account::where('system_key', $key)->firstOrFail();
    }
}
