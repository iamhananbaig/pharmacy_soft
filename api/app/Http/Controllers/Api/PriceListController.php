<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Http\Resources\PriceListResource;
use App\Models\PriceList;
use App\Models\PriceListItem;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Services\PricingService;
use App\Support\Activity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class PriceListController extends Controller
{
    /** Audit entries list at most this many individual price changes. */
    private const LOGGED_CHANGES = 300;

    /** Main list first, then overrides by name; with item counts and the branches using each. */
    public function index()
    {
        return PriceListResource::collection(
            PriceList::withCount('items')->with('branches')->orderByDesc('is_main')->orderBy('name')->get()
        );
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->rules());
        $list = PriceList::create([...$data, 'name' => trim($data['name'])]);
        Activity::log('price-list.created', "Added price list {$list->name}", $list);

        return (new PriceListResource($list->loadCount('items')->load('branches')))->response()->setStatusCode(201);
    }

    public function update(Request $request, PriceList $priceList): PriceListResource
    {
        $data = $request->validate($this->rules($priceList));
        if ($priceList->is_main && (($data['is_active'] ?? true) === false || ($data['discount_percent'] ?? null) !== null)) {
            throw new BusinessRuleException('The main price list is always active and has no discount.');
        }
        $before = $priceList->only(array_keys($data));
        $priceList->update($data);
        if ($changes = Activity::diff($before, $priceList->only(array_keys($data)))) {
            Activity::log('price-list.updated', "Updated price list {$priceList->name}", $priceList, $changes);
        }

        return new PriceListResource($priceList->loadCount('items')->load('branches'));
    }

    /**
     * The list's prices, one row per sellable product unit, paginated by product name.
     * `?search&filter=all|priced|missing` — default `all` for the main list (to spot missing
     * prices), `priced` for overrides. Rows: `{ product_unit_id, product_id, code, name,
     * strength, unit_name, multiplier, price, main_price, updated_at }` (prices in paisa).
     */
    public function items(Request $request, PriceList $priceList)
    {
        $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'filter' => ['nullable', Rule::in(['all', 'priced', 'missing'])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
            'group' => ['nullable', Rule::in(['product'])],
        ]);
        $filter = $request->input('filter', $priceList->is_main ? 'all' : 'priced');
        $search = trim((string) $request->input('search'));
        $mainId = PriceList::main()->id;
        if ($request->input('group') === 'product') {
            return $this->itemsByProduct($request, $priceList, $mainId, $filter, $search);
        }

        return ProductUnit::query()
            ->join('products', 'products.id', '=', 'product_units.product_id')
            ->leftJoin('price_list_items as pli', fn ($j) => $j->on('pli.product_unit_id', '=', 'product_units.id')->where('pli.price_list_id', $priceList->id))
            ->leftJoin('price_list_items as main', fn ($j) => $j->on('main.product_unit_id', '=', 'product_units.id')->where('main.price_list_id', $mainId))
            ->where('product_units.is_active', true)
            ->where('product_units.is_sale_unit', true)
            ->where('products.is_active', true)
            ->when($filter === 'priced', fn ($q) => $q->whereNotNull('pli.id'))
            ->when($filter === 'missing', fn ($q) => $q->whereNull('pli.id'))
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q
                ->where('products.name', 'like', "%{$search}%")->orWhere('products.code', $search)))
            ->orderBy('products.name')->orderBy('products.strength')->orderBy('product_units.multiplier')
            ->select([
                'product_units.id as product_unit_id', 'products.id as product_id', 'products.code',
                'products.name', 'products.strength', 'product_units.name as unit_name',
                'product_units.multiplier', 'pli.price', 'main.price as main_price', 'pli.updated_at',
            ])
            ->paginate($request->integer('per_page', 50))
            ->through(fn ($r) => [
                'product_unit_id' => $r->product_unit_id,
                'product_id' => $r->product_id,
                'code' => $r->code,
                'name' => $r->name,
                'strength' => $r->strength,
                'unit_name' => $r->unit_name,
                'multiplier' => (int) $r->multiplier,
                'price' => $r->price !== null ? (int) $r->price : null,
                'main_price' => $r->main_price !== null ? (int) $r->main_price : null,
                'updated_at' => $r->updated_at,
            ]);
    }

    /**
     * `?group=product`: one row per product with its packs side by side (paginated by product).
     * `filter` priced / missing = products with / without any price in this list.
     * Rows: `{ product_id, code, name, strength, units: [{ product_unit_id, unit_name, multiplier, price, main_price }] }`.
     */
    private function itemsByProduct(Request $request, PriceList $priceList, int $mainId, string $filter, string $search)
    {
        $priced = fn ($q) => $q->select('product_units.product_id')->from('product_units')
            ->join('price_list_items', 'price_list_items.product_unit_id', '=', 'product_units.id')
            ->where('price_list_items.price_list_id', $priceList->id);

        $page = Product::query()
            ->where('is_active', true)
            ->whereHas('units', fn ($q) => $q->where('is_active', true)->where('is_sale_unit', true))
            ->when($filter === 'priced', fn ($q) => $q->whereIn('id', $priced))
            ->when($filter === 'missing', fn ($q) => $q->whereNotIn('id', $priced))
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->where('name', 'like', "%{$search}%")->orWhere('code', $search)))
            ->orderBy('name')->orderBy('strength')
            ->paginate($request->integer('per_page', 50), ['id', 'code', 'name', 'strength']);

        $units = ProductUnit::whereIn('product_id', $page->pluck('id'))->where('is_active', true)->where('is_sale_unit', true)
            ->orderBy('multiplier')->get(['id', 'product_id', 'name', 'multiplier'])->groupBy('product_id');
        $unitIds = $units->flatten()->pluck('id');
        $prices = PriceListItem::where('price_list_id', $priceList->id)->whereIn('product_unit_id', $unitIds)->pluck('price', 'product_unit_id');
        $main = PriceListItem::where('price_list_id', $mainId)->whereIn('product_unit_id', $unitIds)->pluck('price', 'product_unit_id');

        return $page->through(fn (Product $p) => [
            'product_id' => $p->id,
            'code' => $p->code,
            'name' => $p->name,
            'strength' => $p->strength,
            'units' => ($units[$p->id] ?? collect())->map(fn (ProductUnit $u) => [
                'product_unit_id' => $u->id,
                'unit_name' => $u->name,
                'multiplier' => (int) $u->multiplier,
                'price' => isset($prices[$u->id]) ? (int) $prices[$u->id] : null,
                'main_price' => isset($main[$u->id]) ? (int) $main[$u->id] : null,
            ])->values(),
        ]);
    }

    /**
     * Sets or removes prices: `{ items: [{ product_unit_id, price: paisa | null }] }`, up to
     * 2000 per request. `null` removes the unit from the list. → `{ changed }`
     */
    public function updateItems(Request $request, PriceList $priceList): array
    {
        $items = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:2000'],
            'items.*.product_unit_id' => ['required', 'integer', 'distinct'],
            'items.*.price' => ['present', 'nullable', 'integer', 'min:0', 'max:100000000000'],
        ])['items'];

        $units = ProductUnit::with('product')->whereIn('id', array_column($items, 'product_unit_id'))->get()->keyBy('id');
        if ($units->count() !== count($items)) {
            throw new BusinessRuleException('Some products no longer exist — reload and try again.');
        }

        $changed = DB::transaction(function () use ($items, $units, $priceList, $request) {
            $current = PriceListItem::where('price_list_id', $priceList->id)
                ->whereIn('product_unit_id', $units->keys())->lockForUpdate()->get()->keyBy('product_unit_id');
            $changes = [];
            foreach ($items as $item) {
                $unitId = $item['product_unit_id'];
                $from = $current->get($unitId)?->price;
                $to = $item['price'];
                if ($from === $to) {
                    continue;
                }
                if ($to === null) {
                    $current->get($unitId)->delete();
                } else {
                    PriceListItem::updateOrCreate(
                        ['price_list_id' => $priceList->id, 'product_unit_id' => $unitId],
                        ['price' => $to, 'updated_by' => $request->user()->id],
                    );
                }
                $unit = $units->get($unitId);
                $changes["{$unit->product->code} {$unit->product->displayName()} ({$unit->name})"] = ['from' => $from, 'to' => $to];
            }
            if ($changes) {
                $count = count($changes);
                $logged = array_slice($changes, 0, self::LOGGED_CHANGES, true);
                Activity::log('price-list.prices-changed', "Changed {$count} price(s) in {$priceList->name}"
                    .($count > self::LOGGED_CHANGES ? ' (first '.self::LOGGED_CHANGES.' listed)' : ''), $priceList, $logged);
                $priceList->touch();
            }

            return count($changes);
        });

        return ['changed' => $changed];
    }

    /**
     * Selling price at the active branch 🏬 — `?product_unit_ids[]=&price_list_id=` (a
     * customer's list, optional). → `[{ product_unit_id, price, price_list_id, source:
     * customer|branch|main, derived, discount_percent }]`; `price` null if not priced anywhere.
     */
    public function resolve(Request $request, PricingService $pricing): array
    {
        $data = $request->validate([
            'product_unit_ids' => ['required', 'array', 'min:1', 'max:200'],
            'product_unit_ids.*' => ['integer'],
            'price_list_id' => ['nullable', 'integer', 'exists:price_lists,id'],
        ]);
        $units = ProductUnit::whereIn('id', $data['product_unit_ids'])->get();
        $customerList = isset($data['price_list_id']) ? PriceList::find($data['price_list_id']) : null;
        $resolved = $pricing->resolveMany($units, $request->attributes->get('branch'), $customerList);

        return $units->map(fn ($u) => [
            'product_unit_id' => $u->id,
            ...($resolved[$u->id] ?? ['price' => null, 'price_list_id' => null, 'source' => null, 'derived' => false, 'discount_percent' => null]),
        ])->values()->all();
    }

    private function rules(?PriceList $list = null): array
    {
        return [
            'name' => [$list ? 'sometimes' : 'required', 'string', 'min:2', 'max:100', Rule::unique('price_lists', 'name')->ignore($list?->id)],
            'discount_percent' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
