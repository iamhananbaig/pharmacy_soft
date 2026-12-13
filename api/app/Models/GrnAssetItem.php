<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A line of a fixed-asset GRN: typed, not a catalogue product. Posting makes one register entry per unit. */
class GrnAssetItem extends Model
{
    protected $fillable = ['grn_id', 'description', 'asset_category_id', 'quantity', 'unit_cost', 'serial_no', 'location'];

    protected function casts(): array
    {
        return ['quantity' => 'integer', 'unit_cost' => 'integer'];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(AssetCategory::class, 'asset_category_id');
    }
}
