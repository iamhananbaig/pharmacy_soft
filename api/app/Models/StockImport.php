<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** An opening-stock upload for one branch: draft → posted → (reversed). */
class StockImport extends Model
{
    protected $fillable = ['branch_id', 'status', 'name', 'created_by', 'posted_by', 'posted_at', 'reversed_by', 'reversed_at'];

    protected $attributes = ['status' => 'draft'];

    protected function casts(): array
    {
        return ['posted_at' => 'datetime', 'reversed_at' => 'datetime'];
    }

    public function rows(): HasMany
    {
        return $this->hasMany(StockImportRow::class)->orderBy('row_no')->orderBy('id');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function poster(): BelongsTo
    {
        return $this->belongsTo(User::class, 'posted_by');
    }
}
