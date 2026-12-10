<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Deal;
use App\Models\DealItem;
use Illuminate\Support\Collection;

/**
 * Applies the running deals to a priced bill. Lines come from SaleService::price (`unit`,
 * `quantity`, `unit_price`, `gross`); each unit of a line goes to at most one item deal, in
 * this order: bundles, buy X get Y, product discounts. A bill-total offer comes last, on what
 * is left after line discounts (the best one that applies).
 *
 * Buy X get Y and bundles count only the deal item's own pack ("buy 2 Bottles" ignores a Box
 * of 20); a % off covers every pack of the product, an amount off only the item's pack.
 */
class DealService
{
    /** @return Collection<int, Deal> */
    public function running(Branch $branch): Collection
    {
        return Deal::running($branch)->with('items.unit', 'items.product')->orderBy('id')->get();
    }

    /**
     * Item deals. → `{ discounts: [line index → paisa], applied: [deal id → { name, discount, lines: [index → paisa] }], hints: string[] }`
     *
     * @param  Collection<int, Deal>  $deals  from running()
     * @param  Collection<int, array>  $lines
     */
    public function items(Collection $deals, Collection $lines): array
    {
        $deals = $deals->where('type', '!=', 'bill_off');
        // Base units of each line still free for a deal, and price per base unit.
        $left = $lines->map(fn ($l) => $l['quantity'] * $l['unit']->multiplier)->all();
        $perBase = $lines->map(fn ($l) => $l['unit_price'] / $l['unit']->multiplier)->all();
        $products = $lines->map(fn ($l) => $l['unit']->product_id)->all();
        $unitIds = $lines->map(fn ($l) => $l['unit']->id)->all();
        $discounts = array_fill_keys(array_keys($left), 0);
        $applied = [];
        $hints = [];

        $add = function (Deal $deal, array $perLine) use (&$discounts, &$applied) {
            $perLine = array_filter(array_map(fn ($v) => (int) round($v), $perLine));
            if (! $perLine) {
                return;
            }
            foreach ($perLine as $i => $v) {
                $discounts[$i] += $v;
            }
            $applied[$deal->id] = ['name' => $deal->name, 'discount' => array_sum($perLine), 'lines' => $perLine];
        };
        // Lines of a product (of one pack of it, when `$unitId` is given), in bill order.
        $linesOf = fn (int $productId, ?int $unitId = null) => array_keys(array_filter($products,
            fn ($p, $i) => $p === $productId && ($unitId === null || $unitIds[$i] === $unitId), ARRAY_FILTER_USE_BOTH));

        foreach (['bundle', 'buy_get', 'product_off'] as $type) {
            foreach ($deals->where('type', $type) as $deal) {
                match ($type) {
                    'bundle' => $this->bundle($deal, $left, $perBase, $linesOf, $add, $hints),
                    'buy_get' => $this->buyGet($deal, $left, $perBase, $linesOf, $add, $hints),
                    'product_off' => $this->productOff($deal, $left, $perBase, $linesOf, $add),
                };
            }
        }

        return ['discounts' => $discounts, 'applied' => $applied, 'hints' => array_values(array_unique($hints))];
    }

    /**
     * The best bill-total offer for `$net` (paisa, after line discounts), spread over the lines
     * by their value. → `{ deal: ?Deal, discount, lines: [index → paisa], hint: ?string }`
     *
     * @param  array<int, int>  $lineNets  line index → net paisa
     */
    public function bill(Collection $deals, array $lineNets): array
    {
        $net = array_sum($lineNets);
        $best = null;
        $bestOff = 0;
        $hint = null;
        foreach ($deals->where('type', 'bill_off') as $deal) {
            $min = (int) $deal->min_total;
            if ($net < $min) {
                // Close to it (within a fifth): worth telling the customer.
                if ($net >= $min * 0.8 && ($hint === null || $min < $hint[0])) {
                    $hint = [$min, 'Rs '.number_format(($min - $net) / 100, 0)." more for “{$deal->name}” ({$deal->describe()})."];
                }

                continue;
            }
            $off = $deal->percent ? (int) round($net * $deal->percent / 100) : min((int) $deal->amount, $net);
            if ($off > $bestOff) {
                [$best, $bestOff] = [$deal, $off];
            }
        }
        $lines = [];
        if ($best && $net > 0) {
            $given = 0;
            $keys = array_keys(array_filter($lineNets, fn ($v) => $v > 0));
            foreach ($keys as $n => $i) {
                $share = $n === count($keys) - 1 ? $bestOff - $given : (int) floor($bestOff * $lineNets[$i] / $net);
                $lines[$i] = $share;
                $given += $share;
            }
        }

        return ['deal' => $best, 'discount' => $best ? $bestOff : 0, 'lines' => $lines, 'hint' => $hint[1] ?? null];
    }

