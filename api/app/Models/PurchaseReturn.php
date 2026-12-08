<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Stock sent back to a supplier; `total` is the credit expected (paisa). */
class PurchaseReturn extends Model
{
    public const REASONS = ['expired', 'near-expiry', 'damaged', 'wrong-item', 'excess', 'other'];

    protected $fillable = ['branch_id', 'supplier_id', 'number', 'reason', 'notes', 'total', 'created_by'];

    protected function casts(): array
    {
        return ['total' => 'integer'];
    }

    public function items(): HasMany
    {
        return $this->hasMany(PurchaseReturnItem::class)->orderBy('id');
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
