<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Withheld tax paid to FBR (CPR / challan no.), covering chosen deductions. Voided, never deleted. */
class WithholdingDeposit extends Model
{
    protected $fillable = ['withholding_tax_id', 'number', 'deposit_date', 'cpr_no', 'amount', 'account_id', 'notes', 'created_by', 'voided_at', 'voided_by', 'void_reason'];

    protected function casts(): array
    {
        return ['deposit_date' => 'date:Y-m-d', 'amount' => 'integer', 'voided_at' => 'datetime'];
    }

    public function tax(): BelongsTo
    {
        return $this->belongsTo(WithholdingTax::class, 'withholding_tax_id');
    }

    public function deductions(): HasMany
    {
        return $this->hasMany(WithholdingDeduction::class);
    }
}
