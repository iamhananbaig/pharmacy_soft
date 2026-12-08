<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Ordered in `product_unit`; `received_qty` is base units (paid) from posted GRNs. */
class PurchaseOrderItem extends Model
{
    protected $fillable = ['purchase_order_id', 'product_id', 'product_unit_id', 'quantity', 'bonus_qty', 'unit_cost', 'received_qty'];

    protected $attributes = ['bonus_qty' => 0, 'received_qty' => 0];

    protected function casts(): array
    {
        return ['quantity' => 'integer', 'bonus_qty' => 'integer', 'unit_cost' => 'integer', 'received_qty' => 'integer'];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(ProductUnit::class, 'product_unit_id');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class, 'purchase_order_id');
    }

    /** Base units still to come. */
    public function outstanding(): int
    {
        return max(0, $this->quantity * $this->unit->multiplier - $this->received_qty);
    }
}
