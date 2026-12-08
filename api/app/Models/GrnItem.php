<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One received line. `quantity` (paid) and `bonus_qty` (free) are in `product_unit`;
 * `unit_cost` / `mrp` are paisa per product_unit. `base_cost` (per base unit, after
 * discounts, spread over paid + free units) is fixed when the GRN is posted.
 */
class GrnItem extends Model
{
    protected $fillable = [
        'grn_id', 'product_id', 'product_unit_id', 'purchase_order_item_id', 'batch_no', 'expiry_date',
        'quantity', 'bonus_qty', 'unit_cost', 'discount_percent', 'mrp', 'base_cost', 'batch_id',
    ];

    protected $attributes = ['batch_no' => '', 'quantity' => 0, 'bonus_qty' => 0, 'discount_percent' => 0];

    protected function casts(): array
    {
        return [
            'expiry_date' => 'date:Y-m-d', 'quantity' => 'integer', 'bonus_qty' => 'integer', 'unit_cost' => 'integer',
            'discount_percent' => 'decimal:2', 'mrp' => 'integer', 'base_cost' => 'decimal:4',
        ];
    }

    public function grn(): BelongsTo
    {
        return $this->belongsTo(Grn::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(ProductUnit::class, 'product_unit_id');
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(Batch::class);
    }

    /** Paid quantity × trade price less the line discount, paisa. */
    public function amount(): int
    {
        return (int) round($this->quantity * ($this->unit_cost ?? 0) * (1 - (float) $this->discount_percent / 100));
    }
}
