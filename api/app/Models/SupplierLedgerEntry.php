<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** What a branch owes a supplier, one row per event. Append-only; `amount` + = owed more. */
class SupplierLedgerEntry extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['branch_id', 'supplier_id', 'entry_date', 'type', 'amount', 'description', 'reference_type', 'reference_id', 'created_by'];

    protected function casts(): array
    {
        return ['entry_date' => 'date:Y-m-d', 'amount' => 'integer'];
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
