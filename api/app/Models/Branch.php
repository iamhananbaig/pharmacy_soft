<?php

namespace App\Models;

use App\Support\ChartOfAccounts;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Branch extends Model
{
    protected $fillable = ['code', 'name', 'type', 'has_back_store', 'max_discount_percent', 'address', 'phone', 'licence_no', 'opening_date', 'latitude', 'longitude', 'price_list_id', 'fbr_pos_id', 'fbr_enabled', 'is_active'];

    /** Same as the column defaults, so new models serialise them before a refresh. */
    protected $attributes = ['type' => 'store', 'has_back_store' => false, 'fbr_enabled' => false, 'is_active' => true];

    /** Every branch gets its own cash account in the books. */
    protected static function booted(): void
    {
        static::created(fn (Branch $branch) => ChartOfAccounts::cashFor($branch));
    }

    /** Highest discount % a cashier may give here without a manager (the branch's own, else the shop-wide one). */
    public function discountLimit(): float
    {
        return $this->max_discount_percent ?? (float) Setting::get('sales')['max_discount_percent'];
    }

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'has_back_store' => 'boolean', 'max_discount_percent' => 'float', 'fbr_enabled' => 'boolean', 'opening_date' => 'date:Y-m-d', 'latitude' => 'float', 'longitude' => 'float'];
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'user_branches');
    }

    /** Override price list for this branch (null = main list only). */
    public function priceList(): BelongsTo
    {
        return $this->belongsTo(PriceList::class);
    }
}
