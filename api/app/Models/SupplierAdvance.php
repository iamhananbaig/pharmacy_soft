<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Money paid to a supplier ahead of their bills — generally or against a purchase order — net: no tax is
 * taken off it (tax is withheld on the whole invoice when it is paid). Payments use it up, in part or whole,
 * through `adjustments`. Never deleted: voided while nothing has used it.
 */
class SupplierAdvance extends Model
{
    protected $fillable = ['branch_id', 'supplier_id', 'purchase_order_id', 'number', 'advance_date', 'amount', 'method', 'account_id',
        'reference', 'notes', 'created_by', 'voided_at', 'voided_by', 'void_reason'];

    protected function casts(): array
    {
        return ['advance_date' => 'date:Y-m-d', 'amount' => 'integer', 'voided_at' => 'datetime'];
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
