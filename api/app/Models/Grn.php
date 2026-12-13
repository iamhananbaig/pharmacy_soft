<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** Goods received note (a supplier's invoice / delivery): draft → posted → (reversed). */
class Grn extends Model
{
    protected $fillable = [
        'branch_id', 'supplier_id', 'purchase_order_id', 'number', 'kind', 'status', 'to_shelf', 'supplier_invoice_no', 'invoice_date',
        'discount', 'other_charges', 'total', 'notes', 'created_by', 'posted_by', 'posted_at', 'reversed_by', 'reversed_at',
    ];

    protected $attributes = ['status' => 'draft', 'to_shelf' => false, 'discount' => 0, 'other_charges' => 0, 'total' => 0];

    protected function casts(): array
    {
        return [
            'invoice_date' => 'date:Y-m-d', 'posted_at' => 'datetime', 'reversed_at' => 'datetime',
            'discount' => 'integer', 'other_charges' => 'integer', 'total' => 'integer', 'to_shelf' => 'boolean',
        ];
    }

    public function items(): HasMany
    {
        return $this->hasMany(GrnItem::class)->orderBy('id');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function poster(): BelongsTo
    {
        return $this->belongsTo(User::class, 'posted_by');
    }

    /** Lines of a fixed-asset GRN (`kind` = asset). */
    public function assetItems(): HasMany
    {
        return $this->hasMany(GrnAssetItem::class);
    }

    /** The supplier's invoice posted against it (not voided). */
    public function invoice(): HasOne
    {
        return $this->hasOne(SupplierInvoice::class)->whereNull('voided_at');
    }
}
