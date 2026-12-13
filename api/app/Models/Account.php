<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An account of the chart. Groups (`is_group`) only add up their children; entries post to
 * the others. `kind` cash / bank / wallet = money accounts (expenses and transfers are paid
 * from them); a cash account belongs to one branch.
 */
class Account extends Model
{
    public const TYPES = ['asset', 'liability', 'equity', 'income', 'expense'];

    public const KINDS = ['general', 'cash', 'bank', 'wallet'];

    protected $fillable = ['code', 'name', 'type', 'parent_id', 'is_group', 'system_key', 'kind', 'withholding_tax_id', 'branch_id', 'bank_name', 'account_number', 'description', 'is_active'];

    protected $attributes = ['is_group' => false, 'kind' => 'general', 'is_active' => true];

    protected function casts(): array
    {
        return ['is_group' => 'boolean', 'is_active' => 'boolean'];
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** Assets and expenses grow with debits; liabilities, equity and income with credits. */
    public function isDebitNormal(): bool
    {
        return in_array($this->type, ['asset', 'expense'], true);
    }

    public function isMoney(): bool
    {
        return in_array($this->kind, ['cash', 'bank', 'wallet'], true);
    }

    public function label(): string
    {
        return "{$this->code} {$this->name}";
    }
}
