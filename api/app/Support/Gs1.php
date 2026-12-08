<?php

namespace App\Support;

use Carbon\CarbonImmutable;

/**
 * Reads GS1 element strings from 2D (DataMatrix) medicine codes:
 *   AI 01 GTIN (14), 17 expiry YYMMDD, 11 manufactured YYMMDD, 10 batch (variable), 21 serial (variable).
 *
 * Accepts the raw scanner form (`]d2` prefix, FNC1 as the GS character \x1D) and the
 * printed form with brackets: `(01)08901234567890(17)271231(10)AB123`. Keyboard-mode
 * scanners often drop the GS separator; a variable field then runs to the end, except
 * that a trailing `17YYMMDD` / `11YYMMDD` with a valid date is split off.
 */
final class Gs1
{
    private const FIXED = ['01' => 14, '02' => 14, '11' => 6, '13' => 6, '15' => 6, '17' => 6, '20' => 2];

    private const VARIABLE = ['10' => 20, '21' => 20, '240' => 30, '30' => 8];

    /** @return array{gtin: ?string, batch_no: ?string, expiry_date: ?string, mfg_date: ?string, serial: ?string}|null null if it isn't GS1 */
    public static function parse(string $code): ?array
    {
        $code = trim($code, " \t\n\r\0\x0B\x1D"); // some scanners send FNC1 as a leading GS
        if (str_starts_with($code, '(')) {
            preg_match_all('/\((\d{2,4})\)([^(]*)/', $code, $m, PREG_SET_ORDER);
            $fields = [];
            foreach ($m as [, $ai, $value]) {
                $fields[$ai] = trim($value);
            }
        } else {
            $code = preg_replace('/^\](d2|C1|Q3|e0)/', '', $code);
            if (! preg_match('/^(01|02)\d{14}/', $code)) {
                return null;
            }
            $fields = self::split($code);
        }
        if (! isset($fields['01']) && ! isset($fields['02'])) {
            return null;
        }

        return [
            'gtin' => $fields['01'] ?? $fields['02'],
            'batch_no' => isset($fields['10']) && $fields['10'] !== '' ? $fields['10'] : null,
            'expiry_date' => isset($fields['17']) ? self::date($fields['17']) : null,
            'mfg_date' => isset($fields['11']) ? self::date($fields['11']) : null,
            'serial' => $fields['21'] ?? null,
        ];
    }

    /** @return array<string, string> */
    private static function split(string $code): array
    {
        $fields = [];
        $i = 0;
        $len = strlen($code);
        while ($i < $len) {
            if ($code[$i] === "\x1D") {
                $i++;

                continue;
            }
            $ai = substr($code, $i, 2);
            if (isset(self::FIXED[$ai])) {
                $fields[$ai] = substr($code, $i + 2, self::FIXED[$ai]);
                $i += 2 + self::FIXED[$ai];

                continue;
            }
            $ai = isset(self::VARIABLE[$ai]) ? $ai : substr($code, $i, 3);
            if (! isset(self::VARIABLE[$ai])) {
                break; // unknown AI: stop rather than guess
            }
            $rest = substr($code, $i + strlen($ai));
            $end = strpos($rest, "\x1D");
            if ($end === false) {
                // No separator: peel a valid trailing date AI off the end.
                if (preg_match('/^(.+?)(17|11)(\d{6})$/', $rest, $m) && self::date($m[3])) {
                    $fields[$m[2]] = $m[3];
                    $rest = $m[1];
                }
                $fields[$ai] = mb_substr($rest, 0, self::VARIABLE[$ai]);
                break;
            }
            $fields[$ai] = substr($rest, 0, $end);
            $i += strlen($ai) + $end + 1;
        }

        return $fields;
    }

    /** YYMMDD → Y-m-d; day 00 means the last day of the month. */
    private static function date(string $yymmdd): ?string
    {
        if (! preg_match('/^(\d{2})(\d{2})(\d{2})$/', $yymmdd, $m) || (int) $m[2] < 1 || (int) $m[2] > 12) {
            return null;
        }
        $month = CarbonImmutable::create(2000 + (int) $m[1], (int) $m[2], 1);
        if ($m[3] === '00') {
            return $month->endOfMonth()->toDateString();
        }

        return (int) $m[3] <= $month->daysInMonth ? $month->setDay((int) $m[3])->toDateString() : null;
    }
}
