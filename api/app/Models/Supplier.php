<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Supplier extends Model
{
    protected $fillable = ['name', 'contact_person', 'phone', 'email', 'address', 'ntn', 'strn', 'entity_type', 'income_tax_filer', 'sales_tax_filer', 'payment_terms_days', 'notes', 'is_active'];

    protected $attributes = ['payment_terms_days' => 0, 'is_active' => true, 'income_tax_filer' => true, 'sales_tax_filer' => true];

    /** Withholding taxes not deducted from this supplier's payments. */
    public function taxExemptions(): BelongsToMany
    {
        return $this->belongsToMany(WithholdingTax::class, 'supplier_tax_exemptions');
    }

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'payment_terms_days' => 'integer', 'income_tax_filer' => 'boolean', 'sales_tax_filer' => 'boolean'];
    }
}
