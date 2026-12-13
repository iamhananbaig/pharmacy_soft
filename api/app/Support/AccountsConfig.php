<?php

namespace App\Support;

use App\Models\Setting;

/**
 * Accounts settings, kept apart from the general settings (only `accounts:manage` may change
 * them): the books' start date, the last closed day (month lock) and which account each
 * non-cash till payment method posts to. Stored in `settings` under the key `accounts`.
 */
final class AccountsConfig
{
    public const DEFAULTS = [
        'start_date' => '',       // Y-m-d; nothing is posted before it
        'locked_through' => '',   // Y-m-d, the last day of a closed month; '' = nothing closed
        'method_accounts' => [],  // till payment method => account id (cash goes to the branch's cash account)
        'method_fees' => [],      // till payment method => the bank's / provider's % per payment (e.g. card 2.5)
        'stock_vouchers' => 'review', // review = GRNs, purchase returns, adjustments and opening stock wait for the accountant; auto = post themselves
        'stock_vouchers_since' => '', // Y-m-d H:i:s holding began: documents from before it are not listed
    ];

    /** Till methods that need an account (cash = branch cash, credit = receivables). */
    public const METHODS = ['card', 'jazzcash', 'easypaisa', 'bank_transfer', 'cheque'];

    public static function get(): array
    {
        return array_merge(self::DEFAULTS, Setting::find('accounts')?->value ?? []);
    }

    public static function put(array $values): array
    {
        $value = array_merge(self::get(), $values);
        Setting::updateOrCreate(['key' => 'accounts'], ['value' => $value]);

        return $value;
    }

    public static function startDate(): ?string
    {
        return self::get()['start_date'] ?: null;
    }

    public static function lockedThrough(): ?string
    {
        return self::get()['locked_through'] ?: null;
    }

    /** First day of the financial year (July–June) that $date falls in. */
    public static function yearStart(string $date): string
    {
        [$y, $m] = array_map('intval', explode('-', $date));

        return sprintf('%04d-07-01', $m >= 7 ? $y : $y - 1);
    }
}
