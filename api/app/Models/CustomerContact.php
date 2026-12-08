<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A person allowed to buy on a corporate account. */
class CustomerContact extends Model
{
    protected $fillable = ['customer_id', 'name', 'employee_no', 'phone', 'monthly_limit', 'is_active'];

    protected $attributes = ['is_active' => true];

    protected function casts(): array
    {
        return ['monthly_limit' => 'integer', 'is_active' => 'boolean'];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }
}
