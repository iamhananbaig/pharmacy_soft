<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Money paid to a supplier by a branch. `amount` is paid out; `settled` is taken off what the branch
 * owes = amount + advance adjusted + tax withheld; `invoices` say which supplier invoices it settled. Never deleted:
 * a mistake is voided (reversed in the ledger).
 */
class SupplierPayment extends Model
{
    public const METHODS = ['cash', 'cheque', 'bank', 'other'];

    protected $fillable = ['branch_id', 'supplier_id', 'number', 'payment_date', 'amount', 'settled', 'advance_adjusted', 'tax_withheld', 'adjustments', 'method', 'account_id', 'drawer_user_id', 'reference', 'notes', 'created_by', 'voided_at', 'voided_by', 'void_reason'];

    protected function casts(): array
    {
        return ['payment_date' => 'date:Y-m-d', 'amount' => 'integer', 'settled' => 'integer', 'advance_adjusted' => 'integer', 'tax_withheld' => 'integer', 'adjustments' => 'array', 'voided_at' => 'datetime'];
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(SupplierPaymentInvoice::class);
    }

    public function adjustments(): HasMany
    {
        return $this->hasMany(SupplierAdvanceAdjustment::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
