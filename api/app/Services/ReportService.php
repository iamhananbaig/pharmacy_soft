<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Product;
use App\Models\ProductUnit;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The numbers behind the dashboard and reports. All money is paisa; quantities base units.
 *
 * Every figure belongs to the day it was entered and never changes afterwards: a sale
 * counts on the day it was made, a return on the day it was taken back (it lowers that
 * day's sales and cost, not the original day's). Voids are only allowed on the day of the
 * sale, so a voided bill simply never counts. Profit = net sales − cost of the batches sold.
 */
class ReportService
{
    public function __construct(private readonly PricingService $pricing) {}

    /**
     * One row per sale line (on the sale's day) and per returned line (on the return's day,
     * negative), as subquery `e`: `d, sale_id (null for returns), product_id, user_id (the
     * cashier who sold it), customer_id, branch_id, gross, discount, returns, net, cost, qty`.
     */
    public function events(array $branchIds, string $from, string $to): Builder
    {
        $sales = DB::table('sale_items as si')->join('sales as s', 's.id', '=', 'si.sale_id')
            ->whereIn('s.branch_id', $branchIds)->whereNull('s.voided_at')
            ->where('s.created_at', '>=', $from)->where('s.created_at', '<', $this->after($to))
            ->selectRaw('DATE(s.created_at) as d, s.id as sale_id, si.product_id, s.user_id, s.customer_id, s.branch_id')
            ->selectRaw('si.total + si.discount_amount as gross, si.discount_amount as discount, 0 as returns, si.total as net, si.cost as cost, si.base_qty as qty');
        $returns = DB::table('sale_return_items as ri')->join('sale_returns as sr', 'sr.id', '=', 'ri.sale_return_id')
            ->join('sale_items as si', 'si.id', '=', 'ri.sale_item_id')->join('sales as s', 's.id', '=', 'si.sale_id')
            ->whereIn('sr.branch_id', $branchIds)
            ->where('sr.created_at', '>=', $from)->where('sr.created_at', '<', $this->after($to))
            ->selectRaw('DATE(sr.created_at) as d, NULL as sale_id, si.product_id, s.user_id, s.customer_id, s.branch_id')
            ->selectRaw('0 as gross, 0 as discount, ri.amount as returns, -ri.amount as net, -(si.cost * ri.base_qty / si.base_qty) as cost, -CAST(ri.base_qty AS SIGNED) as qty');

        return DB::query()->fromSub($sales->unionAll($returns), 'e');
    }

    /** Adds bills, qty, gross, discount, returns, net, cost to an events query. */
    public function salesAggregates(Builder $q): Builder
    {
        return $q->selectRaw('COUNT(DISTINCT e.sale_id) as bills')
            ->selectRaw('COALESCE(SUM(e.qty), 0) as qty')
            ->selectRaw('COALESCE(SUM(e.gross), 0) as gross')
            ->selectRaw('COALESCE(SUM(e.discount), 0) as discount')
            ->selectRaw('COALESCE(SUM(e.returns), 0) as returns')
            ->selectRaw('COALESCE(SUM(e.net), 0) as net')
            ->selectRaw('COALESCE(SUM(e.cost), 0) as cost');
    }

