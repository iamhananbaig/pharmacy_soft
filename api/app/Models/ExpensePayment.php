<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Payment of chosen expense bills: `settled` off the bills, `tax_withheld`, `amount` paid out. Voided, never deleted. */
class ExpensePayment extends Model
{
    protected $fillable = ['branch_id', 'payee_id', 'number', 'payment_date', 'settled', 'tax_withheld', 'adjustments', 'amount', 'method', 'account_id', 'drawer_user_id',
        'reference', 'notes', 'created_by', 'voided_at', 'voided_by', 'void_reason'];

    protected function casts(): array
    {
        return ['payment_date' => 'date:Y-m-d', 'settled' => 'integer', 'tax_withheld' => 'integer', 'adjustments' => 'array', 'amount' => 'integer', 'voided_at' => 'datetime'];
    }

    public function payee(): BelongsTo
    {
        return $this->belongsTo(Supplier::class, 'payee_id');
    }

    public function bills(): HasMany
    {
        return $this->hasMany(ExpensePaymentBill::class);
    }
}
