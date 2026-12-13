<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Part of an advance used up by a payment (counts only while that payment isn't voided). */
class SupplierAdvanceAdjustment extends Model
{
    protected $fillable = ['supplier_payment_id', 'supplier_advance_id', 'amount'];

    protected function casts(): array
    {
        return ['amount' => 'integer'];
    }

    public function advance(): BelongsTo
    {
        return $this->belongsTo(SupplierAdvance::class, 'supplier_advance_id');
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(SupplierPayment::class, 'supplier_payment_id');
    }
}
