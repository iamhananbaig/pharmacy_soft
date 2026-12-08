<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** What a customer owes, one row per event, all branches. Append-only; `amount` + = owes more. */
class CustomerLedgerEntry extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['customer_id', 'branch_id', 'customer_contact_id', 'entry_date', 'type', 'amount', 'description', 'reference_type', 'reference_id', 'created_by'];

    protected function casts(): array
    {
        return ['entry_date' => 'date:Y-m-d', 'amount' => 'integer'];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(CustomerContact::class, 'customer_contact_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