    /**
     * Sales grouped by `day | product | category | manufacturer | cashier | customer | branch`.
     *
     * @return Collection<int, array>
     */
    public function salesBy(string $group, array $branchIds, string $from, string $to, bool $withCost): Collection
    {
        $q = $this->events($branchIds, $from, $to);
        [$key, $label] = match ($group) {
            'day' => ['e.d', 'e.d'],
            'product' => ['e.product_id', "CONCAT(p.name, IF(p.strength IS NULL OR p.strength = '', '', CONCAT(' ', p.strength)))"],
            'category' => ['p.category_id', "COALESCE(c.name, '(no category)')"],
            'manufacturer' => ['p.manufacturer_id', "COALESCE(m.name, '(no manufacturer)')"],
            'cashier' => ['e.user_id', 'u.name'],
            'customer' => ['e.customer_id', "COALESCE(cu.name, 'Walk-in')"],
            'branch' => ['e.branch_id', "CONCAT(b.code, ' ', b.name)"],
        };
        if (in_array($group, ['product', 'category', 'manufacturer'], true)) {
            $q->join('products as p', 'p.id', '=', 'e.product_id');
            $q->when($group === 'category', fn ($q) => $q->leftJoin('categories as c', 'c.id', '=', 'p.category_id'))
                ->when($group === 'manufacturer', fn ($q) => $q->leftJoin('manufacturers as m', 'm.id', '=', 'p.manufacturer_id'))
                ->when($group === 'product', fn ($q) => $q->addSelect('p.code'));
        }
        $q->when($group === 'cashier', fn ($q) => $q->join('users as u', 'u.id', '=', 'e.user_id'))
            ->when($group === 'customer', fn ($q) => $q->leftJoin('customers as cu', 'cu.id', '=', 'e.customer_id'))
            ->when($group === 'branch', fn ($q) => $q->join('branches as b', 'b.id', '=', 'e.branch_id'));

        $rows = $this->salesAggregates($q->selectRaw("{$key} as k, {$label} as label")->groupByRaw("{$key}, {$label}".($group === 'product' ? ', p.code' : '')))
            ->orderBy($group === 'day' ? 'k' : 'net', $group === 'day' ? 'asc' : 'desc')
            ->get();

        return $rows->map(fn ($r) => $this->salesRow($r, $withCost, ['key' => $r->k, 'label' => (string) $r->label, 'code' => $r->code ?? null]));
    }

    /** Totals of the period, including whole-bill rounding. */
    public function salesSummary(array $branchIds, string $from, string $to, bool $withCost): array
    {
        $t = $this->salesAggregates($this->events($branchIds, $from, $to))->first();
        $rounding = (int) DB::table('sales')->whereIn('branch_id', $branchIds)->whereNull('voided_at')
            ->where('created_at', '>=', $from)->where('created_at', '<', $this->after($to))->sum('rounding')
            // A cash refund rounded up pays out more: the shop's rounding goes down by it.
            - (int) DB::table('sale_returns')->whereIn('branch_id', $branchIds)
                ->where('created_at', '>=', $from)->where('created_at', '<', $this->after($to))->sum('rounding');
        $voided = DB::table('sales')->whereIn('branch_id', $branchIds)->whereNotNull('voided_at')
            ->where('created_at', '>=', $from)->where('created_at', '<', $this->after($to))->selectRaw('COUNT(*) as n, COALESCE(SUM(total), 0) as amount')->first();

        return [...$this->salesRow($t, $withCost), 'rounding' => $rounding, 'voided_bills' => (int) $voided->n, 'voided_amount' => (int) $voided->amount];
    }

    /** Takings by payment method (non-voided bills) and refunds by method, in the period. */
    public function payments(array $branchIds, string $from, string $to): Collection
    {
        $paid = DB::table('sale_payments as p')->join('sales as s', 's.id', '=', 'p.sale_id')
            ->whereIn('s.branch_id', $branchIds)->whereNull('s.voided_at')
            ->where('s.created_at', '>=', $from)->where('s.created_at', '<', $this->after($to))
            ->groupBy('p.method')->selectRaw('p.method, COUNT(DISTINCT s.id) as bills, SUM(p.amount) as amount')->get()->keyBy('method');
        $refunds = DB::table('sale_returns')->whereIn('branch_id', $branchIds)
            ->where('created_at', '>=', $from)->where('created_at', '<', $this->after($to))
            ->groupBy('refund_method')->selectRaw('refund_method as method, SUM(total) as amount')->pluck('amount', 'method');

        return $paid->keys()->merge($refunds->keys())->unique()->map(fn ($m) => [
            'method' => $m,
            'bills' => (int) ($paid[$m]->bills ?? 0),
            'amount' => (int) ($paid[$m]->amount ?? 0),
            'refunds' => (int) ($refunds[$m] ?? 0),
            'net' => (int) ($paid[$m]->amount ?? 0) - (int) ($refunds[$m] ?? 0),
        ])->sortByDesc('net')->values();
    }