    /** Sets of every item together for a fixed price. */
    private function bundle(Deal $deal, array &$left, array $perBase, \Closure $linesOf, \Closure $add, array &$hints): void
    {
        if ($deal->items->isEmpty() || $deal->amount === null) {
            return;
        }
        $sets = PHP_INT_MAX;
        $partly = false;
        foreach ($deal->items as $item) {
            $have = intdiv(array_sum(array_map(fn ($i) => $left[$i], $linesOf($item->product_id, $item->product_unit_id))), $item->unit->multiplier);
            $sets = min($sets, intdiv($have, max(1, $item->quantity)));
            $partly = $partly || $have > 0;
        }
        if ($sets === 0 || $sets === PHP_INT_MAX) {
            if ($partly) {
                $missing = $deal->items->map(function (DealItem $item) use ($left, $linesOf) {
                    $short = $item->quantity - intdiv(array_sum(array_map(fn ($i) => $left[$i], $linesOf($item->product_id, $item->product_unit_id))), $item->unit->multiplier);

                    return $short > 0 ? "{$short} {$item->unit->name} {$item->product->displayName()}" : null;
                })->filter()->join(', ');
                $hints[] = "Add {$missing} for “{$deal->name}” ({$deal->describe()}).";
            }

            return;
        }
        $value = [];
        foreach ($deal->items as $item) {
            $need = $sets * $item->quantity * $item->unit->multiplier;
            foreach ($linesOf($item->product_id, $item->product_unit_id) as $i) {
                $n = min($left[$i], $need);
                if ($n <= 0) {
                    continue;
                }
                $left[$i] -= $n;
                $need -= $n;
                $value[$i] = ($value[$i] ?? 0) + $n * $perBase[$i];
            }
        }
        $total = array_sum($value);
        $off = $total - $sets * $deal->amount;
        if ($off <= 0) {
            return;
        }
        $add($deal, array_map(fn ($v) => $off * $v / $total, $value));
    }

    /** Buy X get Y: the cheapest units of the group go free. */
    private function buyGet(Deal $deal, array &$left, array $perBase, \Closure $linesOf, \Closure $add, array &$hints): void
    {
        $buy = max(1, (int) $deal->buy_qty);
        $get = max(1, (int) $deal->get_qty);
        // Units in the deal's packs: [line index, base units per pack, price per pack] each.
        $units = function (string $role) use ($deal, $left, $perBase, $linesOf) {
            $out = [];
            foreach ($deal->items->where('role', $role) as $item) {
                $m = $item->unit->multiplier;
                foreach ($linesOf($item->product_id, $item->product_unit_id) as $i) {
                    for ($k = intdiv($left[$i], $m); $k > 0; $k--) {
                        $out[] = [$i, $m, $perBase[$i] * $m];
                    }
                }
            }

            return $out;
        };
        $buyUnits = $units('buy');
        $free = [];
        if ($deal->items->where('role', 'get')->isEmpty()) {
            $n = count($buyUnits);
            $groups = intdiv($n, $buy + $get);
            if ($n % ($buy + $get) >= $buy) {
                $name = $deal->items->first()?->product->displayName();
                $hints[] = 'Add '.($buy + $get - $n % ($buy + $get))." more {$name} — free with “{$deal->name}” ({$deal->describe()}).";
            }
            if ($groups === 0) {
                return;
            }
            usort($buyUnits, fn ($a, $b) => $a[2] <=> $b[2]);
            $free = array_slice($buyUnits, 0, $groups * $get);
            $paid = array_slice(array_reverse($buyUnits), 0, $groups * $buy);
        } else {
            $times = intdiv(count($buyUnits), $buy);
            if ($times === 0) {
                return;
            }
            $getUnits = $units('get');
            usort($getUnits, fn ($a, $b) => $a[2] <=> $b[2]);
            $free = array_slice($getUnits, 0, $times * $get);
            if (count($free) < $times * $get) {
                $names = $deal->items->where('role', 'get')->map(fn (DealItem $i) => $i->product->displayName())->join(' / ');
                $hints[] = 'Customer may take '.($times * $get - count($free))." {$names} free (“{$deal->name}”).";
            }
            if (! $free) {
                return;
            }
            usort($buyUnits, fn ($a, $b) => $b[2] <=> $a[2]);
            $paid = array_slice($buyUnits, 0, (int) ceil(count($free) / $get) * $buy);
        }
        $off = [];
        foreach ($free as [$i, $m, $price]) {
            $left[$i] -= $m;
            $off[$i] = ($off[$i] ?? 0) + $price;
        }
        foreach ($paid as [$i, $m]) {
            $left[$i] = max(0, $left[$i] - $m);
        }
        $add($deal, $off);
    }

    /** % off, or an amount off each pack, of the listed products (what no other deal took). */
    private function productOff(Deal $deal, array &$left, array $perBase, \Closure $linesOf, \Closure $add): void
    {
        $off = [];
        foreach ($deal->items as $item) {
            foreach ($linesOf($item->product_id, $deal->percent ? null : $item->product_unit_id) as $i) {
                if ($left[$i] <= 0) {
                    continue;
                }
                $value = $left[$i] * $perBase[$i];
                if ($deal->percent) {
                    $off[$i] = $value * $deal->percent / 100;
                    $left[$i] = 0;
                } elseif ($deal->amount) {
                    $packs = intdiv($left[$i], $item->unit->multiplier);
                    if ($packs === 0) {
                        continue;
                    }
                    $off[$i] = min($value, $packs * $deal->amount);
                    $left[$i] -= $packs * $item->unit->multiplier;
                }
            }
        }
        $add($deal, $off);
    }
}
