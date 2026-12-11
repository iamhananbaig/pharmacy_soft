<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** How much of one branch's takings on one day a settlement covered. */
class SettlementDay extends Model
{
    public $timestamps = false;

    protected $fillable = ['settlement_id', 'branch_id', 'date', 'amount'];

    protected function casts(): array
    {
        return ['date' => 'date:Y-m-d', 'amount' => 'integer'];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }
}
