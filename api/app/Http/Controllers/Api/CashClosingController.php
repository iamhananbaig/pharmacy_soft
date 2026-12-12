<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\CashClosing;
use App\Models\CustomerPayment;
use App\Models\Sale;
use App\Models\SaleReturn;
use App\Models\Setting;
use App\Models\SupplierPayment;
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
    /** The figures a closing keeps as they were when it was counted. */
    private const SNAPSHOT = ['sales_count', 'gross_amount', 'voided_count', 'voided_amount', 'refunds', 'receipts', 'payouts', 'credit_amount', 'non_cash_amount', 'expected_cash'];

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
     * `{ date, user_id, counted_cash?, denominations?: { "5000": n, … }, opening_float?, card_slips?,
     * card_settled?, note? }` → 201. Closes the shift since the drawer's last closing (the whole day
     * for the first). With `denominations` (notes counted, float included) the counted cash is their
     * sum. `card_slips` / `card_settled`: card slips counted and the terminal's settlement report
     * total, checked against the card payments the till took. Final; pending voids must be settled first.
     */
    public function store(Request $request): array
    {
        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'counted_cash' => ['required_without:denominations', 'nullable', 'integer', 'min:0'],
            'denominations' => ['nullable', 'array'],
            'denominations.*' => ['integer', 'min:0', 'max:100000'],
            'opening_float' => ['nullable', 'integer', 'min:0'],
            'card_slips' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'card_settled' => ['nullable', 'integer', 'min:0'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);
        if (isset($data['denominations'])) {
            $notes = collect($data['denominations'])->filter();
            if ($bad = $notes->keys()->first(fn ($k) => ! in_array((int) $k, CashDrawers::NOTES, true))) {
                throw new BusinessRuleException("Rs {$bad} isn't a note or coin to count.");
            }
            $sum = (int) $notes->sum(fn ($n, $k) => $n * (int) $k * 100);
            if (isset($data['counted_cash']) && $data['counted_cash'] !== $sum) {
                throw new BusinessRuleException('The counted cash doesn\'t match the notes counted.');
            }
            $data['counted_cash'] = $sum;
            $data['denominations'] = $notes->mapWithKeys(fn ($n, $k) => [(string) (int) $k => (int) $n])->sortKeysDesc(SORT_NUMERIC)->all() ?: null;
        }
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
            $settled = $data['card_settled'] ?? null;
            $closing = CashClosing::create([
                'branch_id' => $branch->id,
                'date' => $data['date'],
                'user_id' => $userId,
                'shift' => ($prev->shift ?? 0) + 1,
                'period_from' => $prev?->period_to,
                'period_to' => $to,
                ...collect($f)->only([...self::SNAPSHOT, 'card_count', 'card_amount'])->all(),
                'card_slips' => $data['card_slips'] ?? null,
                'card_settled' => $settled,
                'card_variance' => $settled === null ? null : $settled - $f['card_amount'],
                'opening_float' => $float,
                'counted_cash' => $data['counted_cash'],
                'denominations' => $data['denominations'] ?? null,
                // The float is in the drawer too, but it isn't takings.
                'variance' => $data['counted_cash'] - $float - $f['expected_cash'],
                'note' => $data['note'] ?? null,
                'closed_by' => $request->user()->id,
            ]);
            $closing->load('cashier:id,name');
            app(Bookkeeper::class)->cashClosing($closing);
            $what = $closing->shift > 1 ? "shift {$closing->shift} of {$closing->cashier->name}'s drawer" : "{$closing->cashier->name}'s drawer";
            Activity::log('cash.closed', "Closed {$what} for {$data['date']}: counted Rs ".number_format($closing->counted_cash / 100, 2).', difference Rs '.number_format($closing->variance / 100, 2), $closing);

            return ['id' => $closing->id, 'shift' => $closing->shift, 'variance' => $closing->variance, 'expected_cash' => $closing->expected_cash, 'card_variance' => $closing->card_variance];
        });
    }

    /**
     * `GET /cash-closings/{closing}/slip` → `{ heading, subheading[], rows: [{ left, right?, bold? }], settings }`:
     * the closing as a printed slip (rows as the Android `EscPos.slip` takes them; right = null is a
     * section heading, left "-" a rule). `settings` = the receipt settings (paper width…).
     */
    public function slip(Request $request, CashClosing $closing): array
    {
        abort_if($closing->branch_id !== $this->branch($request)->id, 404);
        $closing->load(['cashier:id,name', 'closer:id,name', 'branch:id,name']);
        $c = $closing;
        $rs = fn (int|float|null $p) => 'Rs.'.number_format(($p ?? 0) / 100, fmod((float) ($p ?? 0), 100) == 0 ? 0 : 2);
        $signed = fn (int $n) => $n === 0 ? 'Balanced' : ($n < 0 ? 'Short '.$rs(-$n) : 'Over '.$rs($n));
        $row = fn (string $l, ?string $r = null, bool $b = false) => ['left' => $l, 'right' => $r, 'bold' => $b];
        $cashSales = $c->expected_cash + $c->refunds - $c->receipts + $c->payouts;
        $other = $c->non_cash_amount - $c->card_amount;

        $rows = [
            $row('SALES'),
            $row("Bills ({$c->sales_count})", $rs($c->gross_amount - $c->voided_amount)),
            $c->voided_count ? $row("Voided ({$c->voided_count})", $rs($c->voided_amount)) : null,
            $c->card_amount ? $row("Card ({$c->card_count})", $rs($c->card_amount)) : null,
            $other ? $row('Wallets / bank', $rs($other)) : null,
            $c->credit_amount ? $row('On account', $rs($c->credit_amount)) : null,
            $row('CASH'),
            $row('Cash sales', $rs($cashSales)),
            $c->refunds ? $row('Cash refunds', '-'.$rs($c->refunds)) : null,
            $c->receipts ? $row('Received on accounts', '+'.$rs($c->receipts)) : null,
            $c->payouts ? $row('Paid out of drawer', '-'.$rs($c->payouts)) : null,
            $row('Cash expected', $rs($c->expected_cash), true),
            $c->opening_float ? $row('Opening float', $rs($c->opening_float)) : null,
            $row('Counted (less float)', $rs($c->counted_cash - $c->opening_float)),
            $row('Difference', $signed($c->variance), true),
        ];
        if ($c->denominations) {
            $rows[] = $row('NOTES COUNTED');
            foreach ($c->denominations as $note => $n) {
                $rows[] = $row("{$note} x {$n}", $rs($note * $n * 100));
            }
            $rows[] = $row('Total', $rs($c->counted_cash), true);
        }
        if ($c->card_settled !== null || $c->card_slips !== null) {
            $rows[] = $row('CARD');
            $rows[] = $row("At the till ({$c->card_count} slips)", $rs($c->card_amount));
            if ($c->card_slips !== null) {
                $rows[] = $row('Slips counted', (string) $c->card_slips);
            }
            if ($c->card_settled !== null) {
                $rows[] = $row('Settlement report', $rs($c->card_settled));
                $rows[] = $row('Card difference', $signed($c->card_variance), true);
            }
        }
        $rows[] = $row('-');
        if ($c->note) {
            $rows[] = $row("Note: {$c->note}", '');
        }
        $rows[] = $row("Closed by {$c->closer?->name}", $c->created_at->format('d-M-y h:i A'));
        $rows[] = $row('Cashier sign', '______________');
        $rows[] = $row('Checked by', '______________');

        return [
            'heading' => 'Cash closing',
            'subheading' => array_values(array_filter([
                Setting::get('general')['pharmacy_name'] ?? null,
                $c->branch->name,
                $c->cashier->name.($c->shift > 1 || $c->period_from ? " - shift {$c->shift}" : ''),
                $c->date->format('d-M-Y').' '.($c->period_from ? $c->period_from->format('h:i A') : 'start').' to '.$c->period_to->format('h:i A'),
            ])),
            'rows' => array_values(array_filter($rows)),
            'settings' => Setting::get('receipt'),
        ];
    }

    /**
     * `GET /cash-closing/uncounted` → `{ days: [{ date, drawers: [{ user_id, name, expected_cash, shifts }] }] }`:
     * drawers of the last 14 days (before today) at the active branch with cash taken since their
     * last closing, newest day first.
     */
    public function uncounted(Request $request): array
    {
        $branch = $this->branch($request);
        $from = today()->subDays(14)->toDateString();
        $to = today()->subDay()->toDateString();
        $days = collect([
            Sale::where('branch_id', $branch->id),
            SaleReturn::where('branch_id', $branch->id),
            CustomerPayment::where('branch_id', $branch->id),
        ])->flatMap(fn ($q) => $q->whereDate('created_at', '>=', $from)->whereDate('created_at', '<=', $to)->selectRaw('DATE(created_at) as d')->distinct()->pluck('d'))
            ->merge(SupplierPayment::where('branch_id', $branch->id)->whereNotNull('drawer_user_id')->whereBetween('payment_date', [$from, $to])->distinct()->pluck('payment_date')
                ->map(fn ($d) => substr((string) $d, 0, 10)))
            ->map(fn ($d) => substr((string) $d, 0, 10))->unique()->sortDesc()->values();

        $out = [];
        foreach ($days as $date) {
            $day = $this->figures($branch, $date);
            $closings = CashClosing::where('branch_id', $branch->id)->whereDate('date', $date)->orderBy('shift')->get()->groupBy('user_id');
            $open = [];
            foreach ($day as $uid => $f) {
                $split = CashDrawers::shifts($branch, $date, (int) $uid, $closings[$uid] ?? collect(), $f);
                if ($split['open'] !== null) {
                    $open[] = ['user_id' => $uid, 'expected_cash' => $split['open']['expected_cash'], 'shifts' => count($split['shifts'])];
                }
            }
            if ($open) {
                $names = User::whereIn('id', array_column($open, 'user_id'))->pluck('name', 'id');
                $out[] = ['date' => $date, 'drawers' => array_map(fn ($d) => [...$d, 'name' => $names[$d['user_id']] ?? 'Unknown'], $open)];
            }
        }

        return ['days' => $out];
    }

    /** A closed shift: what was counted against what was expected then, and the expected cash now. */
    private function shift(CashClosing $c, array $live): array
    {
        return [
            'id' => $c->id, 'shift' => $c->shift, 'from' => $c->period_from, 'to' => $c->period_to,
            ...collect($c->only([...self::SNAPSHOT, 'card_count', 'card_amount']))->map(fn ($v) => (int) $v)->all(),
            'card_slips' => $c->card_slips, 'card_settled' => $c->card_settled, 'card_variance' => $c->card_variance,
            'opening_float' => $c->opening_float, 'counted_cash' => $c->counted_cash, 'denominations' => $c->denominations, 'variance' => $c->variance, 'note' => $c->note,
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
