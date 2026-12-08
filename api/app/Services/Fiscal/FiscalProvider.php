<?php

namespace App\Services\Fiscal;

use App\Models\Sale;

/**
 * Reports a sale to the tax authority (FBR POS integration, later). Called after the sale
 * has committed; it must never throw for a failed submission — record it for a retry.
 * Returns the `fiscal_status` to store: not_required · pending · submitted · failed.
 */
interface FiscalProvider
{
    public function submit(Sale $sale): string;
}
