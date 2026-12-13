<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A kind of fixed asset: its cost, accumulated depreciation and depreciation expense accounts, and its yearly rate (straight line). */
class AssetCategory extends Model
{
    protected $fillable = ['name', 'asset_account_id', 'accumulated_account_id', 'expense_account_id', 'rate', 'from_next_month', 'is_active'];

    protected function casts(): array
    {
        return ['rate' => 'float', 'from_next_month' => 'boolean', 'is_active' => 'boolean'];
    }

    public function assetAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'asset_account_id');
    }

    public function accumulatedAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'accumulated_account_id');
    }

    public function expenseAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'expense_account_id');
    }
}
