<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A supplier's invoice, posted by the accountant against one GRN: the amount and sales tax as on
 * the paper, and its advance income tax (236H). `difference` = amount − (GRN total + advance tax), accepted
 * with `difference_reason`. Posting adds the advance tax and the difference to the supplier's balance. Payments settle it through `SupplierPaymentInvoice`. Voided, never deleted.
 */
class SupplierInvoice extends Model
{
    protected $fillable = ['branch_id', 'supplier_id', 'grn_id', 'invoice_no', 'invoice_date', 'amount', 'sales_tax', 'advance_tax', 'difference', 'difference_reason',
        'notes', 'created_by', 'voided_at', 'voided_by', 'void_reason'];

    protected function casts(): array
    {
        return ['invoice_date' => 'date:Y-m-d', 'amount' => 'integer', 'sales_tax' => 'integer', 'advance_tax' => 'integer', 'difference' => 'integer', 'voided_at' => 'datetime'];
    }

    public function grn(): BelongsTo
    {
        return $this->belongsTo(Grn::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(SupplierPaymentInvoice::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
