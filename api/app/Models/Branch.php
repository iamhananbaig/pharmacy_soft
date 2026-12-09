<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Branch extends Model
{
    protected $fillable = ['code', 'name', 'type', 'has_back_store', 'address', 'phone', 'licence_no', 'opening_date', 'latitude', 'longitude', 'price_list_id', 'fbr_pos_id', 'fbr_enabled', 'is_active'];

    /** Same as the column defaults, so new models serialise them before a refresh. */
    protected $attributes = ['type' => 'store', 'has_back_store' => false, 'fbr_enabled' => false, 'is_active' => true];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'has_back_store' => 'boolean', 'fbr_enabled' => 'boolean', 'opening_date' => 'date:Y-m-d', 'latitude' => 'float', 'longitude' => 'float'];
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
