<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A month's depreciation of every asset (one voucher per branch). Only the latest can be undone. */
class DepreciationRun extends Model
{
    protected $fillable = ['month', 'total', 'created_by'];

    protected function casts(): array
    {
        return ['month' => 'date:Y-m-d', 'total' => 'integer'];
    }

    public function lines(): HasMany
    {
        return $this->hasMany(DepreciationLine::class);
    }
}
