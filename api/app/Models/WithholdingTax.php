<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A tax withheld from supplier payments: `income` = a % of what is paid, `sales` = a % of the
 * sales tax on the bills. Rates change over time (`rates`, by effective date), filer and non-filer apart.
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
        return $this->hasMany(WithholdingTaxRate::class)->orderByDesc('effective_from');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /**
     * The rate in force on $date (Y-m-d) for a supplier of `$entity` type: the latest-starting rate that applies
     * to it. Null when none does. A supplier without an entity type takes a rate meant for all types.
     */
    public function rateOn(string $date, ?string $entity = null): ?WithholdingTaxRate
    {
        return $this->rates()->where('effective_from', '<=', $date)->get()
            ->first(fn (WithholdingTaxRate $r) => $r->appliesTo($entity));
    }
}
