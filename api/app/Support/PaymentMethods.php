<?php

namespace App\Support;

/** Payment methods at the till. `credit` = on a customer's account (needs a customer). */
final class PaymentMethods
{
    public const LABELS = [
        'cash' => 'Cash',
        'card' => 'Card',
        'jazzcash' => 'JazzCash',
        'easypaisa' => 'Easypaisa',
        'bank_transfer' => 'Bank transfer',
        'cheque' => 'Cheque',
        'credit' => 'On account',
    ];

    public static function label(?string $method): string
    {
        return self::LABELS[$method] ?? ucfirst((string) $method);
    }
}
