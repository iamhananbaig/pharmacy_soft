<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Batch;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Deal;
use App\Models\Product;
use App\Models\ProductBarcode;
use App\Services\PricingService;
use App\Services\ProductFinder;
use App\Support\Barcode;
use App\Support\CatalogText;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What the till needs to find products fast, in the active branch 🏬 (`sales:create`):
 * lean rows with this branch's (or the customer's) price per pack and the sellable stock.
 */
class PosController extends Controller
{
    public function __construct(private readonly PricingService $pricing) {}

    /** `?q=` name, generic, code or barcode; `?customer_id` for corporate prices. Up to 20 rows, in stock first. */
    public function search(Request $request): array
    {
        $data = $request->validate(['q' => ['required', 'string', 'min:2', 'max:100'], 'customer_id' => ['nullable', 'integer']]);
        $q = trim($data['q']);
        $branch = $this->branch($request);
        $products = Product::with(['units' => fn ($u) => $u->where('is_active', true), 'generic', 'manufacturer'])
            ->where('is_active', true)
            ->where(fn ($w) => $w
                // Every word somewhere in the name / match key (any order; "yumz" finds "Yum-Z"), or the generic.
                ->where(function ($all) use ($q) {
                    foreach (CatalogText::searchWords($q) as $word) {
                        $all->where(fn ($one) => $one->where('name', 'like', "%{$word['text']}%")
                            ->orWhere('match_key', 'like', "%{$word['key']}%"));
                    }
                })
                ->orWhere('code', $q)
                ->orWhereHas('generic', fn ($g) => $g->where('name', 'like', "%{$q}%"))
                ->orWhereHas('manufacturer', fn ($m) => $m->where('name', 'like', "{$q}%"))
                ->orWhereIn('id', ProductBarcode::whereIn('barcode', Barcode::candidates($q))->select('product_id')))
            ->orderBy('name')->orderBy('strength')->limit(60)->get();

        $rows = $this->rows($products, $branch, $this->customer($request), $request->user()->can('stock:view-cost'));

        return [
            'items' => $rows->sortByDesc(fn ($r) => $r['sellable'] > 0)->take(20)->values(),
            'deals' => $this->deals($q, $branch, $request),
        ];
    }

    /**
     * Running deals here whose name — or one of whose products — matches, as packages the till
     * can add in one go: `[{ id, name, summary, type, auto_apply, lines: [{ product (row), product_unit_id, quantity }] }]`.
     */
    private function deals(string $q, Branch $branch, Request $request): array
    {
        $words = CatalogText::searchWords($q);
        $deals = Deal::running($branch)->with('items.unit', 'items.product')
            ->where(fn ($w) => $w
                ->where(function ($all) use ($words) {
                    foreach ($words as $word) {
                        $all->where('name', 'like', "%{$word['text']}%");
                    }
                })
                ->orWhereHas('items.product', function ($p) use ($words) {
                    foreach ($words as $word) {
                        $p->where(fn ($one) => $one->where('name', 'like', "%{$word['text']}%")->orWhere('match_key', 'like', "%{$word['key']}%"));
                    }
                }))
            ->orderBy('name')->limit(10)->get();
        if ($deals->isEmpty()) {
            return [];
        }
        $products = Product::with(['units' => fn ($u) => $u->where('is_active', true), 'generic', 'manufacturer'])
            ->whereIn('id', $deals->flatMap(fn ($d) => $d->items->pluck('product_id'))->unique())->get();
        $rows = $this->rows($products, $branch, $this->customer($request), $request->user()->can('stock:view-cost'))->keyBy('product_id');

        return $deals->map(fn (Deal $d) => [
            'id' => $d->id,
            'name' => $d->name,
            'summary' => $d->describe(),
            'type' => $d->type,
            'auto_apply' => $d->auto_apply,
            'lines' => collect($d->packageLines())->filter(fn ($l) => isset($rows[$l[0]->product_id]))
                ->map(fn ($l) => ['product' => $rows[$l[0]->product_id], 'product_unit_id' => $l[0]->product_unit_id, 'quantity' => $l[1]])->values(),
        ])->values()->all();
    }

