<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A cashier's drawer for one day at one branch, counted. Final once saved. */
class CashClosing extends Model
{
    protected $fillable = [
        'branch_id', 'date', 'user_id', 'sales_count', 'gross_amount', 'voided_count', 'voided_amount', 'refunds', 'receipts', 'payouts',
        'credit_amount', 'non_cash_amount', 'expected_cash', 'opening_float', 'counted_cash', 'variance', 'note', 'closed_by',
    ];

    protected function casts(): array
    {
        return ['date' => 'date:Y-m-d'];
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