    /**
     * Stock on hand at cost, at MRP and at today's selling price, per product (or category /
     * manufacturer). `$pricingBranch` null = main list.
     *
     * @return Collection<int, array>
     */
    public function stockValuation(string $group, array $branchIds, ?Branch $pricingBranch): Collection
    {
        $today = today()->toDateString();
        $rows = DB::table('batches as b')->join('products as p', 'p.id', '=', 'b.product_id')
            ->leftJoin('categories as c', 'c.id', '=', 'p.category_id')->leftJoin('manufacturers as m', 'm.id', '=', 'p.manufacturer_id')
            ->whereIn('b.branch_id', $branchIds)->where('b.qty_on_hand', '>', 0)
            ->groupBy('b.product_id', 'p.code', 'p.name', 'p.strength', 'c.name', 'm.name')
            ->select('b.product_id', 'p.code', 'p.name', 'p.strength', 'c.name as category', 'm.name as manufacturer')
            ->selectRaw('SUM(CASE WHEN b.expiry_date IS NULL OR b.expiry_date >= ? THEN b.qty_on_hand ELSE 0 END) as sellable', [$today])
            ->selectRaw('SUM(CASE WHEN b.expiry_date < ? THEN b.qty_on_hand ELSE 0 END) as expired', [$today])
            ->selectRaw('SUM(b.qty_on_hand * b.unit_cost) as cost_value')
            ->selectRaw('SUM(CASE WHEN b.expiry_date < ? THEN b.qty_on_hand * b.unit_cost ELSE 0 END) as expired_value', [$today])
            ->selectRaw('SUM(CASE WHEN (b.expiry_date IS NULL OR b.expiry_date >= ?) AND b.mrp IS NOT NULL THEN b.qty_on_hand * b.mrp ELSE 0 END) as mrp_value', [$today])
            ->get();

        return $this->valueRows($rows, $group, $pricingBranch);
    }

    /**
     * Stock value per branch: each branch priced at its own selling prices.
     *
     * @param  Collection<int, Branch>  $branches
     */
    public function stockValuationByBranch(Collection $branches): Collection
    {
        return $branches->map(function (Branch $b) {
            $rows = $this->stockValuation('product', [$b->id], $b);

            return [
                'key' => $b->id, 'code' => $b->code, 'label' => "{$b->code} {$b->name}", 'products' => $rows->count(), 'sellable' => null, 'expired' => null,
                ...collect(['cost_value', 'expired_value', 'mrp_value'])->mapWithKeys(fn ($k) => [$k => $rows->sum($k)])->all(),
                'retail_value' => $rows->sum(fn ($r) => $r['retail_value'] ?? 0),
            ];
        })->sortByDesc('cost_value')->values();
    }

    private function valueRows(Collection $rows, string $group, ?Branch $pricingBranch): Collection
    {
        // Selling price of one base unit, as the till would charge it.
        $baseUnits = ProductUnit::whereIn('product_id', $rows->pluck('product_id'))->where('is_active', true)->where('multiplier', 1)->get();
        $prices = $this->pricing->resolveMany($baseUnits, $pricingBranch);
        $basePrice = $baseUnits->mapWithKeys(fn ($u) => [$u->product_id => $prices[$u->id]['price'] ?? null]);

        $perProduct = $rows->map(fn ($r) => [
            'key' => $r->product_id,
            'code' => $r->code,
            'label' => trim($r->name.' '.$r->strength),
            'category' => $r->category ?? '(no category)',
            'manufacturer' => $r->manufacturer ?? '(no manufacturer)',
            'products' => 1,
            'sellable' => (int) $r->sellable,
            'expired' => (int) $r->expired,
            'cost_value' => (int) round((float) $r->cost_value),
            'expired_value' => (int) round((float) $r->expired_value),
            'mrp_value' => (int) round((float) $r->mrp_value),
            'retail_value' => isset($basePrice[$r->product_id]) ? (int) $r->sellable * $basePrice[$r->product_id] : null,
        ]);
        if ($group === 'product') {
            return $perProduct->sortByDesc('cost_value')->values();
        }

        return $perProduct->groupBy($group)->map(fn ($rows, $name) => [
            'key' => $name,
            'code' => null,
            'label' => $name,
            'products' => $rows->count(),
            'sellable' => null,
            'expired' => null,
            'cost_value' => $rows->sum('cost_value'),
            'expired_value' => $rows->sum('expired_value'),
            'mrp_value' => $rows->sum('mrp_value'),
            'retail_value' => $rows->sum(fn ($r) => $r['retail_value'] ?? 0),
        ])->sortByDesc('cost_value')->values();
    }

