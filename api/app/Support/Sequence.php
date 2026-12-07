<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Gap-tolerant named counters (product codes, internal barcodes, later invoice numbers).
 * The row is locked for the rest of the surrounding transaction, so two requests never
 * get the same number.
 */
final class Sequence
{
    /** Reserves $count numbers and returns the first. */
    public static function next(string $name, int $count = 1): int
    {
        return DB::transaction(function () use ($name, $count) {
            DB::table('sequences')->insertOrIgnore(['name' => $name, 'value' => 0]);
            $current = (int) DB::table('sequences')->where('name', $name)->lockForUpdate()->value('value');
            DB::table('sequences')->where('name', $name)->update(['value' => $current + $count]);

            return $current + 1;
        });
    }
}
