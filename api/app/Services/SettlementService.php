<?php

namespace App\Services;

use App\Exceptions\BusinessRuleException;
use App\Models\Account;
use App\Models\Branch;
use App\Models\JournalEntry;
use App\Models\Settlement;
use App\Support\AccountsConfig;
use App\Support\Activity;
use App\Support\ChartOfAccounts;
use App\Support\PaymentMethods;
use App\Support\Sequence;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Card / wallet takings waiting for the bank, and the payouts that settle them. Each day's
 * takings (per branch and method) are owed net of the bank's fee, less refunds made to the
 * card. A payout may cover several days (clubbed after holidays) and may be short: the
 * accountant leaves the rest open ("still to come") or writes it off to Bank charges.
 */
class SettlementService
{
    public function __construct(private readonly JournalService $journal) {}

    /** Methods that go to an account other than a bank (so a payout settles them), with that account. */
    public function methods(): array
    {
        $map = AccountsConfig::get()['method_accounts'];
        $fees = AccountsConfig::get()['method_fees'];
        $out = [];
        foreach (AccountsConfig::METHODS as $method) {
            $account = isset($map[$method]) ? Account::find($map[$method]) : null;
            if ($account && $account->kind !== 'bank') {
                $out[] = ['method' => $method, 'label' => PaymentMethods::label($method), 'account' => ['id' => $account->id, 'code' => $account->code, 'name' => $account->name], 'fee_percent' => (float) ($fees[$method] ?? 0)];
            }
        }

        return $out;
    }

    /**
     * Each branch-day with takings by `$method` since the books started: `{ branch, date, takings
     * (net of fees), refunds, settled, open, age_days }`, oldest first. `$onlyOpen` hides settled days.
     *
     * @param  int[]|null  $branchIds
     */
    public function days(string $method, ?array $branchIds, bool $onlyOpen = true): Collection
    {
        $start = AccountsConfig::startDate();
        if (! $start) {
            return collect();
        }
        $scope = fn ($q, string $col) => $branchIds === null ? $q : $q->whereIn($col, $branchIds);
        $takings = $scope(DB::table('sale_payments as p')->join('sales as s', 's.id', '=', 'p.sale_id')
            ->where('p.method', $method)->whereNull('s.voided_at')->whereDate('s.created_at', '>=', $start), 's.branch_id')
            ->groupBy('s.branch_id', DB::raw('DATE(s.created_at)'))
            ->selectRaw('s.branch_id, DATE(s.created_at) as d, SUM(p.amount - p.fee) as t')->get();
        $refunds = $scope(DB::table('sale_returns')->where('refund_method', $method)->whereDate('created_at', '>=', $start), 'branch_id')
            ->groupBy('branch_id', DB::raw('DATE(created_at)'))->selectRaw('branch_id, DATE(created_at) as d, SUM(total) as t')->get();
        $settled = $scope(DB::table('settlement_days as sd')->join('settlements as st', 'st.id', '=', 'sd.settlement_id')
            ->where('st.method', $method)->whereNull('st.reversed_at'), 'sd.branch_id')
            ->groupBy('sd.branch_id', 'sd.date')->selectRaw('sd.branch_id, sd.date as d, SUM(sd.amount) as t')->get();

        $rows = [];
        foreach ([['takings', $takings], ['refunds', $refunds], ['settled', $settled]] as [$key, $set]) {
            foreach ($set as $r) {
                $k = "{$r->branch_id}|".substr((string) $r->d, 0, 10);
                $rows[$k] ??= ['branch_id' => (int) $r->branch_id, 'date' => substr((string) $r->d, 0, 10), 'takings' => 0, 'refunds' => 0, 'settled' => 0];
                $rows[$k][$key] += (int) $r->t;
            }
        }
        $branches = Branch::whereIn('id', array_column($rows, 'branch_id'))->get()->keyBy('id');
        $today = today();

        return collect($rows)
            ->map(fn ($r) => [
                ...$r,
                'branch' => ['id' => $r['branch_id'], 'code' => $branches[$r['branch_id']]->code, 'name' => $branches[$r['branch_id']]->name],
                'open' => $r['takings'] - $r['refunds'] - $r['settled'],
                'age_days' => (int) Carbon::parse($r['date'])->diffInDays($today),
            ])
            ->filter(fn ($r) => ! $onlyOpen || $r['open'] !== 0)
            ->sortBy([['date', 'asc'], ['branch_id', 'asc']])->values();
    }

