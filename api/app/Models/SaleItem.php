<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A bill line in any pack unit; price, discount and tax as they were when sold. */
class SaleItem extends Model
{
    protected $fillable = [
        'sale_id', 'product_id', 'product_unit_id', 'quantity', 'base_qty', 'unit_price', 'price_list_id', 'price_source',
        'discount_percent', 'discount_amount', 'deal_discount', 'bill_discount', 'tax_rate', 'tax_amount', 'total', 'cost', 'above_mrp', 'scanned_batch_id', 'returned_qty',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer', 'base_qty' => 'integer', 'unit_price' => 'integer', 'discount_percent' => 'decimal:2',
            'discount_amount' => 'integer', 'tax_rate' => 'decimal:2', 'tax_amount' => 'integer', 'total' => 'integer',
            'cost' => 'integer', 'above_mrp' => 'boolean', 'returned_qty' => 'integer',
        ];
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(ProductUnit::class, 'product_unit_id');
    }

    public function batches(): HasMany
    {
        return $this->hasMany(SaleItemBatch::class)->orderBy('id');
    }
}
