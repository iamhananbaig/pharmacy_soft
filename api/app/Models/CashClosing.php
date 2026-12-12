<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One shift of a cashier's drawer at a branch (after the previous closing up to `period_to`), counted. Final once saved. */
class CashClosing extends Model
{
    protected $fillable = [
        'branch_id', 'date', 'user_id', 'shift', 'period_from', 'period_to', 'sales_count', 'gross_amount', 'voided_count', 'voided_amount', 'refunds', 'receipts', 'payouts',
        'credit_amount', 'non_cash_amount', 'card_count', 'card_amount', 'card_slips', 'card_settled', 'card_variance', 'expected_cash', 'opening_float',
        'counted_cash', 'denominations', 'variance', 'note', 'closed_by',
    ];

    protected function casts(): array
    {
        return ['date' => 'date:Y-m-d', 'period_from' => 'datetime', 'period_to' => 'datetime', 'denominations' => 'array'];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function cashier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function closer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }
}
