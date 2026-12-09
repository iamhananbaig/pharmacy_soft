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
        // Form words elsewhere in the name, written the same way: "Apifocus Syp" = "Apifocus Syrup".
        $text = preg_replace_callback('/\b(syp|syr|tabs?|tablets|caps?|capsules|susp|inj|oint|crm|drop|sach|sachets)\b\.?/', fn ($m) => match ($m[1]) {
            'syp', 'syr' => 'syrup',
            'tab', 'tabs', 'tablets' => 'tablet',
            'cap', 'caps', 'capsules' => 'capsule',
            'susp' => 'suspension',
            'inj' => 'injection',
            'oint' => 'ointment',
            'crm' => 'cream',
            'drop' => 'drops',
            default => 'sachet',
        }, $text);

        return mb_substr(preg_replace('/[^a-z0-9]/', '', $text), 0, 200);
    }

    /**
     * A search box query → the words to look for, each as typed and as letters/digits only
     * ("Yum-Z" → "yumz"). Form words ("syp", "tab.") are dropped when other words are given.
     *
     * @return list<array{text: string, key: string}>
     */
    public static function searchWords(string $query): array
    {
        $words = array_values(array_filter(array_map(
            fn ($w) => ['text' => $w, 'key' => preg_replace('/[^a-z0-9]/', '', Str::lower(Str::ascii($w)))],
            preg_split('/\s+/', trim($query)) ?: [],
        ), fn ($w) => $w['key'] !== ''));
        $forms = '/^'.self::PREFIXES.'$|^(syrup|tablet|capsule|softgel|softgels|gummy|gummies|powder|serum)$/';
        $named = array_values(array_filter($words, fn ($w) => ! preg_match($forms, $w['key'])));

        return array_slice($named ?: $words, 0, 6);
    }

    /**
     * Turns a pack description into units, smallest first; the largest is the purchase unit.
     *   "10x10" → Tablet ×1, Strip ×10, Box ×100     "1x14" → Tablet ×1, Strip ×14
     *   "20's" / "30" → Tablet ×1, Pack ×20          "120ml" / "" → one unit (Bottle, Tube…)
     *   Bottles, tubes… counted: "20" + solution → Bottle ×1, Box ×20; "2x10" → Bottle, Pack ×10, Box ×20
     *   A count with its word names the unit: "30 Softgels" → Softgel ×1, Pack ×30; "120 mL" → Bottle
     *
     * @return list<array{name: string, multiplier: int, is_purchase_unit: bool}>
     */
    public static function parsePack(?string $pack, ?string $dosageForm = null): array
    {
        $pack = Str::lower(trim((string) $pack));
        $container = self::containerName($dosageForm);
        $base = $container ?? self::baseUnitName($dosageForm);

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

        if (preg_match('/^(\d{1,4})\s*(?:\'?s|nos?\.?|pcs?\.?|pieces?|'.self::COUNT_WORDS.')?$/', $pack, $m) && (int) $m[1] > 1) {
            $named = self::countWordName($m[2] ?? '');

            return self::markPurchase([
                ['name' => $named ?? $base, 'multiplier' => 1],
                ['name' => $container && ! $named ? 'Box' : 'Pack', 'multiplier' => (int) $m[1]],
            ]);
        }

        $single = $container ?? match (true) {
            $dosageForm === 'injection' => 'Vial',
            (bool) preg_match('/^\d+(\.\d+)?\s*(ml|l|ltr|litres?|liters?)\b/', $pack) => 'Bottle',
            default => 'Pack',
        };

        return self::markPurchase([['name' => $single, 'multiplier' => 1]]);
    }

    /** Words after a count in a pack size ("30 Softgels"), captured as group 2. */
    private const COUNT_WORDS = '(tabs?\.?|tablets?|caps?\.?|capsules?|soft\s*gels?|gumm(?:y|ies)|sachets?|lozenges?|ampoules?|amps?\.?|vials?)';

    /** "30 Softgels" → the dosage form it implies (for imports without a form column). */
    public static function formFromPack(?string $pack): ?string
    {
        if (! preg_match('/^\d{1,4}\s*'.self::COUNT_WORDS.'$/', Str::lower(trim((string) $pack)), $m)) {
            return null;
        }

        return match (self::countWordName($m[1])) {
            'Tablet' => 'tablet',
            'Capsule', 'Softgel' => 'capsule',
            'Sachet' => 'sachet',
            'Ampoule', 'Vial' => 'injection',
            default => null,
        };
    }

    private static function countWordName(string $word): ?string
    {
        $word = rtrim(Str::lower($word), '.');

        return match (true) {
            $word === '' => null,
            str_starts_with($word, 'tab') => 'Tablet',
            str_starts_with($word, 'cap') => 'Capsule',
            str_starts_with($word, 'soft') => 'Softgel',
            str_starts_with($word, 'gumm') => 'Gummy',
            str_starts_with($word, 'sachet') => 'Sachet',
            str_starts_with($word, 'lozenge') => 'Lozenge',
            str_starts_with($word, 'amp') => 'Ampoule',
            str_starts_with($word, 'vial') => 'Vial',
            default => null,
        };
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

    /** Forms sold as one container (bottle, tube…), alone or several to a box. */
    private static function containerName(?string $dosageForm): ?string
    {
        return match ($dosageForm) {
            'syrup', 'suspension', 'drops', 'solution', 'lotion' => 'Bottle',
            'cream', 'ointment', 'gel' => 'Tube',
            'infusion' => 'Bag',
            'inhaler', 'spray' => 'Piece',
            default => null,
        };
    }

    private static function markPurchase(array $units): array
    {
        $last = count($units) - 1;

        return array_map(fn ($u, $i) => [...$u, 'is_purchase_unit' => $i === $last], $units, array_keys($units));
    }
}