    /**
     * Products holding sellable stock, with what sold in the last `$days` days: dead = nothing,
     * and `cover_days` = how long the stock lasts at that rate.
     *
     * @return Collection<int, array>
     */
    public function slowMoving(array $branchIds, int $days): Collection
    {
        $today = today()->toDateString();
        $since = today()->subDays($days)->toDateString();
        $stock = DB::table('batches')->whereIn('branch_id', $branchIds)->where('qty_on_hand', '>', 0)
            ->where(fn ($q) => $q->whereNull('expiry_date')->orWhere('expiry_date', '>=', $today))
            ->groupBy('product_id')->selectRaw('product_id, SUM(qty_on_hand) as on_hand, SUM(qty_on_hand * unit_cost) as value, MIN(expiry_date) as next_expiry');
        $sold = $this->events($branchIds, $since, $today)->groupBy('e.product_id')
            ->selectRaw('e.product_id, SUM(e.qty) as sold');
        $firstIn = DB::table('stock_movements')->whereIn('branch_id', $branchIds)->where('qty', '>', 0)
            ->groupBy('product_id')->selectRaw('product_id, MIN(created_at) as first_in');
        $last = DB::table('sale_items as si')->join('sales as s', 's.id', '=', 'si.sale_id')->whereIn('s.branch_id', $branchIds)->whereNull('s.voided_at')
            ->groupBy('si.product_id')->selectRaw('si.product_id, MAX(s.created_at) as last_sold');

        $rows = DB::query()->fromSub($stock, 'st')
            ->join('products as p', 'p.id', '=', 'st.product_id')
            ->leftJoinSub($sold, 'so', 'so.product_id', '=', 'st.product_id')
            ->leftJoinSub($last, 'ls', 'ls.product_id', '=', 'st.product_id')
            ->leftJoinSub($firstIn, 'fi', 'fi.product_id', '=', 'st.product_id')
            ->select('st.product_id', 'p.code', 'p.name', 'p.strength', 'st.on_hand', 'st.value', 'st.next_expiry', 'ls.last_sold', 'fi.first_in')
            ->selectRaw('COALESCE(so.sold, 0) as sold')
            ->get();
        $units = Product::with(['units' => fn ($q) => $q->where('is_active', true)])->whereIn('id', $rows->pluck('product_id'))->get()->keyBy('id');

        return $rows->map(function ($r) use ($days, $units) {
            $sold = (int) $r->sold;
            $onHand = (int) $r->on_hand;
            // A product stocked only recently is judged over the days it has been here, and
            // isn't called dead or slow until it has had a third of the period to sell.
            $held = $r->first_in ? (int) floor(Carbon::parse($r->first_in)->diffInDays(now())) + 1 : $days;
            $window = max(1, min($days, $held));
            $rate = $sold / $window;
            $status = $held < $days / 3 ? 'new' : ($sold === 0 ? 'dead' : ($onHand / $rate > 2 * $days ? 'slow' : 'moving'));

            return [
                'product_id' => $r->product_id,
                'code' => $r->code,
                'name' => trim($r->name.' '.$r->strength),
                'units' => $units[$r->product_id]->units->map(fn ($u) => ['name' => $u->name, 'multiplier' => $u->multiplier])->values(),
                'on_hand' => $onHand,
                'value' => (int) round((float) $r->value),
                'sold' => $sold,
                'last_sold' => $r->last_sold,
                'next_expiry' => $r->next_expiry,
                'days_in_stock' => $held,
                'cover_days' => $sold > 0 ? (int) round($onHand / $rate) : null,
                'status' => $status,
            ];
        })->sort(function ($a, $b) {
            // Dead first, then slow, then the rest; the most money tied up first within each.
            $rank = ['dead' => 3, 'slow' => 2, 'moving' => 1, 'new' => 0];

            return [$rank[$b['status']], $b['value']] <=> [$rank[$a['status']], $a['value']];
        })->values();
    }

