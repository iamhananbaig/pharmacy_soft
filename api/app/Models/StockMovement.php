<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One stock change on one batch. Append-only. */
class StockMovement extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'branch_id', 'batch_id', 'product_id', 'source', 'qty', 'reserve_change', 'balance_after', 'reserve_after', 'unit_cost',
        'reference_type', 'reference_id', 'note', 'user_id',
    ];

    protected function casts(): array
    {
        return ['qty' => 'integer', 'reserve_change' => 'integer', 'balance_after' => 'integer', 'reserve_after' => 'integer', 'unit_cost' => 'decimal:4'];
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(Batch::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
