<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Tax withheld from one supplier payment or advance: the rate used (filer or not), the amount it
 * was worked out on and the amount (`reason` when it differs from base × rate). `withholding_deposit_id`
 * once paid to FBR.
 */
class WithholdingDeduction extends Model
{
    protected $fillable = ['branch_id', 'supplier_id', 'payee_id', 'withholding_tax_id', 'withholding_tax_rate_id', 'source_type', 'source_id', 'deduction_date', 'filer', 'rate', 'section', 'tax_code', 'base', 'amount', 'reason', 'withholding_deposit_id'];

    protected function casts(): array
    {
        return ['deduction_date' => 'date:Y-m-d', 'filer' => 'boolean', 'rate' => 'float', 'base' => 'integer', 'amount' => 'integer'];
    }

    public function tax(): BelongsTo
    {
        return $this->belongsTo(WithholdingTax::class, 'withholding_tax_id');
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function payee(): BelongsTo
    {
        return $this->belongsTo(Payee::class);
    }

    public function deposit(): BelongsTo
    {
        return $this->belongsTo(WithholdingDeposit::class, 'withholding_deposit_id');
    }
}