    /**
     * Goods received in the period by invoice date, by `supplier | product`. A GRN reversed
     * later counts as a negative on the day it was reversed (past figures don't change).
     *
     * @return Collection<int, array>
     */
    public function purchasesBy(string $group, array $branchIds, string $from, string $to): Collection
    {
        $q = DB::table('grn_items as gi')->join('grns as g', 'g.id', '=', 'gi.grn_id')->join('product_units as u', 'u.id', '=', 'gi.product_unit_id')
            ->whereIn('g.status', ['posted', 'reversed'])->whereIn('g.branch_id', $branchIds)
            ->where(fn ($w) => $w->whereRaw('COALESCE(g.invoice_date, DATE(g.posted_at)) BETWEEN ? AND ?', [$from, $to])
                ->orWhereRaw("g.status = 'reversed' AND DATE(g.reversed_at) BETWEEN ? AND ?", [$from, $to]));
        // +1 when received in the period, −1 when reversed in it (both → 0).
        $in = '(COALESCE(g.invoice_date, DATE(g.posted_at)) BETWEEN ? AND ?)';
        $sign = "CAST({$in} - (g.status = 'reversed' AND DATE(g.reversed_at) BETWEEN ? AND ?) AS SIGNED)";
        $sb = [$from, $to, $from, $to];
        $amount = 'ROUND(gi.quantity * COALESCE(gi.unit_cost, 0) * (1 - gi.discount_percent / 100))';
        if ($group === 'branch') {
            $q->join('branches as br', 'br.id', '=', 'g.branch_id')->groupBy('g.branch_id', 'br.code', 'br.name')
                ->select('g.branch_id as k', 'br.code')->selectRaw("CONCAT(br.code, ' ', br.name) as label");
        } elseif ($group === 'supplier') {
            $q->join('suppliers as sp', 'sp.id', '=', 'g.supplier_id')->groupBy('g.supplier_id', 'sp.name')
                ->select('g.supplier_id as k', 'sp.name as label');
        } else {
            $q->join('products as p', 'p.id', '=', 'gi.product_id')->groupBy('gi.product_id', 'p.code', 'p.name', 'p.strength')
                ->select('gi.product_id as k', 'p.code')->selectRaw("CONCAT(p.name, IF(p.strength IS NULL OR p.strength = '', '', CONCAT(' ', p.strength))) as label");
        }
        $rows = $q->selectRaw("COUNT(DISTINCT CASE WHEN {$in} THEN g.id END) as grns", [$from, $to])
            ->selectRaw("SUM({$sign}) as line_count", $sb)
            ->selectRaw("SUM({$sign} * CAST((gi.quantity + gi.bonus_qty) * u.multiplier AS SIGNED)) as qty", $sb)
            ->selectRaw("SUM({$sign} * CAST(gi.bonus_qty * u.multiplier AS SIGNED)) as bonus_qty", $sb)
            ->selectRaw("SUM({$sign} * CAST({$amount} AS SIGNED)) as amount", $sb)
            ->selectRaw("SUM({$sign} * CAST(gi.bonus_qty * COALESCE(gi.unit_cost, 0) AS SIGNED)) as bonus_value", $sb)
            ->orderByDesc('amount')->get();

        return $rows->map(fn ($r) => [
            'key' => $r->k, 'label' => $r->label, 'code' => $r->code ?? null,
            'grns' => (int) $r->grns, 'lines' => (int) $r->line_count, 'qty' => (int) $r->qty, 'bonus_qty' => (int) $r->bonus_qty,
            'amount' => (int) $r->amount, 'bonus_value' => (int) $r->bonus_value,
        ]);
    }

    private function salesRow(object $r, bool $withCost, array $extra = []): array
    {
        $net = (int) $r->net;
        $cost = (int) round((float) $r->cost);

        return [
            ...$extra,
            'bills' => (int) $r->bills,
            'qty' => (int) $r->qty,
            'gross' => (int) $r->gross,
            'discount' => (int) $r->discount,
            'returns' => (int) $r->returns,
            'net' => $net,
            'cost' => $withCost ? $cost : null,
            'profit' => $withCost ? $net - $cost : null,
            'margin' => $withCost && $net > 0 ? round(($net - $cost) / $net * 100, 1) : null,
        ];
    }

