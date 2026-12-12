<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\CashClosing;
use App\Models\Sale;
use App\Models\User;
use App\Services\Bookkeeper;
use App\Support\Activity;
use App\Support\CashDrawers;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Cash per cashier drawer at the active branch 🏬 (`cash:close`), counted per shift: a drawer can
 * be closed several times a day, each closing covering what happened since the previous one.
 * Expected cash = cash taken on sales − cash refunded on returns + cash received on customer
 * accounts − cash paid out of the drawer. Credit and card / wallet takings are listed but aren't
 * in the drawer.
 */
class CashClosingController extends Controller
{
    /**
     * `?date=Y-m-d` (default today) → `{ date, cashiers: [whole-day figures + shifts + open], totals }`.
     * `shifts`: the closings in order, each with its live expected cash; `open`: figures since the last
     * closing (the whole day before the first), null when nothing has happened since.
     */
    public function show(Request $request): array
    {
        $date = $request->validate(['date' => ['nullable', 'date_format:Y-m-d']])['date'] ?? today()->toDateString();
        $branch = $this->branch($request);
        $day = $this->figures($branch, $date);
        $closings = CashClosing::with('closer:id,name')->where('branch_id', $branch->id)->whereDate('date', $date)->orderBy('shift')->get()->groupBy('user_id');
        $ids = $day->keys()->merge($closings->keys())->unique();
        $names = User::whereIn('id', $ids)->pluck('name', 'id');

        $cashiers = $ids->map(function ($id) use ($branch, $date, $day, $closings, $names) {
            $f = $day[$id] ?? $this->empty();
            $split = CashDrawers::shifts($branch, $date, (int) $id, $closings[$id] ?? collect(), $f);

            return [
                'user_id' => $id,
                'name' => $names[$id] ?? 'Unknown',
                ...$f,
                'shifts' => collect($split['shifts'])->map(fn ($s) => $this->shift($s['closing'], $s['live']))->all(),
                'open' => $split['open'],
                'open_from' => $split['open_from'],
            ];
        })->sortBy('name')->values();
        $shifts = $cashiers->flatMap(fn ($c) => $c['shifts']);

        return [
            'date' => $date,
            'cashiers' => $cashiers,
            'totals' => [
                ...collect(['sales_count', 'gross_amount', 'voided_count', 'voided_amount', 'refunds', 'receipts', 'payouts', 'credit_amount', 'non_cash_amount', 'expected_cash', 'pending_voids'])
                    ->mapWithKeys(fn ($k) => [$k => $cashiers->sum($k)])->all(),
                'counted_cash' => $shifts->sum('counted_cash'),
                'variance' => $shifts->sum('variance'),
                'shift_count' => $shifts->count(),
                // Cash taken since each drawer's last closing, not counted yet.
                'open_cash' => $cashiers->sum(fn ($c) => $c['open']['expected_cash'] ?? 0),
                'closed_count' => $cashiers->whereNull('open')->count(),
                'cashier_count' => $cashiers->count(),
            ],
        ];
    }

    /**
     * `{ date, user_id, counted_cash, opening_float?, note? }` → 201. Closes the shift since the
     * drawer's last closing (the whole day for the first). Final; pending voids must be settled first.
     */
    public function store(Request $request): array
    {
        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'counted_cash' => ['required', 'integer', 'min:0'],
            'opening_float' => ['nullable', 'integer', 'min:0'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);
        $branch = $this->branch($request);

        return DB::transaction(function () use ($data, $branch, $request) {
            $userId = (int) $data['user_id'];
            // Lock the cashier's sales of the day and their closings so nothing slips in mid-close.
            Sale::where('branch_id', $branch->id)->where('user_id', $userId)->whereDate('created_at', $data['date'])->lockForUpdate()->get(['id']);
            $prev = CashClosing::where('branch_id', $branch->id)->whereDate('date', $data['date'])->where('user_id', $userId)
                ->orderByDesc('shift')->lockForUpdate()->first();
            $to = now()->startOfSecond();
            $f = $this->figures($branch, $data['date'], $userId, $prev?->period_to, $to)[$userId] ?? $this->empty();
            if ($prev && ! CashDrawers::active($f)) {
                throw new BusinessRuleException('Nothing has gone through this drawer since it was closed at '.$prev->period_to->format('g:i A').'.');
            }
            if ($f['pending_voids'] > 0) {
                throw new BusinessRuleException("Settle {$f['pending_voids']} waiting void request(s) for this cashier first.");
            }
            $float = $data['opening_float'] ?? 0;
            $closing = CashClosing::create([
                'branch_id' => $branch->id,
                'date' => $data['date'],
                'user_id' => $userId,
                'shift' => ($prev->shift ?? 0) + 1,
                'period_from' => $prev?->period_to,
                'period_to' => $to,
                ...collect($f)->only(['sales_count', 'gross_amount', 'voided_count', 'voided_amount', 'refunds', 'receipts', 'payouts', 'credit_amount', 'non_cash_amount', 'expected_cash'])->all(),
                'opening_float' => $float,
                'counted_cash' => $data['counted_cash'],
                // The float is in the drawer too, but it isn't takings.
                'variance' => $data['counted_cash'] - $float - $f['expected_cash'],
                'note' => $data['note'] ?? null,
                'closed_by' => $request->user()->id,
            ]);
            $closing->load('cashier:id,name');
            app(Bookkeeper::class)->cashClosing($closing);
            $what = $closing->shift > 1 ? "shift {$closing->shift} of {$closing->cashier->name}'s drawer" : "{$closing->cashier->name}'s drawer";
            Activity::log('cash.closed', "Closed {$what} for {$data['date']}: counted Rs ".number_format($closing->counted_cash / 100, 2).', difference Rs '.number_format($closing->variance / 100, 2), $closing);

            return ['id' => $closing->id, 'shift' => $closing->shift, 'variance' => $closing->variance, 'expected_cash' => $closing->expected_cash];
        });
    }

    /** A closed shift: what was counted against what was expected then, and the expected cash now. */
    private function shift(CashClosing $c, array $live): array
    {
        return [
            'id' => $c->id, 'shift' => $c->shift, 'from' => $c->period_from, 'to' => $c->period_to,
            ...collect($c->only(['sales_count', 'gross_amount', 'voided_count', 'voided_amount', 'refunds', 'receipts', 'payouts', 'credit_amount', 'non_cash_amount', 'expected_cash']))
                ->map(fn ($v) => (int) $v)->all(),
            'opening_float' => $c->opening_float, 'counted_cash' => $c->counted_cash, 'variance' => $c->variance, 'note' => $c->note,
            'closed_by' => $c->closer?->name, 'closed_at' => $c->created_at,
            // A return or a receipt voided after closing changes the live figure: show it.
            'live_expected_cash' => $live['expected_cash'],
            'changed_since_close' => $c->expected_cash !== $live['expected_cash'],
        ];
    }

    private function figures(Branch $branch, string $date, ?int $userId = null, ?CarbonInterface $from = null, ?CarbonInterface $to = null): Collection
    {
        return CashDrawers::figures($branch, $date, $userId, $from, $to);
    }

    private function empty(): array
    {
        return CashDrawers::empty();
    }

    private function branch(Request $request): Branch
    {
        return $request->attributes->get('branch');
    }
}
