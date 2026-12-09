<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A manual stock change (damage, loss, found, correction) or an expiry write-off. Its lines are its movements. */
class StockAdjustment extends Model
{
    public const REASONS = ['damaged', 'lost', 'found', 'correction', 'expired', 'count', 'other'];

    protected $fillable = ['branch_id', 'reason', 'note', 'value', 'user_id'];

    protected function casts(): array
    {
        return ['value' => 'integer'];
    }

    public function movements(): HasMany
    {
        return $this->hasMany(StockMovement::class, 'reference_id')->where('reference_type', 'StockAdjustment');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
