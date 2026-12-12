<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One bill. Money in paisa; `total` includes tax and rounding. Voided sales stay, marked. */
class Sale extends Model
{
    protected $fillable = [
        'branch_id', 'number', 'client_ref', 'user_id', 'customer_id', 'customer_contact_id', 'price_list_id', 'discount_request_id',
        'patient_name', 'doctor_name', 'reference', 'subtotal', 'discount_total', 'bill_discount_type', 'bill_discount_value', 'tax_total', 'rounding', 'total',
        'credit_amount', 'amount_received', 'change', 'notes', 'voided_at', 'voided_by',
        'fiscal_invoice_no', 'fiscal_status', 'fiscal_submitted_at',
    ];

    protected function casts(): array
    {
        return [
            'subtotal' => 'integer', 'discount_total' => 'integer', 'tax_total' => 'integer', 'rounding' => 'integer', 'total' => 'integer',
            'credit_amount' => 'integer', 'amount_received' => 'integer', 'change' => 'integer',
            'voided_at' => 'datetime', 'fiscal_submitted_at' => 'datetime',
        ];
    }

    public function items(): HasMany
    {
        return $this->hasMany(SaleItem::class)->orderBy('id');
    }

    public function deals(): HasMany
    {
        return $this->hasMany(SaleDeal::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(SalePayment::class)->orderBy('id');
    }

    public function returns(): HasMany
    {
        return $this->hasMany(SaleReturn::class)->orderBy('id');
    }

    public function voidRequests(): HasMany
    {
        return $this->hasMany(VoidRequest::class)->orderByDesc('id');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function cashier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** Who voided it (the manager who approved, or a manager voiding directly). */
    public function voider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'voided_by');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(CustomerContact::class, 'customer_contact_id');
    }
}
