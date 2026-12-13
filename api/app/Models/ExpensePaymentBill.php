<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** How much of an expense bill a payment settled (counts while the payment isn't voided). */
class ExpensePaymentBill extends Model
{
    protected $fillable = ['expense_payment_id', 'expense_bill_id', 'amount'];

    protected function casts(): array
    {
        return ['amount' => 'integer'];
    }

    public function bill(): BelongsTo
    {
        return $this->belongsTo(ExpenseBill::class, 'expense_bill_id');
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(ExpensePayment::class, 'expense_payment_id');
    }
}
