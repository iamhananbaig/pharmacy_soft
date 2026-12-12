<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\PriceList;
use App\Models\PriceListItem;
use App\Models\ProductUnit;
use App\Models\VoidRequest;
use App\Services\ReportService;
use App\Support\CustomerLedger;
use App\Support\PaymentMethods;
use App\Support\ReportBranches;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Dashboard and reports (`reports:view`) for the active branch 🏬, or the branches in
 * `?branches=all|1,3` (see ReportBranches) — figures are combined; `group=branch` splits them. Costs and profit only with `stock:view-cost`.
 * Money in paisa, quantities in base units. Dates are inclusive (Y-m-d).
 */
class ReportController extends Controller
{
    public function __construct(private readonly ReportService $reports) {}

    /** Today, this month, the last 30 days, top products, payments, what is owed both ways, stock value. */
    public function dashboard(Request $request): array
    {
        [$ids, $branches] = $this->scope($request);
        $user = $request->user();
        $cost = $user->can('stock:view-cost');
        $today = today();
        $t = $today->toDateString();
        $monthStart = $today->copy()->startOfMonth()->toDateString();
        $lastMonthStart = $today->copy()->subMonthNoOverflow()->startOfMonth();
        $lastMonthSameDay = $lastMonthStart->copy()->addDays(min($today->day, $lastMonthStart->daysInMonth) - 1)->toDateString();

        $stock = DB::table('batches')->whereIn('branch_id', $ids)->where('qty_on_hand', '>', 0)
            ->selectRaw('COALESCE(SUM(qty_on_hand * unit_cost), 0) as value')
            ->selectRaw('COALESCE(SUM(CASE WHEN expiry_date < ? THEN qty_on_hand * unit_cost ELSE 0 END), 0) as expired', [$t])->first();
        $writtenOff = (int) -DB::table('stock_adjustments')->whereIn('branch_id', $ids)->where('reason', 'expired')->where('created_at', '>=', $monthStart)->sum('value');

        $receivables = null;
        if ($user->can('customers:view')) {
            $owing = DB::table('customer_ledger_entries')->groupBy('customer_id')->havingRaw('SUM(amount) != 0')->pluck('customer_id')->all();
            $ageing = collect(CustomerLedger::ageing($owing));
            $receivables = ['customers' => count($owing), 'balance' => $ageing->sum('balance'), 'overdue' => $ageing->sum('overdue')];
        }

        return [
            'scope' => $branches->count() > 1 ? 'all' : 'branch',
            'today' => $this->reports->salesSummary($ids, $t, $t, $cost),
            'yesterday' => $this->reports->salesSummary($ids, $today->copy()->subDay()->toDateString(), $today->copy()->subDay()->toDateString(), $cost),
            'month' => $this->reports->salesSummary($ids, $monthStart, $t, $cost),
            'last_month_to_date' => $this->reports->salesSummary($ids, $lastMonthStart->toDateString(), $lastMonthSameDay, $cost),
            'daily' => $this->reports->salesBy('day', $ids, $today->copy()->subDays(29)->toDateString(), $t, $cost),
            'top_products' => $this->reports->salesBy('product', $ids, $monthStart, $t, $cost)->take(8)->values(),
            'payments_today' => $this->reports->payments($ids, $t, $t)->map(fn ($p) => [...$p, 'label' => PaymentMethods::label($p['method'])]),
            // Money customers paid on their accounts today (not a sale, but it is taken).
            'receipts_today' => DB::table('customer_payments')->whereIn('branch_id', $ids)->whereNull('voided_at')->whereDate('created_at', $t)
                ->groupBy('method')->selectRaw('method, SUM(amount) as amount')->get()
                ->map(fn ($r) => ['method' => $r->method, 'label' => PaymentMethods::label($r->method), 'amount' => (int) $r->amount])->values(),
            'branches' => $branches->count() > 1 ? $branches->map(fn (Branch $b) => [
                'id' => $b->id, 'code' => $b->code, 'name' => $b->name,
                'today' => $this->reports->salesSummary([$b->id], $t, $t, $cost)['net'],
                'month' => $this->reports->salesSummary([$b->id], $monthStart, $t, $cost),
            ])->values() : [],
            'receivables' => $receivables,
            'payables' => $user->can('suppliers:ledger') ? (int) DB::table('supplier_ledger_entries')->whereIn('branch_id', $ids)->sum('amount') : null,
            'stock' => $cost ? ['value' => (int) round((float) $stock->value), 'expired' => (int) round((float) $stock->expired), 'written_off_month' => $writtenOff] : null,
            'pending_voids' => VoidRequest::where('status', VoidRequest::PENDING)->whereHas('sale', fn ($q) => $q->whereIn('branch_id', $ids))->count(),
        ];
    }

