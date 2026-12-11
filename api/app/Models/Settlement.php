<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Money a bank / wallet provider paid out for card or wallet takings — one or more days, in full or short. Reversed, never deleted. */
class Settlement extends Model
{
    protected $fillable = ['number', 'method', 'clearing_account_id', 'bank_account_id', 'settlement_date', 'received', 'written_off', 'reference', 'notes', 'journal_entry_id', 'created_by', 'reversed_at', 'reversed_by'];

    protected function casts(): array
    {
        return ['settlement_date' => 'date:Y-m-d', 'received' => 'integer', 'written_off' => 'integer', 'reversed_at' => 'datetime'];
    }

    public function days(): HasMany
    {
        return $this->hasMany(SettlementDay::class);
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'bank_account_id');
    }

    public function entry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'journal_entry_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
