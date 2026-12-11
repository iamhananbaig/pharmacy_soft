<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** How a bill was paid; a split bill has several. `credit` = on the customer's account. */
class SalePayment extends Model
{
    public $timestamps = false;

    protected $fillable = ['sale_id', 'method', 'amount', 'fee', 'reference'];

    protected function casts(): array
    {
        return ['amount' => 'integer', 'fee' => 'integer'];
    }
}
