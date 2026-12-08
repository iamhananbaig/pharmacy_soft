<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Base units of a bill line taken from one batch. */
class SaleItemBatch extends Model
{
    public $timestamps = false;

    protected $fillable = ['sale_item_id', 'batch_id', 'qty', 'returned_qty', 'unit_cost'];

    protected function casts(): array
    {
        return ['qty' => 'integer', 'returned_qty' => 'integer', 'unit_cost' => 'decimal:4'];
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(Batch::class);
    }
}
