<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Staff ask to take items back; a manager (`sales:return-approve`) approves — the return is made
 * then, as the person who asked (their drawer pays a cash refund) — or rejects.
 */
class ReturnRequest extends Model
{
    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    public const CANCELLED = 'cancelled';

    protected $fillable = ['branch_id', 'sale_id', 'requested_by', 'client_ref', 'reason', 'refund_method', 'items', 'amount', 'status',
        'reviewed_by', 'review_note', 'reviewed_at', 'sale_return_id'];

    protected $attributes = ['status' => self::PENDING];

    protected function casts(): array
    {
        return ['items' => 'array', 'reviewed_at' => 'datetime'];
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function saleReturn(): BelongsTo
    {
        return $this->belongsTo(SaleReturn::class);
    }
}