    /** End of `to` (dates are inclusive). */
    private function after(string $to): string
    {
        return date('Y-m-d', strtotime($to.' +1 day'));
    }

    /**
     * Stock movement per product over a period, in base units: what was there at the start,
     * what came in and went out by kind, and what was left. Every column comes from
     * `stock_movements`, so opening + in − out = closing exactly.
     * Columns: opening, purchased (GRNs, less reversals), sold (less voids), customer_returns,
     * supplier_returns, expired, adjusted (adjustments, counts, opening stock entered, transfers).
     *
     * @param  int[]  $branchIds
     */
    public function stockMovement(array $branchIds, string $from, string $to, string $search = ''): Collection
    {
        $start = $from.' 00:00:00';
        $end = date('Y-m-d', strtotime($to.' +1 day')).' 00:00:00';
        $kind = "CASE source WHEN 'grn' THEN 'purchased' WHEN 'sale' THEN 'sold' WHEN 'void' THEN 'sold'
            WHEN 'sale-return' THEN 'customer_returns' WHEN 'purchase-return' THEN 'supplier_returns'
            WHEN 'expiry' THEN 'expired' WHEN 'move' THEN 'move' ELSE 'adjusted' END";

        $opening = DB::table('stock_movements')->whereIn('branch_id', $branchIds)->where('created_at', '<', $start)
            ->groupBy('product_id')->selectRaw('product_id, SUM(qty) as qty')->pluck('qty', 'product_id');
        $period = DB::table('stock_movements')->whereIn('branch_id', $branchIds)->where('created_at', '>=', $start)->where('created_at', '<', $end)
            ->groupBy('product_id', DB::raw($kind))->selectRaw("product_id, {$kind} as kind, SUM(qty) as qty")->get()->groupBy('product_id');

        $ids = collect($opening->filter()->keys())->merge($period->keys())->unique()->values();
        $products = Product::with(['units' => fn ($q) => $q->where('is_active', true)->orderBy('multiplier')])
            ->whereIn('id', $ids)
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->where('name', 'like', "%{$search}%")->orWhere('code', $search)))
            ->orderBy('name')->orderBy('strength')->get();

        return $products->map(function (Product $p) use ($opening, $period) {
            $k = ($period[$p->id] ?? collect())->pluck('qty', 'kind')->map(fn ($v) => (int) $v);
            $open = (int) ($opening[$p->id] ?? 0);
            $row = [
                'product_id' => $p->id,
                'code' => $p->code,
                'name' => $p->displayName(),
                'units' => $p->units->map(fn ($u) => ['name' => $u->name, 'multiplier' => $u->multiplier])->values(),
                'opening' => $open,
                'purchased' => $k['purchased'] ?? 0,
                'sold' => -($k['sold'] ?? 0),
                'customer_returns' => $k['customer_returns'] ?? 0,
                'supplier_returns' => -($k['supplier_returns'] ?? 0),
                'expired' => -($k['expired'] ?? 0),
                'adjusted' => $k['adjusted'] ?? 0,
            ];
            $row['closing'] = $open + $k->except('move')->sum();

            return $row;
        })->values();
    }

    /**
     * How each register row was paid, by method: `[row key => [method => paisa]]` (key = kind-line_id;
     * returns as `return-{line_id}-{at}`). A bill's payments are spread over its lines in proportion
     * to their amounts (cumulative rounding, so a bill's lines add up to its payments exactly); a
     * void takes the same amounts back; a return is refunded by its refund method.
     *
     * @param  iterable<object{kind: string, sale_id: int, line_id: int, total: int, methods: ?string, at: string}>  $rows
     */
    public function registerPayments(iterable $rows): array
    {
        $rows = collect($rows);
        $saleIds = $rows->whereIn('kind', ['sale', 'void'])->pluck('sale_id')->unique()->values();
        $split = [];
        foreach ($saleIds->chunk(1000) as $chunk) {
            $payments = DB::table('sale_payments')->whereIn('sale_id', $chunk)->groupBy('sale_id', 'method')
                ->selectRaw('sale_id, method, SUM(amount) as amount')->get()->groupBy('sale_id');
            $lines = DB::table('sale_items')->whereIn('sale_id', $chunk)->orderBy('id')->get(['id', 'sale_id', 'total'])->groupBy('sale_id');
            foreach ($lines as $saleId => $ls) {
                $sum = (int) $ls->sum('total');
                foreach ($payments[$saleId] ?? [] as $pay) {
                    $amount = (int) $pay->amount;
                    $cum = 0;
                    $given = 0;
                    foreach ($ls as $l) {
                        $cum += (int) $l->total;
                        $upTo = $sum > 0 ? (int) round($amount * $cum / $sum) : $amount; // free lines: all on the first
                        $split[$l->id][$pay->method] = $upTo - $given;
                        $given = $upTo;
                    }
                }
            }
        }
        $out = [];
        foreach ($rows as $r) {
            $key = self::registerKey($r);
            if ($r->kind === 'return') {
                $out[$key] = [(string) $r->methods => (int) $r->total];
            } else {
                $sign = $r->kind === 'void' ? -1 : 1;
                $out[$key] = array_map(fn ($a) => $sign * $a, array_filter($split[$r->line_id] ?? [], fn ($a) => $a !== 0));
            }
        }

        return $out;
    }

    public static function registerKey(object $r): string
    {
        return $r->kind === 'return' ? "return-{$r->line_id}-{$r->at}" : "{$r->kind}-{$r->line_id}";
    }

    /**
     * Sales register rows: every line sold (+), every line of a voided bill again on the day it was
     * voided (−), and every line returned on the day of the return (−). All rows carry the bill's
     * own number; `kind` says which (sale · void · return). Filters: `search`, `user_id` (who did
     * it: sold, voided or took the return), `type` (one kind). Returns [query, totals].
     */
    public function salesRegister(array $branchIds, string $from, string $to, array $filters = []): array
    {
        $search = trim((string) ($filters['search'] ?? ''));
        $start = $from.' 00:00:00';
        $end = date('Y-m-d', strtotime($to.' +1 day')).' 00:00:00';
        $type = $filters['type'] ?? null;
        $user = ! empty($filters['user_id']) ? (int) $filters['user_id'] : null;
        $common = fn ($q) => $q->join('products as p', 'p.id', '=', 'si.product_id')
            ->whereIn('s.branch_id', $branchIds)
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w
                ->where('s.number', 'like', "%{$search}%")
                ->orWhere('p.name', 'like', "%{$search}%")->orWhere('p.code', $search)
                ->orWhere('s.patient_name', 'like', "%{$search}%")
                ->orWhereIn('s.customer_id', DB::table('customers')->where('name', 'like', "%{$search}%")->select('id'))));
        $methods = '(SELECT GROUP_CONCAT(DISTINCT sp.method ORDER BY sp.method) FROM sale_payments sp WHERE sp.sale_id = s.id)';
        $cols = fn (string $kind, string $at, string $by) => [
            DB::raw("'{$kind}' as kind"), DB::raw("{$at} as at"), DB::raw("{$by} as by_user"), 's.id as sale_id', 's.number', 's.branch_id', 's.customer_id', 's.patient_name',
            'si.id as line_id', 'si.product_id', 'si.product_unit_id', 'si.unit_price', 'si.discount_percent',
        ];

        $sold = $common(DB::table('sale_items as si')->join('sales as s', 's.id', '=', 'si.sale_id'))
            ->where('s.created_at', '>=', $start)->where('s.created_at', '<', $end)
            ->when($user, fn ($q) => $q->where('s.user_id', $user))
            ->select([...$cols('sale', 's.created_at', 's.user_id'),
                DB::raw('si.quantity as quantity'), DB::raw('si.quantity * si.unit_price as gross'), DB::raw('si.discount_amount as discount_amount'),
                DB::raw('si.deal_discount as deal_discount'), DB::raw('si.bill_discount as bill_discount'), DB::raw('si.total as total'), DB::raw('si.cost as cost'),
                DB::raw("{$methods} as methods")]);
        $voided = $common(DB::table('sale_items as si')->join('sales as s', 's.id', '=', 'si.sale_id'))
            ->whereNotNull('s.voided_at')->where('s.voided_at', '>=', $start)->where('s.voided_at', '<', $end)
            ->when($user, fn ($q) => $q->where('s.voided_by', $user))
            ->select([...$cols('void', 's.voided_at', 's.voided_by'),
                DB::raw('-si.quantity as quantity'), DB::raw('-(si.quantity * si.unit_price) as gross'), DB::raw('-si.discount_amount as discount_amount'),
                DB::raw('-si.deal_discount as deal_discount'), DB::raw('-si.bill_discount as bill_discount'), DB::raw('-si.total as total'), DB::raw('-si.cost as cost'),
                DB::raw("{$methods} as methods")]);
        // A return takes back part of a line: its share of the line's packs, gross and cost.
        $share = 'ri.base_qty / NULLIF(si.base_qty, 0)';
        $returned = $common(DB::table('sale_return_items as ri')->join('sale_returns as r', 'r.id', '=', 'ri.sale_return_id')
            ->join('sale_items as si', 'si.id', '=', 'ri.sale_item_id')->join('sales as s', 's.id', '=', 'si.sale_id'))
            ->where('r.created_at', '>=', $start)->where('r.created_at', '<', $end)
            ->when($user, fn ($q) => $q->where('r.user_id', $user))
            ->select([...$cols('return', 'r.created_at', 'r.user_id'),
                DB::raw("-ROUND(si.quantity * {$share}, 2) as quantity"), DB::raw("-ROUND(si.quantity * si.unit_price * {$share}) as gross"),
                DB::raw("-(ROUND(si.quantity * si.unit_price * {$share}) - ri.amount) as discount_amount"), DB::raw('0 as deal_discount'), DB::raw('0 as bill_discount'),
                DB::raw('-CAST(ri.amount AS SIGNED) as total'), DB::raw("-ROUND(si.cost * {$share}) as cost"), DB::raw('r.refund_method as methods')]);

        $parts = collect(['sale' => $sold, 'void' => $voided, 'return' => $returned])->only($type ? [$type] : ['sale', 'void', 'return'])->values();
        $union = $parts->slice(1)->reduce(fn ($u, $q) => $u->unionAll($q), $parts->first());
        $x = fn () => DB::query()->fromSub($union, 'x');

        $t = $x()->selectRaw("COUNT(*) as lines_count, COUNT(DISTINCT CASE WHEN kind = 'sale' THEN sale_id END) as bills,
            COALESCE(SUM(gross), 0) as gross, COALESCE(SUM(discount_amount), 0) as discount, COALESCE(SUM(total), 0) as amount, COALESCE(SUM(cost), 0) as cost,
            COALESCE(SUM(CASE WHEN kind = 'sale' THEN total END), 0) as sales, COALESCE(SUM(CASE WHEN kind = 'void' THEN total END), 0) as voids,
            COALESCE(SUM(CASE WHEN kind = 'return' THEN total END), 0) as returns_amount,
            COUNT(DISTINCT CASE WHEN kind = 'void' THEN sale_id END) as void_bills,
            COUNT(DISTINCT CASE WHEN kind = 'return' THEN CONCAT(sale_id, '-', at) END) as return_count")->first();

        $query = $x()
            ->join('products as p', 'p.id', '=', 'x.product_id')
            ->join('product_units as u', 'u.id', '=', 'x.product_unit_id')
            ->join('branches as b', 'b.id', '=', 'x.branch_id')
            ->leftJoin('users as c', 'c.id', '=', 'x.by_user')
            ->leftJoin('customers as cu', 'cu.id', '=', 'x.customer_id')
            ->select(['x.*', 'b.code as branch', 'c.name as cashier', 'cu.name as customer', 'p.code', 'p.name', 'p.strength', 'u.name as unit'])
            ->orderByDesc('x.at')->orderByDesc('x.sale_id')->orderBy('x.line_id');

        return [$query, [
            'lines' => (int) $t->lines_count,
            'bills' => (int) $t->bills,
            'gross' => (int) $t->gross,
            'discount' => (int) $t->discount,
            'amount' => (int) $t->amount,
            'cost' => (int) $t->cost,
            'sales' => (int) $t->sales,
            'voids' => (int) $t->voids,
            'void_bills' => (int) $t->void_bills,
            'returns' => (int) $t->returns_amount,
            'return_count' => (int) $t->return_count,
        ]];
    }
}
