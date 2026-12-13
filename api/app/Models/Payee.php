<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Someone expenses are owed to (landlord, K-Electric, staff…): tax details decide what is withheld when paid. */
class Payee extends Model
{
    protected $fillable = ['name', 'phone', 'ntn', 'cnic', 'entity_type', 'income_tax_filer', 'notes', 'is_active'];

    protected $attributes = ['income_tax_filer' => true, 'is_active' => true];

    protected function casts(): array
    {
        return ['income_tax_filer' => 'boolean', 'is_active' => 'boolean'];
    }
}
