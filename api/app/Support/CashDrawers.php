<?php

namespace App\Support;

use App\Models\Branch;
use App\Models\CashClosing;
use App\Models\CustomerPayment;
use App\Models\Sale;
use App\Models\SaleReturn;
use App\Models\SupplierPayment;
use App\Models\User;
use App\Models\VoidRequest;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What should be in each cashier's drawer for a day at a branch: cash taken on sales − cash
 * refunded on returns + cash received on customer accounts − cash paid out of the drawer
 * (suppliers paid, and the accountant's expenses / drawings marked as from this drawer).
 * Used by cash closing (per shift: each closing covers what came after the previous one) and the
 * day-end summary.
 */
class CashDrawers
{
    /** Notes and coins (rupees) a drawer is counted in. */
    public const NOTES = [5000, 1000, 500, 100, 50, 20, 10, 5, 2, 1];

    /**
     * Live figures per cashier for a day, keyed by user id. `$from` / `$to` narrow it to a shift:
     * after `$from` (exclusive) up to `$to` (inclusive), by when each thing was entered.
     */
    public static function figures(Branch $branch, string $date, ?int $userId = null, ?CarbonInterface $from = null, ?CarbonInterface $to = null): Collection
    {
        $in = fn ($q, string $col) => $q->when($from, fn ($q) => $q->where($col, '>', $from))->when($to, fn ($q) => $q->where($col, '<=', $to));
        $sales = $in(Sale::where('branch_id', $branch->id)->whereDate('created_at', $date)->when($userId, fn ($q) => $q->where('user_id', $userId)), 'created_at');
        $rows = (clone $sales)->groupBy('user_id')->select('user_id')
            ->selectRaw('COUNT(*) as n, COALESCE(SUM(total), 0) as gross')
            ->selectRaw('SUM(CASE WHEN voided_at IS NOT NULL THEN 1 ELSE 0 END) as voided_n')
            ->selectRaw('COALESCE(SUM(CASE WHEN voided_at IS NOT NULL THEN total ELSE 0 END), 0) as voided')
            ->selectRaw('COALESCE(SUM(CASE WHEN voided_at IS NULL THEN credit_amount ELSE 0 END), 0) as credit')
            ->get()->keyBy('user_id');
        $byMethod = $in(DB::table('sale_payments as p')->join('sales as s', 's.id', '=', 'p.sale_id')
            ->where('s.branch_id', $branch->id)->whereDate('s.created_at', $date)->whereNull('s.voided_at')->where('p.method', '!=', 'credit')
            ->when($userId, fn ($q) => $q->where('s.user_id', $userId)), 's.created_at')
            ->groupBy('s.user_id', 'p.method')->select('s.user_id', 'p.method')->selectRaw('COUNT(*) as n, SUM(p.amount) as amount')->get()->groupBy('user_id');
        $refunds = $in(SaleReturn::where('branch_id', $branch->id)->whereDate('created_at', $date)->where('refund_method', 'cash')
            ->when($userId, fn ($q) => $q->where('user_id', $userId)), 'created_at')->groupBy('user_id')->selectRaw('user_id, SUM(total) as t')->pluck('t', 'user_id');
        $receipts = $in(CustomerPayment::where('branch_id', $branch->id)->whereDate('created_at', $date)->whereNull('voided_at')->where('method', 'cash')
            ->when($userId, fn ($q) => $q->where('created_by', $userId)), 'created_at')->groupBy('created_by')->selectRaw('created_by, SUM(amount) as t')->pluck('t', 'created_by');
        $pending = VoidRequest::where('status', VoidRequest::PENDING)->whereHas('sale', fn ($q) => $in($q->where('branch_id', $branch->id)->whereDate('created_at', $date)
            ->when($userId, fn ($q) => $q->where('user_id', $userId)), 'created_at'))->with('sale:id,user_id')->get()->countBy(fn ($v) => $v->sale->user_id);

        $payouts = self::payouts($branch, $date, $userId, $from, $to);
        $ids = $rows->keys()->merge($refunds->keys())->merge($receipts->keys())->merge($payouts->keys())->unique();

        return $ids->mapWithKeys(function ($id) use ($rows, $byMethod, $refunds, $receipts, $payouts, $pending) {
            $r = $rows[$id] ?? null;
            $methods = collect($byMethod[$id] ?? []);
            $cash = (int) ($methods->firstWhere('method', 'cash')->amount ?? 0);
            $nonCash = $methods->where('method', '!=', 'cash')->map(fn ($m) => ['method' => $m->method, 'label' => PaymentMethods::label($m->method), 'amount' => (int) $m->amount])->values();
            $card = $methods->firstWhere('method', 'card');
            $refund = (int) ($refunds[$id] ?? 0);
            $receipt = (int) ($receipts[$id] ?? 0);
            $payout = (int) ($payouts[$id] ?? 0);

            return [$id => [
                'sales_count' => (int) ($r->n ?? 0) - (int) ($r->voided_n ?? 0),
                'gross_amount' => (int) ($r->gross ?? 0),
                'voided_count' => (int) ($r->voided_n ?? 0),
                'voided_amount' => (int) ($r->voided ?? 0),
                'cash_sales' => $cash,
                'refunds' => $refund,
                'receipts' => $receipt,
                'payouts' => $payout,
                'credit_amount' => (int) ($r->credit ?? 0),
                'non_cash_amount' => (int) $nonCash->sum('amount'),
                'non_cash' => $nonCash,
                // Card payments (slips) the till took: checked at closing against the terminal.
                'card_count' => (int) ($card->n ?? 0),
                'card_amount' => (int) ($card->amount ?? 0),
                'expected_cash' => $cash - $refund + $receipt - $payout,
                'pending_voids' => (int) ($pending[$id] ?? 0),
            ]];
        });
    }

    /**
     * Cash paid out of each cashier's drawer that day, keyed by user id: suppliers paid in cash
     * from the drawer (not voided), and manual entries marked as from the drawer — what they took
     * out of the branch's cash account (their reversals put it back). Within the day they fall in
     * the shift they were entered in; one entered on a later day for this day counts at its end.
     */
    private static function payouts(Branch $branch, string $date, ?int $userId, ?CarbonInterface $from, ?CarbonInterface $to): Collection
    {
        $in = function ($q, string $created, string $day) use ($from, $to) {
            $at = "(CASE WHEN DATE({$created}) = {$day} THEN {$created} ELSE TIMESTAMP({$day}, '23:59:59') END)";

            return $q->when($from, fn ($q) => $q->whereRaw("{$at} > ?", [$from->format('Y-m-d H:i:s')]))
                ->when($to, fn ($q) => $q->whereRaw("{$at} <= ?", [$to->format('Y-m-d H:i:s')]));
        };
        $suppliers = $in(SupplierPayment::where('branch_id', $branch->id)->whereDate('payment_date', $date)->whereNull('voided_at')
            ->where('method', 'cash')->whereNotNull('drawer_user_id')->when($userId, fn ($q) => $q->where('drawer_user_id', $userId)), 'created_at', 'payment_date')
            ->groupBy('drawer_user_id')->selectRaw('drawer_user_id, SUM(amount) as t')->pluck('t', 'drawer_user_id');
        $cash = ChartOfAccounts::cashFor($branch)->id;
        $manual = $in(DB::table('journal_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->where('l.account_id', $cash)->where('e.entry_date', $date)->whereNotNull('e.drawer_user_id')
            ->where(fn ($q) => $q->whereNull('e.source_type')->orWhere('e.source_type', 'JournalEntry'))
            ->when($userId, fn ($q) => $q->where('e.drawer_user_id', $userId)), 'e.created_at', 'e.entry_date')
            ->groupBy('e.drawer_user_id')->selectRaw('e.drawer_user_id, SUM(l.credit) - SUM(l.debit) as t')->pluck('t', 'drawer_user_id');
        $out = collect();
        foreach ([$suppliers, $manual] as $set) {
            foreach ($set as $id => $t) {
                $out[(int) $id] = ($out[(int) $id] ?? 0) + (int) $t;
            }
        }

        return $out;
    }

    /**
     * A cashier's day split at their closings (`$closings` in shift order): each closing with the
     * live figures of its shift, and what is still open since the last one — null when nothing
     * has happened since (with no closing yet, the whole day is open).
     *
     * @return array{shifts: list<array{closing: CashClosing, live: array}>, open: ?array, open_from: ?CarbonInterface}
     */
    public static function shifts(Branch $branch, string $date, int $userId, Collection $closings, ?array $day = null): array
    {
        if ($closings->isEmpty()) {
            return ['shifts' => [], 'open' => $day ?? (self::figures($branch, $date, $userId)[$userId] ?? self::empty()), 'open_from' => null];
        }
        $shifts = $closings->values()->map(fn (CashClosing $c) => [
            'closing' => $c,
            'live' => self::figures($branch, $date, $userId, $c->period_from, $c->period_to)[$userId] ?? self::empty(),
        ])->all();
        $last = $closings->last()->period_to;
        $open = self::figures($branch, $date, $userId, $last)[$userId] ?? self::empty();

        return ['shifts' => $shifts, 'open' => self::active($open) ? $open : null, 'open_from' => $last];
    }

    /**
     * Drawers of the last `$days` days (before today) at a branch with cash taken since their last
     * closing, newest day first: `[{ date, drawers: [{ user_id, name, expected_cash, shifts }] }]`.
     */
    public static function uncounted(Branch $branch, int $days = 14): array
    {
        $from = today()->subDays($days)->toDateString();
        $to = today()->subDay()->toDateString();
        $dates = collect([
            Sale::where('branch_id', $branch->id),
            SaleReturn::where('branch_id', $branch->id),
            CustomerPayment::where('branch_id', $branch->id),
        ])->flatMap(fn ($q) => $q->whereDate('created_at', '>=', $from)->whereDate('created_at', '<=', $to)->selectRaw('DATE(created_at) as d')->distinct()->pluck('d'))
            ->merge(SupplierPayment::where('branch_id', $branch->id)->whereNotNull('drawer_user_id')->whereBetween('payment_date', [$from, $to])->distinct()->pluck('payment_date'))
            ->map(fn ($d) => substr((string) $d, 0, 10))->unique()->sortDesc()->values();

        $out = [];
        foreach ($dates as $date) {
            $closings = CashClosing::where('branch_id', $branch->id)->whereDate('date', $date)->orderBy('shift')->get()->groupBy('user_id');
            $open = [];
            foreach (self::figures($branch, $date) as $uid => $f) {
                $split = self::shifts($branch, $date, (int) $uid, $closings[$uid] ?? collect(), $f);
                if ($split['open'] !== null) {
                    $open[] = ['user_id' => $uid, 'expected_cash' => $split['open']['expected_cash'], 'shifts' => count($split['shifts'])];
                }
            }
            if ($open) {
                $names = User::whereIn('id', array_column($open, 'user_id'))->pluck('name', 'id');
                $out[] = ['date' => $date, 'drawers' => array_map(fn ($d) => [...$d, 'name' => $names[$d['user_id']] ?? 'Unknown'], $open)];
            }
        }

        return $out;
    }

    /** Anything in the drawer's figures at all (a sale, void, refund, receipt, payout or waiting void). */
    public static function active(array $f): bool
    {
        return $f['gross_amount'] !== 0 || $f['refunds'] !== 0 || $f['receipts'] !== 0 || $f['payouts'] !== 0 || $f['pending_voids'] > 0;
    }

    public static function empty(): array
    {
        return [
            'sales_count' => 0, 'gross_amount' => 0, 'voided_count' => 0, 'voided_amount' => 0, 'cash_sales' => 0, 'refunds' => 0, 'receipts' => 0, 'payouts' => 0,
            'credit_amount' => 0, 'non_cash_amount' => 0, 'non_cash' => [], 'card_count' => 0, 'card_amount' => 0, 'expected_cash' => 0, 'pending_voids' => 0,
        ];
    }
}
