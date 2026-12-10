<?php

namespace App\Support;

use App\Models\Branch;
use Illuminate\Support\Facades\DB;

/**
 * Gap-tolerant named counters (product codes, internal barcodes, document numbers).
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

    /**
     * Next number of a branch document, laid out like a bill: `GRN-BR1-2612-7` — prefix, branch
     * code, year + month, then a counter per prefix and branch that restarts each month.
     */
    public static function document(string $prefix, Branch $branch): string
    {
        $month = now()->format('ym');
        $n = self::next(strtolower($prefix).".{$branch->id}.{$month}");

        return "{$prefix}-{$branch->code}-{$month}-{$n}";
    }

    /**
     * Next number of a document numbered across all branches: `GRN-2612-7` — prefix, year +
     * month, then one counter for the whole business that restarts each month (the branch is
     * shown beside it, not in it).
     */
    public static function monthly(string $prefix): string
    {
        $month = now()->format('ym');
        $n = self::next(strtolower($prefix).".all.{$month}");

        return "{$prefix}-{$month}-{$n}";
    }

    /**
     * Next sale invoice number, e.g. `IW-BR1-2612-7`: prefix (setting `sales.invoice_prefix`),
     * branch code, year + month, then a counter that restarts each month per branch. The
     * counter doesn't depend on the prefix, so changing the prefix mid-month can't repeat a number.
     */
    public static function invoice(string $prefix, Branch $branch): string
    {
        $month = now()->format('ym');
        $n = self::next("inv.{$branch->id}.{$month}");

        return "{$prefix}-{$branch->code}-{$month}-{$n}";
    }
}