    /**
     * A scan: `?code=` barcode / GS1 / product code (`?customer_id`). → the row + `product_unit_id`
     * (the pack scanned), `gs1`, and `batch` when the 2D code names a batch held here. 404 unknown.
     * A batch sticker gives its `batch` too; `sticker: { batch_id, batch_no, expiry_date, problem }`
     * says what was scanned, with `problem` = `other_branch` or `none_left` (the system sold that
     * batch out already — another batch went in its place) when the till can't sell from it.
     */
    public function lookup(Request $request, ProductFinder $finder): array
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:120'], 'customer_id' => ['nullable', 'integer']]);
        $branch = $this->branch($request);
        $found = $finder->find($data['code']) ?? abort(response()->json(['message' => 'No product with this barcode or code.'], 404));
        $product = $found['product']->load(['units' => fn ($u) => $u->where('is_active', true), 'generic', 'manufacturer']);
        $row = $this->rows(collect([$product]), $branch, $this->customer($request), $request->user()->can('stock:view-cost'))->first();

        $batch = null;
        if ($found['gs1']['batch_no'] ?? null) {
            $b = Batch::where('branch_id', $branch->id)->where('product_id', $product->id)->where('batch_no', $found['gs1']['batch_no'])
                ->when($found['gs1']['expiry_date'], fn ($q, $e) => $q->whereDate('expiry_date', $e))->first();
            $batch = $b ? ['id' => $b->id, 'batch_no' => $b->batch_no, 'expiry_date' => $b->expiry_date?->toDateString(), 'qty_on_hand' => $b->qty_on_hand, 'expired' => $b->isExpired()] : null;
        }

        $sticker = null;
        if ($b = $found['batch']) {
            $problem = $b->branch_id !== $branch->id ? 'other_branch' : ($b->qty_on_hand <= 0 && ! $b->isExpired() ? 'none_left' : null);
            $sticker = ['batch_id' => $b->id, 'batch_no' => $b->batch_no, 'expiry_date' => $b->expiry_date?->toDateString(), 'problem' => $problem];
            if (! $problem) {
                $batch = ['id' => $b->id, 'batch_no' => $b->batch_no, 'expiry_date' => $b->expiry_date?->toDateString(), 'qty_on_hand' => $b->qty_on_hand, 'expired' => $b->isExpired()];
            }
        }

        return [...$row, 'product_unit_id' => $found['unit']?->id, 'gs1' => $found['gs1'], 'batch' => $batch, 'sticker' => $sticker];
    }

    /** @return Collection<int, array> */
    private function rows(Collection $products, Branch $branch, ?Customer $customer, bool $canCost): Collection
    {
        if ($products->isEmpty()) {
            return collect();
        }
        $today = today()->toDateString();
        $stock = DB::table('batches')->where('branch_id', $branch->id)->whereIn('product_id', $products->pluck('id'))
            ->where('qty_on_hand', '>', 0)->where(fn ($q) => $q->whereNull('expiry_date')->orWhere('expiry_date', '>=', $today))
            ->groupBy('product_id')->select('product_id')
            ->selectRaw('SUM(qty_on_hand) as sellable, SUM(reserve_qty) as in_reserve, MIN(expiry_date) as next_expiry, SUM(qty_on_hand * unit_cost) / SUM(qty_on_hand) as avg_cost')
            ->get()->keyBy('product_id');
        $racks = DB::table('branch_products')->where('branch_id', $branch->id)->whereIn('product_id', $products->pluck('id'))->pluck('rack', 'product_id');
        $prices = $this->pricing->resolveMany($products->flatMap->units, $branch, $customer?->priceList);

        return $products->map(fn (Product $p) => [
            'product_id' => $p->id,
            'code' => $p->code,
            'name' => $p->displayName(),
            'generic' => $p->generic?->name,
            'manufacturer' => $p->manufacturer?->name,
            'is_prescription' => $p->is_prescription,
            'allow_loose_sale' => $p->allow_loose_sale,
            'is_discountable' => $p->is_discountable,
            'rack' => $racks[$p->id] ?? null,
            'sellable' => (int) ($stock[$p->id]->sellable ?? 0),
            'in_reserve' => (int) ($stock[$p->id]->in_reserve ?? 0), // of it, in the back store
            'next_expiry' => $stock[$p->id]->next_expiry ?? null,
            'cost' => $canCost && isset($stock[$p->id]) ? round((float) $stock[$p->id]->avg_cost, 4) : null,
            'units' => $p->units->sortBy('multiplier')->map(fn ($u) => [
                'id' => $u->id, 'name' => $u->name, 'multiplier' => $u->multiplier, 'is_sale_unit' => $u->is_sale_unit,
                'price' => $prices[$u->id]['price'] ?? null,
            ])->values(),
        ]);
    }

    private function customer(Request $request): ?Customer
    {
        return $request->filled('customer_id') ? Customer::with('priceList')->find($request->integer('customer_id')) : null;
    }

    private function branch(Request $request): Branch
    {
        return $request->attributes->get('branch');
    }
}
