<?php

namespace App\Services\Fiscal;

use App\Models\Sale;

/** No fiscal integration yet: every sale is "not required". */
class NoopFiscalProvider implements FiscalProvider
{
    public function submit(Sale $sale): string
    {
        return 'not_required';
    }
}
