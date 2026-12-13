<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One debit or credit of a journal entry, in paisa, for one branch. */
class JournalLine extends Model
{
    public $timestamps = false;

    protected $fillable = ['journal_entry_id', 'account_id', 'branch_id', 'entry_date', 'debit', 'credit', 'memo'];

    protected function casts(): array
    {
        return ['entry_date' => 'date:Y-m-d', 'cleared_on' => 'date:Y-m-d', 'debit' => 'integer', 'credit' => 'integer'];
    }

    public function entry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'journal_entry_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }
}
