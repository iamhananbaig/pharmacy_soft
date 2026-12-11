<?php

namespace App\Support;

use App\Exceptions\BusinessRuleException;
use App\Models\Account;
use App\Models\JournalLine;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Reads the books: totals per account, an account's statement, the trial balance. */
final class Books
{
    /**
     * Debit and credit totals per account id. `$branchIds` null = every branch.
     *
     * @param  int[]|null  $branchIds
     * @return Collection<int, object{debit: int, credit: int}>
     */
    public static function totals(?array $branchIds, ?string $from = null, ?string $to = null): Collection
    {
        return DB::table('journal_lines')
            ->when($branchIds !== null, fn ($q) => $q->whereIn('branch_id', $branchIds))
            ->when($from, fn ($q) => $q->where('entry_date', '>=', $from))
            ->when($to, fn ($q) => $q->where('entry_date', '<=', $to))
            ->groupBy('account_id')->select('account_id')
            ->selectRaw('COALESCE(SUM(debit), 0) as debit, COALESCE(SUM(credit), 0) as credit')
            ->get()
            ->mapWithKeys(fn ($r) => [(int) $r->account_id => (object) ['debit' => (int) $r->debit, 'credit' => (int) $r->credit]]);
    }

    /** Balance on the account's normal side (a positive cash or expense balance, a positive payable…). */
    public static function signed(Account $account, int $debit, int $credit): int
    {
        return $account->isDebitNormal() ? $debit - $credit : $credit - $debit;
    }

    /**
     * Every account in code order with its balance; groups add up everything below them.
     *
     * @param  int[]|null  $branchIds
     * @return Collection<int, array{account: Account, debit: int, credit: int, balance: int}>
     */
    public static function chart(?array $branchIds, ?string $to = null): Collection
    {
        $accounts = Account::with('branch:id,name,code')->orderBy('code')->get();
        $totals = self::totals($branchIds, null, $to);
        $sum = [];
        foreach ($accounts as $a) {
            $t = $totals[$a->id] ?? (object) ['debit' => 0, 'credit' => 0];
            // Add to this account and every group above it.
            for ($node = $a; $node; $node = $node->parent_id ? $accounts->firstWhere('id', $node->parent_id) : null) {
                $sum[$node->id]['debit'] = ($sum[$node->id]['debit'] ?? 0) + $t->debit;
                $sum[$node->id]['credit'] = ($sum[$node->id]['credit'] ?? 0) + $t->credit;
            }
        }

        return $accounts->map(fn (Account $a) => [
            'account' => $a,
            'debit' => $sum[$a->id]['debit'] ?? 0,
            'credit' => $sum[$a->id]['credit'] ?? 0,
            'balance' => self::signed($a, $sum[$a->id]['debit'] ?? 0, $sum[$a->id]['credit'] ?? 0),
        ]);
    }

    /**
     * An account's statement: balance before `$from`, each line with the running balance, and the closing balance.
     *
     * @param  int[]|null  $branchIds
     */
    public static function ledger(Account $account, ?array $branchIds, string $from, string $to, int $limit = 5000): array
    {
        $base = fn () => JournalLine::where('account_id', $account->id)
            ->when($branchIds !== null, fn ($q) => $q->whereIn('branch_id', $branchIds));
        $before = (clone $base())->where('entry_date', '<', $from)
            ->selectRaw('COALESCE(SUM(debit), 0) as d, COALESCE(SUM(credit), 0) as c')->first();
        $opening = self::signed($account, (int) $before->d, (int) $before->c);
        $lines = $base()->whereBetween('entry_date', [$from, $to])
            ->with(['entry:id,number,type,memo,payee,reference,branch_id,reversal_of_id', 'branch:id,code,name'])
            ->orderBy('entry_date')->orderBy('journal_entry_id')->orderBy('id')
            ->limit($limit + 1)->get();
        if ($lines->count() > $limit) {
            throw new BusinessRuleException("More than {$limit} lines in this period — pick a shorter one.");
        }

        $running = $opening;
        $debits = 0;
        $credits = 0;
        $rows = $lines->map(function (JournalLine $l) use (&$running, &$debits, &$credits, $account) {
            $running += self::signed($account, $l->debit, $l->credit);
            $debits += $l->debit;
            $credits += $l->credit;

            return [
                'id' => $l->id,
                'date' => $l->entry_date->toDateString(),
                'entry_id' => $l->journal_entry_id,
                'number' => $l->entry->number,
                'type' => $l->entry->type,
                'memo' => $l->memo ?: $l->entry->memo,
                'payee' => $l->entry->payee,
                'reference' => $l->entry->reference,
                'branch' => ['id' => $l->branch->id, 'code' => $l->branch->code, 'name' => $l->branch->name],
                'debit' => $l->debit,
                'credit' => $l->credit,
                'balance' => $running,
            ];
        });

        return ['opening' => $opening, 'lines' => $rows->values(), 'total_debit' => $debits, 'total_credit' => $credits, 'closing' => $running];
    }
}
