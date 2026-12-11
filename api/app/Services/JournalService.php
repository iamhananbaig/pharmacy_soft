<?php

namespace App\Services;

use App\Exceptions\BusinessRuleException;
use App\Models\Account;
use App\Models\Branch;
use App\Models\JournalEntry;
use App\Support\AccountsConfig;
use App\Support\Activity;
use App\Support\ChartOfAccounts;
use App\Support\Sequence;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * The only way into the books. Every entry balances (debits = credits), posts only to active
 * accounts that aren't groups, never before the books start or inside a closed month, and is
 * never edited afterwards — `reverse()` posts the opposite entry.
 */
class JournalService
{
    /**
     * @param  array{branch: Branch, date: string, type: string, memo: string, payee?: ?string, reference?: ?string, source?: ?Model, drawer_user_id?: ?int, manual?: bool, reversal_of_id?: ?int}  $h
     * @param  array<int, array{account: Account, debit?: int, credit?: int, memo?: ?string, branch_id?: int}>  $lines  amounts in paisa; `branch_id` books a line to another branch
     */
    public function post(array $h, array $lines): JournalEntry
    {
        $manual = $h['manual'] ?? false;
        $date = $h['date'];
        $this->assertOpen($date, $manual);

        $debits = 0;
        $credits = 0;
        $rows = [];
        foreach ($lines as $i => $line) {
            /** @var Account $account */
            $account = $line['account'];
            $dr = (int) ($line['debit'] ?? 0);
            $cr = (int) ($line['credit'] ?? 0);
            $n = $i + 1;
            if ($dr < 0 || $cr < 0 || ($dr > 0) === ($cr > 0)) {
                throw new BusinessRuleException("Line {$n}: put an amount in either debit or credit.");
            }
            if ($account->is_group) {
                throw new BusinessRuleException("Line {$n}: {$account->label()} is a group — pick an account inside it.");
            }
            if (! $account->is_active) {
                throw new BusinessRuleException("Line {$n}: {$account->label()} is inactive.");
            }
            if ($manual && in_array($account->system_key, ChartOfAccounts::CONTROL, true) && $h['type'] !== 'opening') {
                throw new BusinessRuleException("Line {$n}: {$account->label()} follows the customer, supplier and stock records — it is posted automatically (and in the opening entry) only.");
            }
            $debits += $dr;
            $credits += $cr;
            $rows[] = [
                'account_id' => $account->id,
                // A branch's cash account always books to that branch.
                'branch_id' => $account->branch_id ?? ($line['branch_id'] ?? $h['branch']->id),
                'entry_date' => $date,
                'debit' => $dr,
                'credit' => $cr,
                'memo' => isset($line['memo']) ? mb_substr((string) $line['memo'], 0, 255) : null,
            ];
        }
        if (count($rows) < 2) {
            throw new BusinessRuleException('An entry needs at least two lines.');
        }
        if ($debits !== $credits) {
            throw new BusinessRuleException('Debits ('.number_format($debits / 100, 2).') and credits ('.number_format($credits / 100, 2).') must be equal.');
        }

        return DB::transaction(function () use ($h, $rows, $debits, $date, $manual) {
            $entry = JournalEntry::create([
                'number' => Sequence::monthly('JV'),
                'entry_date' => $date,
                'branch_id' => $h['branch']->id,
                'type' => $h['type'],
                'memo' => mb_substr($h['memo'], 0, 255),
                'payee' => $h['payee'] ?? null,
                'reference' => $h['reference'] ?? null,
                'source_type' => isset($h['source']) ? class_basename($h['source']) : null,
                'source_id' => isset($h['source']) ? $h['source']->getKey() : null,
                'reversal_of_id' => $h['reversal_of_id'] ?? null,
                'drawer_user_id' => $h['drawer_user_id'] ?? null,
                'total' => $debits,
                'created_by' => auth()->id(),
            ]);
            $entry->lines()->createMany($rows);
            if ($manual) {
                Activity::log('journal.posted', JournalEntry::typeLabel($entry->type)." {$entry->number}: {$entry->memo}", $entry, [
                    'date' => $date, 'total' => $debits,
                ]);
            }

            return $entry->load('lines.account');
        });
    }

    /** Posts the opposite of $entry on $date. Automatic entries are reversed through their document (void, GRN reversal…), not here. */
    public function reverse(JournalEntry $entry, string $date, string $reason, bool $manual = true): JournalEntry
    {
        return DB::transaction(function () use ($entry, $date, $reason, $manual) {
            $entry = JournalEntry::whereKey($entry->id)->lockForUpdate()->firstOrFail();
            if ($entry->type === 'reversal') {
                throw new BusinessRuleException('A reversal can’t itself be reversed — post a new entry instead.');
            }
            if ($manual && ! in_array($entry->type, JournalEntry::MANUAL_TYPES, true)) {
                throw new BusinessRuleException('This entry was posted automatically. Undo the document it came from (void the sale, reverse the GRN…) instead.');
            }
            if (JournalEntry::where('reversal_of_id', $entry->id)->exists()) {
                throw new BusinessRuleException("{$entry->number} has already been reversed.");
            }
            if ($date < $entry->entry_date->toDateString()) {
                throw new BusinessRuleException('The reversal can’t be dated before the entry it reverses.');
            }
            $entry->load('lines.account', 'branch');
            $reversal = $this->post([
                'branch' => $entry->branch,
                'date' => $date,
                'type' => 'reversal',
                'memo' => "Reversal of {$entry->number} — {$reason}",
                'payee' => $entry->payee,
                'reference' => $entry->reference,
                'source' => $entry,
                'reversal_of_id' => $entry->id,
                'drawer_user_id' => $entry->drawer_user_id,
                'manual' => false,
            ], $entry->lines->map(fn ($l) => ['account' => $l->account, 'debit' => $l->credit, 'credit' => $l->debit, 'memo' => $l->memo])->all());
            if ($manual) {
                Activity::log('journal.reversed', "Reversed {$entry->number}: {$reason}", $entry, ['reversal' => $reversal->number]);
            }

            return $reversal;
        });
    }

    /** Whether automatic entries are made for a document dated $date (on or after the books start). */
    public static function books(string $date): bool
    {
        $start = AccountsConfig::startDate();

        return $start !== null && $date >= $start;
    }

    private function assertOpen(string $date, bool $manual): void
    {
        $start = AccountsConfig::startDate();
        if ($start === null) {
            throw new BusinessRuleException('Set the date the books start first (Accounts → Settings).');
        }
        if ($date < $start) {
            throw new BusinessRuleException("The books start on {$start}; nothing can be posted before it.");
        }
        $locked = AccountsConfig::lockedThrough();
        if ($locked !== null && $date <= $locked) {
            throw new BusinessRuleException("The books are closed up to {$locked}. Post it in an open month.");
        }
        if ($manual && $date > today()->toDateString()) {
            throw new BusinessRuleException('The date can’t be in the future.');
        }
    }
}
