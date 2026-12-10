<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A cashier asks a manager (`sales:discount-override`) to allow a bill's discount above the
 * branch limit. Approved → the till sells that bill (same `client_ref`) with those discounts
 * at most, once (`used`).
 */
class DiscountRequest extends Model
{
    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    public const USED = 'used';

    public const CANCELLED = 'cancelled';

    protected $fillable = ['branch_id', 'requested_by', 'client_ref', 'customer_id', 'items', 'bill_discount', 'lines', 'gross', 'discount', 'limit_percent',
        'note', 'status', 'reviewed_by', 'review_note', 'reviewed_at', 'sale_id'];

    protected $attributes = ['status' => self::PENDING];

    protected function casts(): array
    {
        return ['items' => 'array', 'bill_discount' => 'array', 'lines' => 'array', 'gross' => 'integer', 'discount' => 'integer', 'limit_percent' => 'float', 'reviewed_at' => 'datetime'];
    }

    /**
     * product unit id → highest own discount % approved for it (the line's % plus its share of
     * a bill discount, as the manager saw it).
     */
    public function approvedPercents(): array
    {
        $out = [];
        foreach ($this->items as $i) {
            $pct = (float) ($i['effective_percent'] ?? $i['discount_percent']);
            $out[$i['product_unit_id']] = max($out[$i['product_unit_id']] ?? 0, $pct);
        }

        return $out;
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }
}