    /**
     * `$data`: method, bank_account_id, settlement_date, received, written_off, reference?, notes?,
     * days: [{ branch_id, date, amount }] — what of each day this payout covers. The covered amounts
     * must equal received + written off; a day can't be settled past what is open on it.
     *
     * @param  int[]|null  $allowedBranchIds  null = every branch
     */
    public function create(array $data, ?array $allowedBranchIds): Settlement
    {
        $method = collect($this->methods())->firstWhere('method', $data['method'])
            ?? throw new BusinessRuleException('That payment method doesn’t go to a clearing account — set it in Accounts settings first.');
        $clearing = Account::findOrFail($method['account']['id']);
        $bank = Account::findOrFail($data['bank_account_id']);
        if (! in_array($bank->kind, ['bank', 'wallet'], true) || ! $bank->is_active || $bank->id === $clearing->id) {
            throw new BusinessRuleException('Pick the bank (or wallet) account the money arrived in.');
        }
        $received = (int) $data['received'];
        $writtenOff = (int) ($data['written_off'] ?? 0);
        $covered = array_sum(array_map(fn ($d) => (int) $d['amount'], $data['days']));
        if ($covered !== $received + $writtenOff) {
            throw new BusinessRuleException('The days ticked ('.number_format($covered / 100, 2).') must equal received + written off ('.number_format(($received + $writtenOff) / 100, 2).'). Leave the rest open on a day instead.');
        }

        return DB::transaction(function () use ($data, $allowedBranchIds, $clearing, $bank, $received, $writtenOff, $method) {
            // One settlement of a method at a time, so two can't take the same open amount.
            DB::table('sequences')->insertOrIgnore(['name' => "settle.{$data['method']}", 'value' => 0]);
            DB::table('sequences')->where('name', "settle.{$data['method']}")->lockForUpdate()->first();

            $open = $this->days($data['method'], $allowedBranchIds)->keyBy(fn ($r) => "{$r['branch_id']}|{$r['date']}");
            $byBranch = [];
            foreach ($data['days'] as $d) {
                $row = $open["{$d['branch_id']}|{$d['date']}"] ?? null;
                if (! $row || (int) $d['amount'] > $row['open']) {
                    throw new BusinessRuleException("{$d['date']}: more than is open on that day".($row ? ' ('.number_format($row['open'] / 100, 2).')' : '').'.');
                }
                $byBranch[$d['branch_id']] = ($byBranch[$d['branch_id']] ?? 0) + (int) $d['amount'];
            }
            $branch = Branch::findOrFail((int) array_key_first($byBranch));
            $settlement = Settlement::create([
                'number' => Sequence::monthly('STL'),
                'method' => $data['method'],
                'clearing_account_id' => $clearing->id,
                'bank_account_id' => $bank->id,
                'settlement_date' => $data['settlement_date'],
                'received' => $received,
                'written_off' => $writtenOff,
                'reference' => $data['reference'] ?? null,
                'notes' => $data['notes'] ?? null,
                'created_by' => auth()->id(),
            ]);
            foreach ($data['days'] as $d) {
                if ((int) $d['amount'] > 0) {
                    $settlement->days()->create(['branch_id' => $d['branch_id'], 'date' => $d['date'], 'amount' => (int) $d['amount']]);
                }
            }

            $lines = [['account' => $bank, 'debit' => $received]];
            if ($writtenOff > 0) {
                $lines[] = ['account' => ChartOfAccounts::system('bank_charges'), 'debit' => $writtenOff, 'memo' => 'Short — written off'];
            }
            foreach ($byBranch as $branchId => $amount) {
                $lines[] = ['account' => $clearing, 'credit' => $amount, 'branch_id' => $branchId];
            }
            $lines = array_values(array_filter($lines, fn ($l) => ($l['debit'] ?? 0) + ($l['credit'] ?? 0) > 0));
            $days = count($data['days']);
            $entry = $this->journal->post([
                'branch' => $branch, 'date' => $data['settlement_date'], 'type' => 'settlement',
                'memo' => "{$method['label']} payout {$settlement->number} — {$days} day".($days === 1 ? '' : 's'),
                'reference' => $data['reference'] ?? null, 'source' => $settlement,
            ], $lines);
            $settlement->update(['journal_entry_id' => $entry->id]);
            Activity::log('settlement.created', "{$method['label']} payout {$settlement->number}: received Rs ".number_format($received / 100, 2).($writtenOff ? ', written off Rs '.number_format($writtenOff / 100, 2) : ''), $settlement);

            return $settlement;
        });
    }

    /** Undoes a settlement: the days it covered are open again. */
    public function reverse(Settlement $settlement, string $reason): Settlement
    {
        return DB::transaction(function () use ($settlement, $reason) {
            $settlement = Settlement::whereKey($settlement->id)->lockForUpdate()->firstOrFail();
            if ($settlement->reversed_at) {
                throw new BusinessRuleException('This settlement is already reversed.');
            }
            $entry = JournalEntry::findOrFail($settlement->journal_entry_id);
            $this->journal->reverse($entry, today()->toDateString(), $reason, false);
            $settlement->update(['reversed_at' => now(), 'reversed_by' => auth()->id()]);
            Activity::log('settlement.reversed', "Reversed {$settlement->number}: {$reason}", $settlement);

            return $settlement;
        });
    }
}
