<?php

namespace App\Support;

use Illuminate\Support\Str;

/** Normalising product names and reading pack sizes from distributor price lists. */
final class CatalogText
{
    /** Leading form words distributors put before names ("Tab. Panadol"), ignored when matching. */
    private const PREFIXES = '(tab|tabs|tablet|tablets|cap|caps|capsule|capsules|syp|syr|syrup|inj|injection|susp|suspension|drop|drops|crm|cream|oint|ointment|sach|sachet)';

    /** "Tab. Panadol Extra" + "500 mg" → "panadolextra500mg": used to spot duplicates. */
    public static function matchKey(string $name, ?string $strength = null): string
    {
        $text = Str::lower(Str::ascii(trim($name.' '.($strength ?? ''))));
        $text = preg_replace('/^'.self::PREFIXES.'\b\.?\s*/', '', $text);

        return mb_substr(preg_replace('/[^a-z0-9]/', '', $text), 0, 200);
    }

    /**
     * Turns a pack description into units, smallest first; the largest is the purchase unit.
     *   "10x10" → Tablet ×1, Strip ×10, Box ×100     "1x14" → Tablet ×1, Strip ×14
     *   "20's" / "30" → Tablet ×1, Pack ×20          "120ml" / "" → one unit (Bottle, Tube…)
     *
     * @return list<array{name: string, multiplier: int, is_purchase_unit: bool}>
     */
    public static function parsePack(?string $pack, ?string $dosageForm = null): array
    {
        $pack = Str::lower(trim((string) $pack));
        $base = self::baseUnitName($dosageForm);

        if (preg_match('/^(\d{1,4})\s*[x×*]\s*(\d{1,4})$/u', $pack, $m) && (int) $m[2] > 0 && (int) $m[1] > 0) {
            [$outer, $inner] = [(int) $m[1], (int) $m[2]];
            $middle = in_array($dosageForm, [null, 'tablet', 'capsule'], true) ? 'Strip' : 'Pack';
            $units = [['name' => $base, 'multiplier' => 1]];
            if ($inner > 1) {
                $units[] = ['name' => $middle, 'multiplier' => $inner];
            }
            if ($outer > 1) {
                $units[] = ['name' => 'Box', 'multiplier' => $outer * $inner];
            }

            return self::markPurchase($units);
        }

        if (preg_match("/^(\\d{1,4})\\s*(?:'?s|nos?|pcs?|tabs?|caps?)?$/", $pack, $m) && (int) $m[1] > 1) {
            return self::markPurchase([['name' => $base, 'multiplier' => 1], ['name' => 'Pack', 'multiplier' => (int) $m[1]]]);
        }

        return self::markPurchase([['name' => self::singleUnitName($dosageForm), 'multiplier' => 1]]);
    }

    public static function baseUnitName(?string $dosageForm): string
    {
        return match ($dosageForm) {
            'capsule' => 'Capsule',
            'sachet' => 'Sachet',
            'suppository' => 'Suppository',
            'injection' => 'Ampoule',
            null, 'tablet' => 'Tablet',
            default => 'Unit',
        };
    }

    private static function singleUnitName(?string $dosageForm): string
    {
        return match ($dosageForm) {
            'syrup', 'suspension', 'drops', 'solution', 'lotion' => 'Bottle',
            'cream', 'ointment', 'gel' => 'Tube',
            'injection' => 'Vial',
            'infusion' => 'Bag',
            'inhaler', 'spray' => 'Piece',
            default => 'Pack',
        };
    }

    private static function markPurchase(array $units): array
    {
        $last = count($units) - 1;

        return array_map(fn ($u, $i) => [...$u, 'is_purchase_unit' => $i === $last], $units, array_keys($units));
    }
}