    /** `?from&to&group=day|product|category|manufacturer|cashier|customer|branch|payment` → `{ summary, rows }` */
    public function sales(Request $request): array
    {
        $data = $request->validate([
            ...$this->periodRules(),
            'group' => ['required', Rule::in(['day', 'product', 'category', 'manufacturer', 'cashier', 'customer', 'branch', 'payment'])],
        ]);
        [$ids] = $this->scope($request);
        $cost = $request->user()->can('stock:view-cost');

        return [
            'summary' => $this->reports->salesSummary($ids, $data['from'], $data['to'], $cost),
            'rows' => $data['group'] === 'payment'
                ? $this->reports->payments($ids, $data['from'], $data['to'])->map(fn ($p) => [...$p, 'label' => PaymentMethods::label($p['method'])])
                : $this->reports->salesBy($data['group'], $ids, $data['from'], $data['to'], $cost),
        ];
    }

    /** `?group=product|category|manufacturer|branch` → rows with sellable / expired qty and value at cost, MRP and selling price. Needs `stock:view-cost`. */
    public function stockValuation(Request $request): array
    {
        $group = $request->validate(['group' => ['nullable', Rule::in(['product', 'category', 'manufacturer', 'branch'])]])['group'] ?? 'product';
        abort_unless($request->user()->can('stock:view-cost'), 403, 'Stock value needs the “See cost prices” permission.');
        [$ids, $branches] = $this->scope($request);
        $rows = $group === 'branch'
            ? $this->reports->stockValuationByBranch($branches)
            : $this->reports->stockValuation($group, $ids, $branches->count() === 1 ? $branches->first() : null);

        return [
            'rows' => $rows,
            'totals' => collect(['cost_value', 'expired_value', 'mrp_value', 'retail_value'])->mapWithKeys(fn ($k) => [$k => $rows->sum($k)]),
        ];
    }

    /** `?days=90` (30–365) → products with stock, what sold in that time, days of cover, dead / slow. */
    public function slowMoving(Request $request): array
    {
        $days = $request->validate(['days' => ['nullable', 'integer', 'min:7', 'max:365']])['days'] ?? 90;
        [$ids] = $this->scope($request);
        $rows = $this->reports->slowMoving($ids, $days);
        $cost = $request->user()->can('stock:view-cost');

        return [
            'days' => $days,
            'rows' => $cost ? $rows : $rows->map(fn ($r) => [...$r, 'value' => null]),
            'dead_value' => $cost ? $rows->where('status', 'dead')->sum('value') : null,
        ];
    }

