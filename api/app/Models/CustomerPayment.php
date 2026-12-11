<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Money received on a customer's account, at any branch. Voided, never deleted. */
class CustomerPayment extends Model
{
    public const METHODS = ['cash', 'cheque', 'bank_transfer', 'card', 'jazzcash', 'easypaisa'];

    protected $fillable = ['branch_id', 'customer_id', 'number', 'payment_date', 'amount', 'method', 'account_id', 'reference', 'notes', 'created_by', 'voided_at', 'voided_by', 'void_reason'];

    protected function casts(): array
    {
        return ['payment_date' => 'date:Y-m-d', 'amount' => 'integer', 'voided_at' => 'datetime'];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
