<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Money paid to a supplier by a branch. Never deleted: a mistake is voided (reversed in the ledger). */
class SupplierPayment extends Model
{
    public const METHODS = ['cash', 'cheque', 'bank', 'other'];

    protected $fillable = ['branch_id', 'supplier_id', 'number', 'payment_date', 'amount', 'method', 'account_id', 'drawer_user_id', 'reference', 'notes', 'created_by', 'voided_at', 'voided_by', 'void_reason'];

    protected function casts(): array
    {
        return ['payment_date' => 'date:Y-m-d', 'amount' => 'integer', 'voided_at' => 'datetime'];
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