    /**
     * Sales register — one row per line: sold (+), voided (−, on the day of the void) and returned
     * (−, on the day of the return); every row carries the bill's number and `type`
     * (sale · void · return). `?from&to&search&user_id&type&page&per_page` (`all=1`: every row, up
     * to 20 000, for export). → `{ data: [...], current_page, last_page, total, totals: { lines,
     * bills, gross, discount, amount (net), sales, voids, void_bills, returns, return_count, cost?,
     * profit? } }`. Cost / profit need `stock:view-cost`. Amounts are before bill rounding.
     */
    public function salesRegister(Request $request): array
    {
        $data = $request->validate([
            ...$this->periodRules(),
            'search' => ['nullable', 'string', 'max:100'],
            'user_id' => ['nullable', 'integer'],
            'type' => ['nullable', Rule::in(['sale', 'void', 'return'])],
            'all' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:10', 'max:500'],
        ]);
        [$ids] = $this->scope($request);
        $cost = $request->user()->can('stock:view-cost');
        [$query, $totals] = $this->reports->salesRegister($ids, $data['from'], $data['to'], $data);
        $pay = [];
        $row = function ($r) use (&$pay, $cost) {
            return [
                'type' => $r->kind,
                'sale_id' => $r->sale_id,
                'number' => $r->number,
                'date' => substr($r->at, 0, 10),
                'time' => substr($r->at, 11, 5),
                'branch' => $r->branch,
                'cashier' => $r->cashier,
                'customer' => $r->customer ?? $r->patient_name,
                'code' => $r->code,
                'product' => trim($r->name.' '.$r->strength),
                'unit' => $r->unit,
                'quantity' => (float) $r->quantity == (int) $r->quantity ? (int) $r->quantity : round((float) $r->quantity, 2),
                'rate' => (int) $r->unit_price,
                'gross' => (int) $r->gross,
                'discount_percent' => (float) $r->discount_percent,
                'deal_discount' => (int) $r->deal_discount,
                'bill_discount' => (int) $r->bill_discount,
                'discount' => (int) $r->discount_amount,
                'amount' => (int) $r->total,
                'cost' => $cost ? (int) $r->cost : null,
                'profit' => $cost ? (int) $r->total - (int) $r->cost : null,
                'payment' => collect(explode(',', (string) $r->methods))->filter()->map(fn ($m) => PaymentMethods::label($m))->join(' + '),
                // Amount by method (cash, card, jazzcash…): the bill's payments spread over its lines.
                'payments' => (object) ($pay[ReportService::registerKey($r)] ?? []),
            ];
        };
        // Totals by method over every row of the period (not just this page), and the methods used.
        $byMethod = [];
        foreach ($this->reports->registerPayments((clone $query)->reorder()->select(['x.kind', 'x.sale_id', 'x.line_id', 'x.total', 'x.methods', 'x.at'])->get()) as $split) {
            foreach ($split as $m => $a) {
                $byMethod[$m] = ($byMethod[$m] ?? 0) + $a;
            }
        }
        $order = array_keys(PaymentMethods::LABELS);
        $methods = collect(array_keys($byMethod))->sortBy(fn ($m) => ($i = array_search($m, $order, true)) === false ? 99 : $i)->values()
            ->map(fn ($m) => ['method' => $m, 'label' => PaymentMethods::label($m)])->all();
        $totals['payments'] = (object) $byMethod;
        $totals = [...$totals, 'cost' => $cost ? $totals['cost'] : null, 'profit' => $cost ? $totals['amount'] - $totals['cost'] : null];
        if ($request->boolean('all')) {
            $items = $query->limit(20000)->get();
            $pay = $this->reports->registerPayments($items);
            $rows = $items->map($row);

            return ['data' => $rows, 'current_page' => 1, 'last_page' => 1, 'total' => $rows->count(), 'totals' => $totals, 'methods' => $methods];
        }
        $page = $query->paginate($request->integer('per_page', 100));
        $pay = $this->reports->registerPayments($page->items());

        return [
            'data' => collect($page->items())->map($row),
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'total' => $page->total(),
            'totals' => $totals,
            'methods' => $methods,
        ];
    }

    /**
     * Stock movement: `?from&to&search` → per product, in base units: opening, purchased, sold,
     * customer_returns, supplier_returns, expired, adjusted, closing; plus `totals` (same keys).
     */
    public function stockMovement(Request $request): array
    {
        $data = $request->validate([...$this->periodRules(), 'search' => ['nullable', 'string', 'max:100']]);
        [$ids] = $this->scope($request);
        $rows = $this->reports->stockMovement($ids, $data['from'], $data['to'], trim((string) ($data['search'] ?? '')));
        $keys = ['opening', 'purchased', 'sold', 'customer_returns', 'supplier_returns', 'expired', 'adjusted', 'closing'];

        return ['rows' => $rows, 'totals' => collect($keys)->mapWithKeys(fn ($k) => [$k => $rows->sum($k)])];
    }

    /** `?from&to&group=supplier|product|branch` → posted GRNs by invoice date. Needs `purchases:view`. */
    public function purchases(Request $request): array
    {
        $data = $request->validate([...$this->periodRules(), 'group' => ['required', Rule::in(['supplier', 'product', 'branch'])]]);
        abort_unless($request->user()->can('purchases:view'), 403);
        [$ids] = $this->scope($request);
        $rows = $this->reports->purchasesBy($data['group'], $ids, $data['from'], $data['to']);

        return ['rows' => $rows, 'totals' => ['amount' => $rows->sum('amount'), 'bonus_value' => $rows->sum('bonus_value'), 'lines' => $rows->sum('lines')]];
    }

