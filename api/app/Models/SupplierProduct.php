<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A product as one supplier sells it: their code, last trade price (paisa per base unit), preferred flag. */
class SupplierProduct extends Model
{
    protected $fillable = ['supplier_id', 'product_id', 'supplier_sku', 'last_cost', 'last_discount_percent', 'last_received_at', 'is_preferred'];

    protected $attributes = ['is_preferred' => false];

    protected function casts(): array
    {
        return ['last_cost' => 'decimal:4', 'last_discount_percent' => 'decimal:2', 'last_received_at' => 'date:Y-m-d', 'is_preferred' => 'boolean'];
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
