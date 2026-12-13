<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\JournalLine;
use App\Support\Activity;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Simple bank reconciliation: tick the lines of a bank / wallet account that show on the statement and give the
 * date they cleared. Nothing is posted — `journal_lines.cleared_on` only marks them. Balances are debit − credit.
 */
class BankReconciliationController extends Controller
{
    /** `?as_of=` statement date → balances and the lines not cleared by then (+ those cleared on or before it, `cleared=1`). */
    public function show(Request $request, Account $account): array
    {
        $this->bankOnly($account);
        $data = $request->validate(['as_of' => ['required', 'date'], 'cleared_from' => ['nullable', 'date']]);
        $asOf = $data['as_of'];
        $sum = fn ($q) => (int) $q->sum(DB::raw('CAST(debit AS SIGNED) - CAST(credit AS SIGNED)'));
        $lines = fn () => JournalLine::query()->where('account_id', $account->id)->where('entry_date', '<=', $asOf);

        $book = $sum($lines());
        $cleared = $sum($lines()->whereNotNull('cleared_on')->where('cleared_on', '<=', $asOf));
        $open = $lines()->where(fn ($q) => $q->whereNull('cleared_on')->orWhere('cleared_on', '>', $asOf))
            ->with('entry:id,number,type,memo,payee,reference')->orderBy('entry_date')->orderBy('id')->get();
        // Cleared lines to look back on (and undo): from `cleared_from`, else the statement's month.
        $from = $data['cleared_from'] ?? substr($asOf, 0, 8).'01';
        $done = JournalLine::query()->where('account_id', $account->id)->whereBetween('cleared_on', [$from, $asOf])
            ->with('entry:id,number,type,memo,payee,reference')->orderBy('cleared_on')->orderBy('id')->get();

        return [
            'account' => ['id' => $account->id, 'code' => $account->code, 'name' => $account->name, 'kind' => $account->kind],
            'as_of' => $asOf,
            'book_balance' => $book,
            'cleared_balance' => $cleared,
            // In the books, not yet on the statement.
            'deposits_in_transit' => (int) $open->sum('debit'),
            'payments_not_presented' => (int) $open->sum('credit'),
            'open' => $open->map(fn ($l) => $this->line($l))->values(),
            'cleared' => $done->map(fn ($l) => $this->line($l))->values(),
            'cleared_from' => $from,
        ];
    }

    /** `{ line_ids: [], cleared_on }` — mark as on the statement; `cleared_on: null` unmarks them. */
    public function clear(Request $request, Account $account): array
    {
        $this->bankOnly($account);
        $data = $request->validate([
            'line_ids' => ['required', 'array', 'min:1', 'max:1000'],
            'line_ids.*' => ['integer', 'distinct'],
            'cleared_on' => ['present', 'nullable', 'date'],
        ]);
        $lines = JournalLine::where('account_id', $account->id)->whereIn('id', $data['line_ids'])->get();
        if ($lines->count() !== count($data['line_ids'])) {
            throw new BusinessRuleException('Some lines are not on this account.');
        }
        $on = $data['cleared_on'];
        if ($on && $lines->contains(fn ($l) => $l->entry_date->toDateString() > $on)) {
            throw new BusinessRuleException('A line can’t clear the bank before its voucher date.', ['cleared_on' => ['On or after the voucher dates']]);
        }
        JournalLine::whereIn('id', $lines->pluck('id'))->update(['cleared_on' => $on]);
        Activity::log($on ? 'bank.cleared' : 'bank.uncleared', ($on ? 'Cleared ' : 'Uncleared ').$lines->count()." line(s) of {$account->name}"
            .($on ? ' on '.$on : '').' — Rs '.number_format(($lines->sum('debit') - $lines->sum('credit')) / 100, 2), $account);

        return ['updated' => $lines->count()];
    }

    private function line(JournalLine $l): array
    {
        return [
            'id' => $l->id, 'date' => $l->entry_date->toDateString(), 'cleared_on' => $l->cleared_on?->toDateString(),
            'entry' => ['id' => $l->entry->id, 'number' => $l->entry->number, 'type' => $l->entry->type],
            'memo' => $l->memo ?: $l->entry->memo, 'payee' => $l->entry->payee, 'reference' => $l->entry->reference,
            'debit' => (int) $l->debit, 'credit' => (int) $l->credit,
        ];
    }

    private function bankOnly(Account $account): void
    {
        if (! in_array($account->kind, ['bank', 'wallet'], true)) {
            throw new BusinessRuleException('Reconcile a bank or wallet account.');
        }
    }
}
