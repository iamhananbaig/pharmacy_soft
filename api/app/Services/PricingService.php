<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\PriceList;
use App\Models\PriceListItem;
use App\Models\ProductUnit;
use Illuminate\Support\Collection;

/**
 * Selling price of a product unit, in paisa.
 *
 * Lists are tried in order — customer's list → branch's override list → main list — and
 * the first list that prices the product wins:
 *   1. the unit's own price in that list, else
 *   2. a price derived from another unit of the same product in that list
 *      (base-unit price × multiplier, else the smallest priced pack pro rata).
 * A non-main list with `discount_percent` that doesn't price the product passes the
 * price found further down, less its discount (the first such discount applies).
 */
class PricingService
{
    /**
     * @return array{price: int, price_list_id: int, source: string, derived: bool, discount_percent: ?float}|null
     */
    public function resolve(ProductUnit $unit, ?Branch $branch = null, ?PriceList $customerList = null): ?array
    {
        return $this->resolveMany(collect([$unit]), $branch, $customerList)[$unit->id] ?? null;
    }

    /**
     * @param  Collection<int, ProductUnit>  $units
     * @return array<int, array{price: int, price_list_id: int, source: string, derived: bool, discount_percent: ?float}|null> keyed by unit id
     */
    public function resolveMany(Collection $units, ?Branch $branch = null, ?PriceList $customerList = null): array
    {
        $chain = $this->chain($branch, $customerList);
        $productIds = $units->pluck('product_id')->unique();

        // Every active unit of these products, and every price they have in the chain's lists.
        $siblings = ProductUnit::whereIn('product_id', $productIds)->where('is_active', true)->get()->groupBy('product_id');
        $prices = PriceListItem::whereIn('price_list_id', array_column($chain, 'id'))
            ->whereIn('product_unit_id', $siblings->flatten()->pluck('id'))
            ->get(['price_list_id', 'product_unit_id', 'price'])
            ->groupBy('price_list_id')
            ->map(fn ($items) => $items->pluck('price', 'product_unit_id'));

        $result = [];
        foreach ($units as $unit) {
            $result[$unit->id] = $this->resolveOne($unit, $siblings->get($unit->product_id, collect()), $prices, $chain);
        }

        return $result;
    }

    /** @return list<array{id: int, source: string, discount: ?float}> */
    private function chain(?Branch $branch, ?PriceList $customerList): array
    {
        $chain = [];
        if ($customerList && $customerList->is_active && ! $customerList->is_main) {
            $chain[] = ['id' => $customerList->id, 'source' => 'customer', 'discount' => $this->discount($customerList)];
        }
        $branchList = $branch?->priceList;
        if ($branchList && $branchList->is_active && ! $branchList->is_main && $branchList->id !== $customerList?->id) {
            $chain[] = ['id' => $branchList->id, 'source' => 'branch', 'discount' => $this->discount($branchList)];
        }
        $chain[] = ['id' => PriceList::main()->id, 'source' => 'main', 'discount' => null];

        return $chain;
    }

    private function discount(PriceList $list): ?float
    {
        return $list->discount_percent !== null && (float) $list->discount_percent > 0 ? (float) $list->discount_percent : null;
    }

    private function resolveOne(ProductUnit $unit, Collection $siblings, Collection $prices, array $chain): ?array
    {
        $discount = null;
        foreach ($chain as $list) {
            $listPrices = $prices->get($list['id'], collect());
            $found = $this->priceIn($unit, $siblings, $listPrices);
            if ($found !== null) {
                [$price, $derived] = $found;
                if ($discount !== null) {
                    $price = (int) round($price * (100 - $discount) / 100);
                }

                return [
                    'price' => $price,
                    'price_list_id' => $list['id'],
                    'source' => $list['source'],
                    'derived' => $derived,
                    'discount_percent' => $discount,
                ];
            }
            $discount ??= $list['discount'];
        }

        return null;
    }

    /** @return array{0: int, 1: bool}|null [price, derived] */
    private function priceIn(ProductUnit $unit, Collection $siblings, Collection $listPrices): ?array
    {
        if ($listPrices->has($unit->id)) {
            return [(int) $listPrices->get($unit->id), false];
        }
        $priced = $siblings->filter(fn ($s) => $listPrices->has($s->id))->sortBy('multiplier');
        if ($priced->isEmpty()) {
            return null;
        }
        $from = $priced->first(); // the base unit if priced, else the smallest priced pack

        return [(int) round($listPrices->get($from->id) * $unit->multiplier / $from->multiplier), true];
    }
}
