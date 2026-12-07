<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One pack level of a product: base unit (multiplier 1), strip (×10), box (×100)… */
class ProductUnit extends Model
{
    protected $fillable = ['product_id', 'name', 'multiplier', 'is_purchase_unit', 'is_sale_unit', 'is_active'];

    protected $attributes = ['is_purchase_unit' => false, 'is_sale_unit' => true, 'is_active' => true];

    protected function casts(): array
    {
        return [
            'multiplier' => 'integer',
            'is_purchase_unit' => 'boolean',
            'is_sale_unit' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function barcodes(): HasMany
    {
        return $this->hasMany(ProductBarcode::class);
    }

    public function isBase(): bool
    {
        return $this->multiplier === 1;
    }
}