    /**
     * Price lists side by side: every sellable pack with its main price and each active
     * override list's own price; with `stock:view-cost`, the latest cost and margin on the main
     * price. `?search&only_overridden=1`, paginated (50).
     */
    public function priceLists(Request $request)
    {
        $request->validate(['search' => ['nullable', 'string', 'max:100'], 'only_overridden' => ['nullable', 'boolean'], 'all_packs' => ['nullable', 'boolean']]);
        $lists = PriceList::where('is_active', true)->orderByDesc('is_main')->orderBy('name')->get(['id', 'name', 'is_main', 'discount_percent']);
        $main = $lists->firstWhere('is_main', true);
        $search = trim((string) $request->input('search'));
        $cost = $request->user()->can('stock:view-cost');
        [$ids] = $this->scope($request);

        $page = ProductUnit::with('product')->where('product_units.is_active', true)
            ->join('products as p', 'p.id', '=', 'product_units.product_id')->where('p.is_active', true)
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->where('p.name', 'like', "%{$search}%")->orWhere('p.code', $search)))
            ->when($request->boolean('only_overridden'), fn ($q) => $q->whereIn('product_units.id', PriceListItem::where('price_list_id', '!=', $main->id)->select('product_unit_id')))
            // Packs priced only from another pack (a strip from its box) are left out unless asked for.
            ->when(! $request->boolean('all_packs') && ! $request->boolean('only_overridden'), fn ($q) => $q->whereIn('product_units.id', PriceListItem::select('product_unit_id')))
            ->orderBy('p.name')->orderBy('product_units.multiplier')
            ->select('product_units.*')
            ->paginate(50);
        $unitIds = $page->getCollection()->pluck('id');
        $prices = PriceListItem::whereIn('product_unit_id', $unitIds)->get()->groupBy('product_unit_id');
        $costs = $cost ? DB::table('batches')->whereIn('branch_id', $ids)->whereIn('product_id', $page->getCollection()->pluck('product_id'))
            ->orderByDesc('id')->get(['product_id', 'unit_cost'])->unique('product_id')->pluck('unit_cost', 'product_id') : collect();

        return [
            'lists' => $lists->map(fn ($l) => ['id' => $l->id, 'name' => $l->name, 'is_main' => $l->is_main, 'discount_percent' => $l->discount_percent !== null ? (float) $l->discount_percent : null])->values(),
            'rows' => $page->through(function (ProductUnit $u) use ($prices, $lists, $main, $costs, $cost) {
                $byList = ($prices[$u->id] ?? collect())->pluck('price', 'price_list_id');
                $mainPrice = $byList[$main->id] ?? null;
                $unitCost = $cost && isset($costs[$u->product_id]) ? (int) round((float) $costs[$u->product_id] * $u->multiplier) : null;

                return [
                    'product_unit_id' => $u->id,
                    'code' => $u->product->code,
                    'name' => $u->product->displayName(),
                    'unit' => $u->name,
                    'multiplier' => $u->multiplier,
                    'prices' => $lists->mapWithKeys(fn ($l) => [$l->id => $byList[$l->id] ?? null]),
                    'cost' => $unitCost,
                    'margin' => $unitCost !== null && $mainPrice ? round(($mainPrice - $unitCost) / $mainPrice * 100, 1) : null,
                ];
            }),
        ];
    }

    private function periodRules(): array
    {
        return [
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'scope' => ['nullable', Rule::in(['branch', 'all'])],
            'branches' => ['nullable', 'string', 'max:200'],
        ];
    }

    /** @return array{0: int[], 1: Collection<int, Branch>} */
    private function scope(Request $request): array
    {
        $branches = ReportBranches::resolve($request);

        return [$branches->pluck('id')->all(), $branches];
    }

    /** Branches this user can pick in the report filter. */
    public function branches(Request $request): array
    {
        $active = $request->attributes->get('branch');

        return [
            'active_id' => $active->id,
            'branches' => ReportBranches::allowed($request)->map(fn (Branch $b) => ['id' => $b->id, 'code' => $b->code, 'name' => $b->name])->values(),
        ];
    }
}
