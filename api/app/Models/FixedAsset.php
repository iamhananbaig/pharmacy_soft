<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One fixed asset in the register: cost, when it was bought, depreciation so far (`opening_depreciation`
 * from before the app + monthly `lines`), and its disposal. `voided_at` when its GRN was reversed.
 */
class FixedAsset extends Model
{
    protected $fillable = ['branch_id', 'asset_category_id', 'tag', 'description', 'serial_no', 'location', 'grn_id', 'supplier_id', 'acquired_on', 'cost',
        'opening_depreciation', 'depreciate_from', 'disposed_on', 'disposal_amount', 'disposal_account_id', 'disposal_reason', 'notes', 'created_by', 'voided_at'];

    protected function casts(): array
    {
        return ['acquired_on' => 'date:Y-m-d', 'depreciate_from' => 'date:Y-m-d', 'disposed_on' => 'date:Y-m-d', 'cost' => 'integer',
            'opening_depreciation' => 'integer', 'disposal_amount' => 'integer', 'voided_at' => 'datetime'];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(AssetCategory::class, 'asset_category_id');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(DepreciationLine::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function grn(): BelongsTo
    {
        return $this->belongsTo(Grn::class);
    }
}
