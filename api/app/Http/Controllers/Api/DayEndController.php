<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\CashClosing;
use App\Models\User;
use App\Models\VoidRequest;
use App\Services\ReportService;
use App\Support\CashDrawers;
use App\Support\PaymentMethods;
use App\Support\ReportBranches;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * One day on one page (`reports:view` or `cash:close`): sales, takings by method, the cash
 * drawers, purchases, supplier payments, stock losses and what is still open. For the active
 * branch 🏬 or `?branches=all|1,3` (reports permission only), with a row per branch when
 * there are several. Profit and stock losses only with `stock:view-cost`. Money in paisa.
 */
class DayEndController extends Controller
{
    public function __construct(private readonly ReportService $reports) {}

    /** `?date=Y-m-d` (default today) */
    public function show(Request $request): array
    {
        $data = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'branches' => ['nullable', 'string', 'max:200'],
        ]);
        $date = $data['date'] ?? today()->toDateString();
        $user = $request->user();
        $branches = $user->can('reports:view') ? ReportBranches::resolve($request) : collect([$request->attributes->get('branch')]);
        $ids = $branches->pluck('id')->all();
        $cost = $user->can('stock:view-cost');

        $drawers = $this->drawers($branches, $date);
        $perBranch = $branches->map(fn (Branch $b) => $this->branchFigures($b, $date, $cost, $drawers->where('branch_id', $b->id)));

        return [
            'date' => $date,
            'is_today' => $date === today()->toDateString(),
            'branches' => $branches->map(fn (Branch $b) => ['id' => $b->id, 'code' => $b->code, 'name' => $b->name])->values(),
            'sales' => [
                ...$this->reports->salesSummary($ids, $date, $date, $cost),
                'returns_count' => DB::table('sale_returns')->whereIn('branch_id', $ids)->whereDate('created_at', $date)->count(),
                'credit' => (int) DB::table('sales')->whereIn('branch_id', $ids)->whereNull('voided_at')->whereDate('created_at', $date)->sum('credit_amount'),
            ],
            'payments' => $this->reports->payments($ids, $date, $date)->map(fn ($p) => [...$p, 'label' => PaymentMethods::label($p['method'])])->values(),
            'receipts' => $this->receipts($ids, $date),
            'cash' => $this->cashTotals($drawers),
            'drawers' => $drawers->values(),
            'purchases' => $user->can('purchases:view') ? $this->purchases($ids, $date) : null,
            'stock' => $cost ? $this->stockLosses($ids, $date) : null,
            'pending_voids' => VoidRequest::where('status', VoidRequest::PENDING)->whereHas('sale', fn ($q) => $q->whereIn('branch_id', $ids)->whereDate('created_at', $date))->count(),
            'by_branch' => $branches->count() > 1 ? $perBranch->values() : [],
        ];
    }

    /** Every drawer of the day (anyone who sold, refunded or took a payment): its shifts counted so far and what is still open. */
    private function drawers(Collection $branches, string $date): Collection
    {
        $rows = collect();
        foreach ($branches as $b) {
            $live = CashDrawers::figures($b, $date);
            $closings = CashClosing::where('branch_id', $b->id)->whereDate('date', $date)->orderBy('shift')->get()->groupBy('user_id');
            foreach ($live->keys()->merge($closings->keys())->unique() as $uid) {
                $f = $live[$uid] ?? CashDrawers::empty();
                $cs = $closings[$uid] ?? collect();
                $split = CashDrawers::shifts($b, $date, (int) $uid, $cs, $f);
                $counted = $cs->isNotEmpty();
                $rows->push([
                    'branch_id' => $b->id,
                    'branch_code' => $b->code,
                    'user_id' => $uid,
                    'sales_count' => $f['sales_count'],
                    'expected_cash' => $f['expected_cash'],
                    // Over the shifts counted so far.
                    'shifts' => $cs->count(),
                    'counted_cash' => $counted ? (int) $cs->sum('counted_cash') : null,
                    'opening_float' => $counted ? (int) $cs->sum('opening_float') : null,
                    'variance' => $counted ? (int) $cs->sum('variance') : null,
                    // Every shift counted; else `open_expected_cash` is still in the drawer, uncounted.
                    'closed' => $split['open'] === null,
                    'open_expected_cash' => $split['open']['expected_cash'] ?? 0,
                    // Card payments in the open shift, checked against the card machine at closing.
                    'open_card_count' => $split['open']['card_count'] ?? 0,
                    'open_card_amount' => $split['open']['card_amount'] ?? 0,
                    'changed_since_close' => collect($split['shifts'])->contains(fn ($s) => $s['closing']->expected_cash !== $s['live']['expected_cash']),
                    'pending_voids' => $f['pending_voids'],
                ]);
            }
        }
        $names = User::whereIn('id', $rows->pluck('user_id')->unique())->pluck('name', 'id');

        return $rows->map(fn ($r) => [...$r, 'name' => $names[$r['user_id']] ?? 'Unknown'])->sortBy(['branch_code', 'name'])->values();
    }

    private function cashTotals(Collection $drawers): array
    {
        $counted = $drawers->where('shifts', '>', 0);

        return [
            'expected' => $drawers->sum('expected_cash'),
            'counted' => $counted->sum('counted_cash'),
            'floats' => $counted->sum('opening_float'),
            'variance' => $counted->sum('variance'),
            'drawers' => $drawers->count(),
            'closed' => $drawers->where('closed', true)->count(),
            // Cash that should be there but nobody has counted yet (since each drawer's last closing).
            'not_counted' => $drawers->sum('open_expected_cash'),
        ];
    }

    /** Money received on customer accounts, by method. */
    private function receipts(array $ids, string $date): Collection
    {
        return DB::table('customer_payments')->whereIn('branch_id', $ids)->whereNull('voided_at')->whereDate('created_at', $date)
            ->groupBy('method')->selectRaw('method, COUNT(*) as n, SUM(amount) as amount')->orderByDesc('amount')->get()
            ->map(fn ($r) => ['method' => $r->method, 'label' => PaymentMethods::label($r->method), 'count' => (int) $r->n, 'amount' => (int) $r->amount]);
    }

    /** Goods received and supplier payments entered that day. */
    private function purchases(array $ids, string $date): array
    {
        $posted = DB::table('grns')->whereIn('branch_id', $ids)->whereIn('status', ['posted', 'reversed'])->whereDate('posted_at', $date)
            ->selectRaw('COUNT(*) as n, COALESCE(SUM(total), 0) as amount')->first();
        $reversed = DB::table('grns')->whereIn('branch_id', $ids)->where('status', 'reversed')->whereDate('reversed_at', $date)
            ->selectRaw('COUNT(*) as n, COALESCE(SUM(total), 0) as amount')->first();
        $paid = DB::table('supplier_payments')->whereIn('branch_id', $ids)->whereNull('voided_at')->whereDate('created_at', $date)
            ->selectRaw("COUNT(*) as n, COALESCE(SUM(amount), 0) as amount, COALESCE(SUM(CASE WHEN method = 'cash' THEN amount ELSE 0 END), 0) as cash")->first();

        return [
            'received_count' => (int) $posted->n,
            'received_amount' => (int) $posted->amount,
            'reversed_count' => (int) $reversed->n,
            'reversed_amount' => (int) $reversed->amount,
            'drafts' => DB::table('grns')->whereIn('branch_id', $ids)->where('status', 'draft')->count(),
            'supplier_payments_count' => (int) $paid->n,
            'supplier_payments' => (int) $paid->amount,
            'supplier_payments_cash' => (int) $paid->cash,
        ];
    }

    /** Stock corrections of the day at cost: losses (damaged, lost, expired…) and finds. */
    private function stockLosses(array $ids, string $date): array
    {
        $rows = DB::table('stock_adjustments')->whereIn('branch_id', $ids)->whereDate('created_at', $date)
            ->groupBy('reason')->selectRaw('reason, COUNT(*) as n, SUM(value) as value')->get();

        return [
            'adjustments' => (int) $rows->sum('n'),
            'lost_value' => (int) -$rows->where('value', '<', 0)->sum('value'),
            'found_value' => (int) $rows->where('value', '>', 0)->sum('value'),
            'written_off' => (int) -($rows->firstWhere('reason', 'expired')->value ?? 0),
        ];
    }

    private function branchFigures(Branch $b, string $date, bool $cost, Collection $drawers): array
    {
        $s = $this->reports->salesSummary([$b->id], $date, $date, $cost);

        return [
            'id' => $b->id, 'code' => $b->code, 'name' => $b->name,
            'bills' => $s['bills'], 'returns' => $s['returns'], 'net' => $s['net'], 'profit' => $s['profit'],
            'cash' => $this->cashTotals($drawers),
        ];
    }
}
