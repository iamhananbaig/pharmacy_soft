<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Http\Resources\ProductResource;
use App\Models\Batch;
use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\Product;
use App\Models\Setting;
use App\Models\StockMovement;
use App\Services\PricingService;
use App\Services\ProductFinder;
use App\Support\Activity;
use App\Support\Barcode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Stock in the active branch 🏬. Quantities are base units. Sellable = in batches that
 * haven't expired. Costs and values only for `stock:view-cost`.
 */
class StockController extends Controller
{
    /**
     * Stock per product, paginated by name. `?search&category_id&status=all|in_stock|low|out|expired`
     * (`low` / `out` only count products this branch carries: it has a min level or has had stock).
     */
    public function index(Request $request)
    {
        $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'category_id' => ['nullable', 'integer'],
            'status' => ['nullable', Rule::in(['all', 'in_stock', 'low', 'out', 'expired'])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);
        $branch = $this->branch($request);
        $search = trim((string) $request->input('search'));
        $canCost = $request->user()->can('stock:view-cost');

        $page = $this->stockQuery($branch)
            ->with(['units' => fn ($q) => $q->where('is_active', true), 'generic', 'manufacturer'])
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q
                ->where('products.name', 'like', "%{$search}%")->orWhere('products.code', $search)
                ->orWhereHas('generic', fn ($g) => $g->where('name', 'like', "%{$search}%"))))
            ->when($request->filled('category_id'), fn ($q) => $q->where('products.category_id', $request->category_id))
            ->when($request->input('status', 'all') !== 'all', fn ($q) => $this->filterStatus($q, $request->input('status')))
            ->orderBy('products.name')->orderBy('products.strength')
            ->paginate($request->integer('per_page', 50));

        return $page->through(fn (Product $p) => $this->stockRow($p, $canCost));
    }

    /** One product here: levels, batches (`?all=1` includes empty ones), and stock in the other branches. */
    public function show(Request $request, Product $product): array
    {
        $branch = $this->branch($request);
        $canCost = $request->user()->can('stock:view-cost');
        $row = $this->stockQuery($branch)->where('products.id', $product->id)->with(['units', 'generic', 'manufacturer', 'category'])->firstOrFail();
        $batches = Batch::where('branch_id', $branch->id)->where('product_id', $product->id)
            ->when(! $request->boolean('all'), fn ($q) => $q->where('qty_on_hand', '>', 0))
            ->orderByRaw('expiry_date IS NULL, expiry_date')->orderBy('id')->get();

        return [
            ...$this->stockRow($row, $canCost),
            'product' => (new ProductResource($row))->resolve(),
            'batches' => $batches->map(fn (Batch $b) => $this->batchRow($b, $canCost))->values(),
            'other_branches' => $this->otherBranches($branch, $product->id),
        ];
    }

    /** Stock ledger: every movement, newest first. `?product_id&batch_id&source&from&to` (YYYY-MM-DD). */
    public function movements(Request $request)
    {
        $request->validate([
            'product_id' => ['nullable', 'integer'],
            'batch_id' => ['nullable', 'integer'],
            'source' => ['nullable', 'string'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);
        $branch = $this->branch($request);
        $canCost = $request->user()->can('stock:view-cost');

        return StockMovement::with(['product:id,code,name,strength', 'batch:id,batch_no,expiry_date', 'user:id,name'])
            ->where('branch_id', $branch->id)
            ->when($request->filled('product_id'), fn ($q) => $q->where('product_id', $request->product_id))
            ->when($request->filled('batch_id'), fn ($q) => $q->where('batch_id', $request->batch_id))
            ->when($request->filled('source'), fn ($q) => $q->where('source', $request->source))
            ->when($request->filled('from'), fn ($q) => $q->where('created_at', '>=', $request->from))
            ->when($request->filled('to'), fn ($q) => $q->where('created_at', '<', date('Y-m-d', strtotime($request->to.' +1 day'))))
            ->orderByDesc('id')
            ->paginate($request->integer('per_page', 50))
            ->through(fn (StockMovement $m) => [
                'id' => $m->id,
                'created_at' => $m->created_at,
                'product' => ['id' => $m->product->id, 'code' => $m->product->code, 'name' => $m->product->displayName()],
                'batch' => ['id' => $m->batch->id, 'batch_no' => $m->batch->batch_no, 'expiry_date' => $m->batch->expiry_date?->toDateString()],
                'reserve_change' => $m->reserve_change, // of the change, in the back store (a move: −n = to the shelf)
                'source' => $m->source,
                'qty' => $m->qty,
                'balance_after' => $m->balance_after,
                'unit_cost' => $canCost ? (float) $m->unit_cost : null,
                'reference_type' => $m->reference_type,
                'reference_id' => $m->reference_id,
                'note' => $m->note,
                'user' => $m->user?->name,
            ]);
    }

    /**
     * Sets min / max levels (base units) and rack for many products at once:
     * `{ items: [{ product_id | code, min_stock?, max_stock?, rack? }], in_purchase_units? }` (code =
     * product code or barcode, for spreadsheet imports; `in_purchase_units` = the numbers are
     * purchase packs, e.g. boxes, and are converted to base units). → `{ changed, not_found: string[] }`
     */
    public function updateLevels(Request $request): array
    {
        $data = $request->validate([
            'in_purchase_units' => ['sometimes', 'boolean'],
            'items' => ['required', 'array', 'min:1', 'max:2000'],
            'items.*.product_id' => ['required_without:items.*.code', 'nullable', 'integer'],
            'items.*.code' => ['required_without:items.*.product_id', 'nullable', 'string', 'max:120'],
            'items.*.min_stock' => ['sometimes', 'integer', 'min:0', 'max:10000000'],
            'items.*.max_stock' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:10000000'],
            'items.*.rack' => ['sometimes', 'nullable', 'string', 'max:30'],
            'items.*.shelf_min' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:10000000'],
        ]);
        $items = $data['items'];
        $packs = (bool) ($data['in_purchase_units'] ?? false);
        $branch = $this->branch($request);
        $finder = app(ProductFinder::class);

        return DB::transaction(function () use ($items, $branch, $finder, $packs) {
            $changes = [];
            $notFound = [];
            foreach ($items as $item) {
                $product = isset($item['product_id']) ? Product::find($item['product_id']) : $finder->find($item['code'])['product'] ?? null;
                if (! $product) {
                    $notFound[] = (string) ($item['code'] ?? $item['product_id']);

                    continue;
                }
                $fields = array_intersect_key($item, array_flip(['min_stock', 'max_stock', 'rack', 'shelf_min']));
                if ($packs) {
                    $per = (int) ($product->units()->where('is_active', true)->where('is_purchase_unit', true)->value('multiplier') ?? 1);
                    foreach (['min_stock', 'max_stock', 'shelf_min'] as $k) {
                        if (isset($fields[$k])) {
                            $fields[$k] *= $per;
                        }
                    }
                }
                if (isset($fields['rack'])) {
                    $fields['rack'] = trim($fields['rack']) ?: null;
                }
                $level = BranchProduct::firstOrNew(['branch_id' => $branch->id, 'product_id' => $product->id]);
                $min = $fields['min_stock'] ?? $level->min_stock;
                $max = array_key_exists('max_stock', $fields) ? $fields['max_stock'] : $level->max_stock;
                if ($max !== null && $max > 0 && $max < $min) {
                    throw new BusinessRuleException("{$product->displayName()}: maximum is below minimum.");
                }
                $before = $level->exists ? $level->only(array_keys($fields)) : [];
                $level->fill($fields)->save();
                if ($diff = Activity::diff($before, $level->only(array_keys($fields)))) {
                    $changes["{$product->code} {$product->displayName()}"] = array_map(fn ($c) => "{$c['from']} → {$c['to']}", $diff);
                }
            }
            if ($changes) {
                Activity::log('stock.levels-changed', 'Changed stock levels of '.count($changes).' product(s)', null, array_slice($changes, 0, 300, true));
            }

            return ['changed' => count($changes), 'not_found' => $notFound];
        });
    }

    /**
     * Counts for the dashboard and the Stock page's tiles: `{ in_stock, value?, out_of_stock, low_stock,
     * expired: { batches, value? }, near_expiry: [{ days, batches, value? }] }` — windows from settings
     * (default 30/60/90); `value` = cost of the sellable (unexpired) stock.
     */
    public function alerts(Request $request): array
    {
        $branch = $this->branch($request);
        $canCost = $request->user()->can('stock:view-cost');
        $count = fn (string $status) => $this->filterStatus($this->stockQuery($branch), $status)->count();
        $batchStats = function (callable $scope) use ($branch, $canCost) {
            $q = Batch::where('branch_id', $branch->id)->where('qty_on_hand', '>', 0);
            $scope($q);
            $r = $q->selectRaw('COUNT(*) as n, COALESCE(SUM(qty_on_hand * unit_cost), 0) as v')->first();

            return array_filter(['batches' => (int) $r->n, 'value' => $canCost ? (int) round($r->v) : null], fn ($v) => $v !== null);
        };
        $today = today();

        $sellable = Batch::where('branch_id', $branch->id)->where('qty_on_hand', '>', 0)
            ->where(fn ($q) => $q->whereNull('expiry_date')->orWhere('expiry_date', '>=', $today->toDateString()))
            ->selectRaw('COALESCE(SUM(qty_on_hand * unit_cost), 0) as v')->value('v');

        return [
            'in_stock' => $count('in_stock'),
            ...($canCost ? ['value' => (int) round((float) $sellable)] : []),
            'out_of_stock' => $count('out'),
            'low_stock' => $count('low'),
            'expired' => $batchStats(fn ($q) => $q->expired()),
            'near_expiry' => collect($this->windows())->map(fn ($days) => [
                'days' => $days,
                ...$batchStats(fn ($q) => $q->whereBetween('expiry_date', [$today->toDateString(), $today->copy()->addDays($days)->toDateString()])),
            ])->values(),
        ];
    }

    /** Batches expiring within `?within=` days (default the largest window), plus expired ones unless `?expired=0`. Soonest first. */
    public function expiry(Request $request)
    {
        $request->validate([
            'within' => ['nullable', 'integer', 'min:0', 'max:730'],
            'expired' => ['nullable', 'boolean'],
            'search' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);
        $branch = $this->branch($request);
        $canCost = $request->user()->can('stock:view-cost');
        $until = today()->addDays($request->integer('within', max($this->windows())))->toDateString();
        $search = trim((string) $request->input('search'));

        $racks = BranchProduct::where('branch_id', $branch->id)->whereNotNull('rack')->pluck('rack', 'product_id');

        return Batch::with(['product.units' => fn ($q) => $q->where('is_active', true)])
            ->where('branch_id', $branch->id)->where('qty_on_hand', '>', 0)
            ->whereNotNull('expiry_date')->where('expiry_date', '<=', $until)
            ->when(! $request->boolean('expired', true), fn ($q) => $q->sellable())
            ->when($search !== '', fn ($q) => $q->whereHas('product', fn ($p) => $p->where('name', 'like', "%{$search}%")->orWhere('code', $search)))
            ->orderBy('expiry_date')->orderBy('id')
            ->paginate($request->integer('per_page', 50))
            ->through(fn (Batch $b) => [
                ...$this->batchRow($b, $canCost),
                'rack' => $racks[$b->product_id] ?? null,
                'product' => [
                    'id' => $b->product->id, 'code' => $b->product->code, 'name' => $b->product->displayName(),
                    'units' => $b->product->units->map(fn ($u) => ['name' => $u->name, 'multiplier' => $u->multiplier])->values(),
                ],
            ]);
    }

    /**
     * Price & stock check (`products:view`): `?code=` (barcode, GS1, product code) or `?product_id=`.
     * → product, scanned unit, GS1 data, scanned batch (sticker), this branch's price per unit, stock and batches
     * (expiry, qty — no costs), rack, and sellable stock in the other branches.
     */
    public function check(Request $request, ProductFinder $finder, PricingService $pricing): array
    {
        $data = $request->validate([
            'code' => ['required_without:product_id', 'nullable', 'string', 'max:120'],
            'product_id' => ['required_without:code', 'nullable', 'integer'],
        ]);
        $branch = $this->branch($request);
        if (! empty($data['product_id'])) {
            $found = ['product' => Product::findOrFail($data['product_id']), 'unit' => null, 'gs1' => null];
        } else {
            $found = $finder->find($data['code']) ?? abort(response()->json(['message' => 'No product with this barcode or code.', 'barcode' => Barcode::fromScan($data['code'])], 404));
        }
        $product = $found['product'];
        $row = $this->stockQuery($branch)->where('products.id', $product->id)->with(['units' => fn ($q) => $q->where('is_active', true), 'generic', 'manufacturer', 'category'])->firstOrFail();
        $prices = $pricing->resolveMany($row->units, $branch);
        $batches = Batch::where('branch_id', $branch->id)->where('product_id', $product->id)->where('qty_on_hand', '>', 0)
            ->orderByRaw('expiry_date IS NULL, expiry_date')->get();

        return [
            ...$this->stockRow($row, false),
            'product' => (new ProductResource($row))->resolve(),
            'product_unit_id' => $found['unit']?->id,
            'gs1' => $found['gs1'],
            'batch_id' => ($found['batch'] ?? null)?->branch_id === $branch->id ? $found['batch']->id : null,
            'prices' => $row->units->map(fn ($u) => ['product_unit_id' => $u->id, 'name' => $u->name, 'multiplier' => $u->multiplier, 'price' => $prices[$u->id]['price'] ?? null])->values(),
            'batches' => $batches->map(fn (Batch $b) => $this->batchRow($b, false))->values(),
            'other_branches' => $this->otherBranches($branch, $product->id),
        ];
    }

    /** Products with this branch's aggregate stock and levels as extra columns. */
    private function stockQuery(Branch $branch): Builder
    {
        $today = today()->toDateString();
        $agg = DB::table('batches')->where('branch_id', $branch->id)
            ->groupBy('product_id')
            ->select('product_id')
            ->selectRaw('SUM(CASE WHEN expiry_date IS NULL OR expiry_date >= ? THEN qty_on_hand ELSE 0 END) as sellable', [$today])
            ->selectRaw('SUM(CASE WHEN expiry_date IS NULL OR expiry_date >= ? THEN reserve_qty ELSE 0 END) as in_reserve', [$today])
            ->selectRaw('SUM(CASE WHEN expiry_date < ? THEN qty_on_hand ELSE 0 END) as expired', [$today])
            ->selectRaw('MIN(CASE WHEN qty_on_hand > 0 AND expiry_date >= ? THEN expiry_date END) as next_expiry', [$today])
            ->selectRaw('SUM(qty_on_hand * unit_cost) as value')
            ->selectRaw('COUNT(*) as batch_count');

        return Product::query()
            ->leftJoinSub($agg, 's', 's.product_id', '=', 'products.id')
            ->leftJoin('branch_products as bp', fn ($j) => $j->on('bp.product_id', '=', 'products.id')->where('bp.branch_id', $branch->id))
            ->where('products.is_active', true)
            ->select('products.*')
            ->selectRaw('COALESCE(s.sellable, 0) as sellable, COALESCE(s.in_reserve, 0) as in_reserve, COALESCE(s.expired, 0) as expired_qty, s.next_expiry, COALESCE(s.value, 0) as stock_value, COALESCE(s.batch_count, 0) as batch_count')
            ->selectRaw('COALESCE(bp.min_stock, 0) as min_stock, bp.max_stock, bp.rack, bp.shelf_min');
    }

    /** "Carried" = has a min level here or has had stock here. */
    private function filterStatus(Builder $q, string $status): Builder
    {
        $carried = fn ($q) => $q->where(fn ($q) => $q->where('bp.min_stock', '>', 0)->orWhere('s.batch_count', '>', 0));

        return match ($status) {
            'in_stock' => $q->where('s.sellable', '>', 0),
            'out' => $carried($q)->whereRaw('COALESCE(s.sellable, 0) = 0'),
            'low' => $q->where('bp.min_stock', '>', 0)->whereRaw('COALESCE(s.sellable, 0) > 0')->whereRaw('s.sellable <= bp.min_stock'),
            'expired' => $q->where('s.expired', '>', 0),
            default => $q,
        };
    }

    private function stockRow(Product $p, bool $canCost): array
    {
        $sellable = (int) $p->sellable;
        $min = (int) $p->min_stock;

        return [
            'product_id' => $p->id,
            'code' => $p->code,
            'name' => $p->displayName(),
            'generic' => $p->generic?->name,
            'manufacturer' => $p->manufacturer?->name,
            'units' => $p->units->where('is_active', true)->map(fn ($u) => ['id' => $u->id, 'name' => $u->name, 'multiplier' => $u->multiplier, 'is_purchase_unit' => $u->is_purchase_unit])->values(),
            'sellable' => $sellable,
            'in_reserve' => (int) $p->in_reserve, // of the sellable stock, how much is in the back store
            'expired_qty' => (int) $p->expired_qty,
            'next_expiry' => $p->next_expiry,
            'value' => $canCost ? (int) round((float) $p->stock_value) : null,
            'min_stock' => $min,
            'max_stock' => $p->max_stock !== null ? (int) $p->max_stock : null,
            'rack' => $p->rack,
            'shelf_min' => $p->shelf_min !== null ? (int) $p->shelf_min : null,
            'status' => $sellable === 0 ? ((int) $p->batch_count > 0 || $min > 0 ? 'out' : 'none') : ($min > 0 && $sellable <= $min ? 'low' : 'ok'),
        ];
    }

    private function batchRow(Batch $b, bool $canCost): array
    {
        $days = $b->expiry_date ? (int) today()->diffInDays($b->expiry_date, false) : null;

        return [
            'id' => $b->id,
            'product_id' => $b->product_id,
            'batch_no' => $b->batch_no,
            'expiry_date' => $b->expiry_date?->toDateString(),
            'days_left' => $days,
            'expired' => $b->isExpired(),
            'qty_on_hand' => $b->qty_on_hand,
            'reserve_qty' => $b->reserve_qty,
            'unit_cost' => $canCost ? (float) $b->unit_cost : null,
            'mrp' => $b->mrp !== null ? (float) $b->mrp : null,
            'value' => $canCost ? (int) round($b->qty_on_hand * (float) $b->unit_cost) : null,
        ];
    }

    /** @return list<array{id: int, code: string, name: string, sellable: int}> */
    private function otherBranches(Branch $branch, int $productId): array
    {
        $today = today()->toDateString();

        return DB::table('branches')
            ->leftJoin('batches', fn ($j) => $j->on('batches.branch_id', '=', 'branches.id')->where('batches.product_id', $productId)
                ->where(fn (QueryBuilder $q) => $q->whereNull('batches.expiry_date')->orWhere('batches.expiry_date', '>=', $today)))
            ->where('branches.id', '!=', $branch->id)->where('branches.is_active', true)
            ->groupBy('branches.id', 'branches.code', 'branches.name')
            ->orderBy('branches.code')
            ->select('branches.id', 'branches.code', 'branches.name')
            ->selectRaw('COALESCE(SUM(batches.qty_on_hand), 0) as sellable')
            ->get()
            ->map(fn ($r) => ['id' => $r->id, 'code' => $r->code, 'name' => $r->name, 'sellable' => (int) $r->sellable])
            ->all();
    }

    /** @return int[] near-expiry windows in days, from settings */
    private function windows(): array
    {
        $days = array_values(array_filter(array_map('intval', Setting::get('general')['near_expiry_days'] ?? []), fn ($d) => $d > 0));
        sort($days);

        return $days ?: [30, 60, 90];
    }

    private function branch(Request $request): Branch
    {
        return $request->attributes->get('branch');
    }
}
