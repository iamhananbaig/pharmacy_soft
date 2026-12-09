<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Stock of one product in one branch with one batch no. / expiry. Quantities are base
 * units; `unit_cost` and `mrp` are paisa per base unit (decimals).
 * Change `qty_on_hand` only through StockService, which writes the movement.
 */
class Batch extends Model
{
    protected $fillable = ['branch_id', 'product_id', 'batch_no', 'expiry_date', 'mfg_date', 'qty_on_hand', 'reserve_qty', 'unit_cost', 'mrp', 'supplier_id'];

    protected $attributes = ['batch_no' => '', 'qty_on_hand' => 0, 'reserve_qty' => 0, 'unit_cost' => 0];

    protected function casts(): array
    {
        return [
            'expiry_date' => 'date:Y-m-d',
            'mfg_date' => 'date:Y-m-d',
            'qty_on_hand' => 'integer',
            'reserve_qty' => 'integer',
            'unit_cost' => 'decimal:4',
            'mrp' => 'decimal:4',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function movements(): HasMany
    {
        return $this->hasMany(StockMovement::class);
    }

    /** Expiry before today. A batch without expiry never expires. */
    public function isExpired(): bool
    {
        return $this->expiry_date !== null && $this->expiry_date->lt(today());
    }

    public function scopeSellable(Builder $q): void
    {
        $q->where(fn ($q) => $q->whereNull('expiry_date')->orWhere('expiry_date', '>=', today()->toDateString()));
    }

    public function scopeExpired(Builder $q): void
    {
        $q->whereNotNull('expiry_date')->where('expiry_date', '<', today()->toDateString());
    }
}
