<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** The main list (exactly one, `is_main`) or an override list for a branch or customer. */
class PriceList extends Model
{
    protected $fillable = ['name', 'discount_percent', 'is_active'];

    protected $attributes = ['is_main' => false, 'is_active' => true];

    protected function casts(): array
    {
        return ['is_main' => 'boolean', 'is_active' => 'boolean', 'discount_percent' => 'decimal:2'];
    }

    public static function main(): self
    {
        return static::where('is_main', true)->firstOrFail();
    }

    public function items(): HasMany
    {
        return $this->hasMany(PriceListItem::class);
    }

    public function branches(): HasMany
    {
        return $this->hasMany(Branch::class);
    }
}
