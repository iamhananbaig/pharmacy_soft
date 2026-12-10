<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** What one deal took off one sale (its lines carry the split in `sale_items.deal_discount`). */
class SaleDeal extends Model
{
    public $timestamps = false;

    protected $fillable = ['sale_id', 'deal_id', 'name', 'discount'];

    protected function casts(): array
    {
        return ['discount' => 'integer'];
    }
}
