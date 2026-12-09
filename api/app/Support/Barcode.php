<?php

namespace App\Support;

/** EAN-13 helpers and barcode normalisation. */
final class Barcode
{
    /** Strips whitespace; scanners sometimes add a trailing space or tab. */
    public static function clean(string $code): string
    {
        return preg_replace('/\s+/', '', $code);
    }

    public static function ean13CheckDigit(string $first12): int
    {
        $sum = 0;
        foreach (str_split($first12) as $i => $digit) {
            $sum += (int) $digit * ($i % 2 === 0 ? 1 : 3);
        }

        return (10 - $sum % 10) % 10;
    }

    public static function isEan13(string $code): bool
    {
        return (bool) preg_match('/^\d{13}$/', $code)
            && self::ean13CheckDigit(substr($code, 0, 12)) === (int) $code[12];
    }

    /** A batch sticker's EAN-13: `29` + batch id, e.g. 2900000000127 for batch 12 (products use `20…`). */
    public static function batch(int $batchId): string
    {
        $body = '29'.str_pad((string) $batchId, 10, '0', STR_PAD_LEFT);

        return $body.self::ean13CheckDigit($body);
    }

    /** The batch id in a batch sticker's code (as scanned, with or without a leading 0), else null. */
    public static function batchId(string $code): ?int
    {
        $code = self::clean($code);
        if (strlen($code) === 14 && $code[0] === '0') {
            $code = substr($code, 1);
        }

        return str_starts_with($code, '29') && self::isEan13($code) && (int) substr($code, 2, 10) > 0 ? (int) substr($code, 2, 10) : null;
    }

    /** In-store EAN-13 in the `20…` range (GS1 restricted circulation), e.g. 2000000000015 for 1. */
    public static function internal(int $number): string
    {
        $body = '20'.str_pad((string) $number, 10, '0', STR_PAD_LEFT);

        return $body.self::ean13CheckDigit($body);
    }

    /**
     * The barcode printed on the pack for a scan nobody knows yet, to save on a new product:
     * a GS1 2D code gives its GTIN, and a GTIN-14 with a leading 0 is the pack's EAN-13.
     */
    public static function fromScan(string $code): string
    {
        $gtin = Gs1::parse($code)['gtin'] ?? self::clean($code);

        return preg_replace('/^0(\d{13})$/', '$1', $gtin);
    }

    /**
     * Forms the same GTIN may arrive in: a GS1 DataMatrix gives GTIN-14 (`0` + EAN-13),
     * a UPC-A scanner gives 12 digits for what is stored as EAN-13 with a leading `0`.
     *
     * @return string[]
     */
    public static function candidates(string $code): array
    {
        $code = self::clean($code);
        $candidates = [$code];
        if (preg_match('/^0\d{13}$/', $code)) {
            $candidates[] = substr($code, 1);
        }
        if (preg_match('/^\d{12,13}$/', $code)) {
            $candidates[] = '0'.$code;
        }

        return array_values(array_unique($candidates));
    }
}
