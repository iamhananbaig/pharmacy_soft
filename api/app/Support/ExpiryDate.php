<?php

namespace App\Support;

use Carbon\CarbonImmutable;

/**
 * Expiry as typed in spreadsheets → Y-m-d. Day-month order (Pakistan). A month alone
 * means the last day of that month, as printed on packs.
 *   2027-12-31 · 31/12/2027 · 31-12-27 · 12/2027 · 12/27 · Dec-27 · Dec 2027 · 2027-12 · 28 Feb 2028
 *   and bare digits from a phone keypad: 1227 · 122027 · 311227 · 31122027
 */
final class ExpiryDate
{
    public static function parse(?string $value): ?string
    {
        $v = trim((string) $value);
        if ($v === '') {
            return null;
        }
        if (ctype_digit($v)) {
            // Typed on a phone keypad without separators: 1227, 122027, 311227, 31122027.
            $v = match (strlen($v)) {
                4 => substr($v, 0, 2).'/'.substr($v, 2),
                6 => str_starts_with(substr($v, 2), '20') ? substr($v, 0, 2).'/'.substr($v, 2) : substr($v, 0, 2).'/'.substr($v, 2, 2).'/'.substr($v, 4),
                8 => substr($v, 0, 2).'/'.substr($v, 2, 2).'/'.substr($v, 4),
                default => $v,
            };
        }
        try {
            if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})/', $v, $m)) {
                return self::day((int) $m[1], (int) $m[2], (int) $m[3]);
            }
            if (preg_match('#^(\d{1,2})[/.-](\d{1,2})[/.-](\d{2}|\d{4})$#', $v, $m)) {
                return self::day(self::year($m[3]), (int) $m[2], (int) $m[1]);
            }
            if (preg_match('#^(\d{4})[/.-](\d{1,2})$#', $v, $m)) {
                return self::monthEnd((int) $m[1], (int) $m[2]);
            }
            if (preg_match('#^(\d{1,2})[/.-](\d{2}|\d{4})$#', $v, $m)) {
                return self::monthEnd(self::year($m[2]), (int) $m[1]);
            }
            if (preg_match('#^(\d{1,2})[\s/.-]+([a-z]{3})[a-z]*[\s/.-]+(\d{2}|\d{4})$#i', $v, $m)) {
                $month = self::month($m[2]);

                return $month === null ? null : self::day(self::year($m[3]), $month, (int) $m[1]);
            }
            if (preg_match('#^([a-z]{3})[a-z]*[\s/.-]*(\d{2}|\d{4})$#i', $v, $m)) {
                $month = self::month($m[1]);

                return $month === null ? null : self::monthEnd(self::year($m[2]), $month);
            }
        } catch (\Throwable) {
            return null;
        }

        return null;
    }

    private static function month(string $name): ?int
    {
        $i = array_search(strtolower($name), ['jan', 'feb', 'mar', 'apr', 'may', 'jun', 'jul', 'aug', 'sep', 'oct', 'nov', 'dec'], true);

        return $i === false ? null : $i + 1;
    }

    private static function year(string $y): int
    {
        return strlen($y) === 2 ? 2000 + (int) $y : (int) $y;
    }

    private static function day(int $y, int $m, int $d): ?string
    {
        return checkdate($m, $d, $y) ? sprintf('%04d-%02d-%02d', $y, $m, $d) : null;
    }

    private static function monthEnd(int $y, int $m): ?string
    {
        return $m >= 1 && $m <= 12 ? CarbonImmutable::create($y, $m, 1)->endOfMonth()->toDateString() : null;
    }
}
