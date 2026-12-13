<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Money paid to a supplier ahead of their bills — generally or against a purchase order. `amount`
 * is what it settles later (paid + tax withheld when it was paid); payments use it up through
 * `adjustments`. Never deleted: voided while nothing has used it.
 */
class SupplierAdvance extends Model
{
    protected $fillable = ['branch_id', 'supplier_id', 'purchase_order_id', 'number', 'advance_date', 'amount', 'paid', 'tax_withheld', 'method', 'account_id',
        'reference', 'notes', 'created_by', 'voided_at', 'voided_by', 'void_reason'];

    protected function casts(): array
    {
        return ['advance_date' => 'date:Y-m-d', 'amount' => 'integer', 'paid' => 'integer', 'tax_withheld' => 'integer', 'voided_at' => 'datetime'];
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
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
