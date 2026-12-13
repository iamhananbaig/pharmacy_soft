<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A withholding tax's rate (% for filers and non-filers): its law `section`, `tax_code`, `description`, and
 * the party `entities` it applies to (aop, sole_proprietor, company; null = all). Switched off when it changes.
 */
class WithholdingTaxRate extends Model
{
    public const ENTITIES = ['aop', 'sole_proprietor', 'company'];

    protected $fillable = ['withholding_tax_id', 'section', 'tax_code', 'description', 'entities', 'filer_rate', 'non_filer_rate', 'is_active', 'created_by'];

    protected function casts(): array
    {
        return ['entities' => 'array', 'filer_rate' => 'float', 'non_filer_rate' => 'float', 'is_active' => 'boolean'];
    }

    public function withholdingTax(): BelongsTo
    {
        return $this->belongsTo(WithholdingTax::class);
    }

    /** Applies to suppliers of this entity type (a rate for every type applies to all, and to suppliers with none). */
    public function appliesTo(?string $entity): bool
    {
        return ! $this->entities || ($entity !== null && in_array($entity, $this->entities, true));
    }
}
