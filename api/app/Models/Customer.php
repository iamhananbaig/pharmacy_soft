<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A credit or corporate account, usable at every branch. `credit_limit` null = no limit. */
class Customer extends Model
{
    public const TYPES = ['credit', 'corporate'];

    protected $fillable = ['code', 'type', 'name', 'phone', 'cnic', 'ntn', 'address', 'credit_limit', 'payment_terms_days', 'price_list_id', 'is_on_hold', 'notes', 'is_active'];

    protected $attributes = ['type' => 'credit', 'payment_terms_days' => 30, 'is_on_hold' => false, 'is_active' => true];

    protected function casts(): array
    {
        return ['credit_limit' => 'integer', 'payment_terms_days' => 'integer', 'is_on_hold' => 'boolean', 'is_active' => 'boolean'];
    }

    public function contacts(): HasMany
    {
        return $this->hasMany(CustomerContact::class)->orderBy('name');
    }

    public function priceList(): BelongsTo
    {
        return $this->belongsTo(PriceList::class);
    }

    public function ledger(): HasMany
    {
        return $this->hasMany(CustomerLedgerEntry::class);
    }
}
