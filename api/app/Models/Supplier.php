<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Supplier extends Model
{
    protected $fillable = ['name', 'contact_person', 'phone', 'email', 'address', 'ntn', 'strn', 'cnic', 'entity_type', 'payment_terms_days', 'notes', 'is_active', 'for_goods', 'payable_account_id'];

    protected $attributes = ['payment_terms_days' => 0, 'is_active' => true, 'for_goods' => true];

    /** Withholding taxes not deducted from this supplier's payments. */
    public function taxExemptions(): BelongsToMany
    {
        return $this->belongsToMany(WithholdingTax::class, 'supplier_tax_exemptions');
    }

    /** The party's own payable ledger for expenses (null = Expenses payable). */
    public function payableAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'payable_account_id');
    }

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'for_goods' => 'boolean', 'payment_terms_days' => 'integer'];
    }
}
