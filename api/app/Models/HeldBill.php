<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A bill parked at the till, picked up later on any till of the branch. */
class HeldBill extends Model
{
    /** Held bills older than this are dropped (a forgotten bill shouldn't sit there for ever). */
    public const KEEP_DAYS = 3;

    /** At most this many parked per branch. */
    public const MAX_PER_BRANCH = 30;

    protected $fillable = ['branch_id', 'user_id', 'label', 'payload', 'item_count', 'total'];

    protected function casts(): array
    {
        return ['payload' => 'array', 'item_count' => 'integer', 'total' => 'integer'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
