<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Items brought back from a sale: stock goes back to the batches they came from. */
class SaleReturn extends Model
{
    protected $fillable = ['branch_id', 'sale_id', 'number', 'client_ref', 'reason', 'refund_method', 'total', 'rounding', 'user_id'];

    protected function casts(): array
    {
        return ['total' => 'integer', 'rounding' => 'integer'];
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(SaleReturnItem::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
