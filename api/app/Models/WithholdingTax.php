<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A tax withheld from supplier payments: `income` = a % of what is paid, `sales` = a % of the
 * sales tax on the bills. Its `rates` (filer and non-filer %, by entity type) are picked when paying; old ones are switched off.
 */
class WithholdingTax extends Model
{
    public const KINDS = ['income', 'sales'];

    protected $fillable = ['name', 'kind', 'account_id', 'is_active'];

    protected $attributes = ['is_active' => true];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function rates(): HasMany
    {
        return $this->hasMany(WithholdingTaxRate::class)->orderByDesc('id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /**
     * The rate for a party of `$entity` type: the newest switched-on rate that applies to it (rates have no dates —
     * an old rate is switched off). Null when none does. A party without an entity type takes a rate meant for all types.
     */
    public function rateOn(string $date, ?string $entity = null): ?WithholdingTaxRate
    {
        return $this->rates()->where('is_active', true)->get()
            ->first(fn (WithholdingTaxRate $r) => $r->appliesTo($entity));
    }
}
