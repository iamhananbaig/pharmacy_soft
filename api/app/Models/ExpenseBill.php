<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An expense recorded before it is paid: Dr the expense / Cr Expenses payable, posted at once.
 * Payments settle it through `ExpensePaymentBill`;
 */
class ExpenseBill extends Model
{
    protected $fillable = ['branch_id', 'payee_id', 'account_id', 'payable_account_id', 'number', 'bill_no', 'bill_date', 'amount', 'advance_tax', 'notes',
        'created_by', 'voided_at', 'voided_by', 'void_reason'];

    protected function casts(): array
    {
        return ['bill_date' => 'date:Y-m-d', 'amount' => 'integer', 'advance_tax' => 'integer', 'voided_at' => 'datetime'];
    }

    public function payee(): BelongsTo
    {
        return $this->belongsTo(Supplier::class, 'payee_id');
    }

    /** Where it is owed: the party's ledger when the bill was recorded, else Expenses payable. */
    public function payableAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'payable_account_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(ExpensePaymentBill::class);
    }
}
