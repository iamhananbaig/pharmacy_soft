<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** An order to a supplier: draft → sent → partial → received, or closed (short) / cancelled. */
class PurchaseOrder extends Model
{
    /** Orders still waiting for goods: their outstanding quantities count as "on order". */
    public const OPEN = ['draft', 'sent', 'partial'];

    protected $fillable = ['branch_id', 'supplier_id', 'number', 'status', 'expected_date', 'notes', 'created_by', 'sent_at'];

    protected $attributes = ['status' => 'draft'];

    protected function casts(): array
    {
        return ['expected_date' => 'date:Y-m-d', 'sent_at' => 'datetime'];
    }

    public function items(): HasMany
    {
        return $this->hasMany(PurchaseOrderItem::class)->orderBy('id');
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function grns(): HasMany
    {
        return $this->hasMany(Grn::class);
    }
}
