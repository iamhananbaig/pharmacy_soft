<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A withholding tax's rate (% for filers and non-filers) from `effective_from` until the next one for the
 * same entity types: its law `section`, `tax_code`, `description`, and the supplier `entities` it applies
 * to (aop, sole_proprietor, company; null = all).
 */
class WithholdingTaxRate extends Model
{
    public const ENTITIES = ['aop', 'sole_proprietor', 'company'];

    protected $fillable = ['withholding_tax_id', 'effective_from', 'section', 'tax_code', 'description', 'entities', 'filer_rate', 'non_filer_rate', 'created_by'];

    protected function casts(): array
    {
        return ['effective_from' => 'date:Y-m-d', 'entities' => 'array', 'filer_rate' => 'float', 'non_filer_rate' => 'float'];
    }

    /** Applies to suppliers of this entity type (a rate for every type applies to all, and to suppliers with none). */
    public function appliesTo(?string $entity): bool
    {
        return ! $this->entities || ($entity !== null && in_array($entity, $this->entities, true));
    }
}
