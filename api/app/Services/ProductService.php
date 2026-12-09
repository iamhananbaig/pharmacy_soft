<?php

namespace App\Services;

use App\Exceptions\BusinessRuleException;
use App\Models\Product;
use App\Models\ProductBarcode;
use App\Models\ProductUnit;
use App\Support\Activity;
use App\Support\Barcode;
use App\Support\Sequence;
use Illuminate\Support\Facades\DB;

/**
 * Creates and updates products together with their pack units and barcodes.
 *
 * Units are matched by id, or else by multiplier (the unique key per product); units left
 * out of an update are deactivated, never deleted, because prices (and from Phase 2
 * stock) point at them. Barcodes are replaced by what is sent.
 */
class ProductService
{
    /**
     * @param  array  $data  product fields + `units: [{id?, name, multiplier, is_purchase_unit?, is_sale_unit?, barcodes?: string[]}]`
     */
    public function save(?Product $product, array $data, bool $log = true): Product
    {
        $units = $data['units'] ?? null;
        unset($data['units']);
        if ($units !== null) {
            $units = $this->normaliseUnits($units);
        }

        return DB::transaction(function () use ($product, $data, $units, $log) {
            $creating = $product === null;
            $product ??= new Product;
            $before = $creating ? [] : $product->only(array_keys($data));
            $unitsBefore = $creating ? null : $this->unitsSummary($product);

            $product->fill($data);
            if (blank($product->code)) {
                $product->code = 'P'.str_pad((string) Sequence::next('product_code'), 5, '0', STR_PAD_LEFT);
            }
            $product->save();

            if ($units !== null) {
                $this->syncUnits($product, $units);
            }

            if (! $log) {
                return $product;
            }
            if ($creating) {
                Activity::log('product.created', "Added product {$product->code} — {$product->displayName()}", $product);
            } else {
                $changes = Activity::diff($before, $product->only(array_keys($data)));
                $unitsAfter = $this->unitsSummary($product);
                if ($unitsBefore !== $unitsAfter) {
                    $changes['units'] = ['from' => $unitsBefore, 'to' => $unitsAfter];
                }
                if ($changes) {
                    Activity::log('product.updated', "Updated product {$product->code} — {$product->displayName()}", $product, $changes);
                }
            }

            return $product;
        });
    }

    /** Validates the unit set as a whole (single field rules are the controller's job). */
    private function normaliseUnits(array $units): array
    {
        $multipliers = array_map(fn ($u) => (int) $u['multiplier'], $units);
        if (! in_array(1, $multipliers, true)) {
            throw new BusinessRuleException('A product needs a base unit (multiplier 1).', ['units' => ['Add a base unit with multiplier 1.']]);
        }
        if (count($multipliers) !== count(array_unique($multipliers))) {
            throw new BusinessRuleException('Two units have the same multiplier.', ['units' => ['Each unit needs a different multiplier.']]);
        }

        $barcodes = [];
        foreach ($units as $i => $unit) {
            $units[$i]['barcodes'] = array_values(array_unique(array_filter(array_map(
                fn ($b) => Barcode::clean((string) $b), $unit['barcodes'] ?? []))));
            foreach ($units[$i]['barcodes'] as $code) {
                if (isset($barcodes[$code])) {
                    throw new BusinessRuleException("Barcode {$code} is entered twice.", ['units' => ["Barcode {$code} is entered twice."]]);
                }
                $barcodes[$code] = true;
            }
        }

        // One purchase unit: the one marked, else the largest.
        usort($units, fn ($a, $b) => (int) $a['multiplier'] <=> (int) $b['multiplier']);
        $purchase = null;
        foreach ($units as $i => $unit) {
            if (! empty($unit['is_purchase_unit'])) {
                $purchase = $i;
            }
        }
        $purchase ??= count($units) - 1;
        foreach ($units as $i => $unit) {
            $units[$i]['is_purchase_unit'] = $i === $purchase;
        }

        return $units;
    }

    private function syncUnits(Product $product, array $units): void
    {
        $existing = $product->units()->get();
        $claimed = array_map('intval', array_filter(array_column($units, 'id')));
        $kept = [];

        foreach ($units as $input) {
            $multiplier = (int) $input['multiplier'];
            $holder = $existing->firstWhere('multiplier', $multiplier);
            if (isset($input['id'])) {
                $unit = $existing->firstWhere('id', (int) $input['id'])
                    ?? throw new BusinessRuleException('That unit belongs to another product.', ['units' => ['Unknown unit id.']]);
                if ($holder && $holder->id !== $unit->id) {
                    // Two kept units trading multipliers: ambiguous, do it in two saves.
                    if (in_array($holder->id, $claimed, true)) {
                        throw new BusinessRuleException(
                            "Another unit ({$holder->name}) already has multiplier {$multiplier}.",
                            ['units' => ['Change one unit at a time, or remove the other unit first.']],
                        );
                    }
                    // The row holding this multiplier is being removed (or already was): reuse
                    // it. This unit's old row is left out below and deactivated.
                    $unit = $holder;
                }
            } else {
                // Same multiplier as an existing (possibly deactivated) unit: reuse that row.
                $unit = $holder ?? new ProductUnit(['product_id' => $product->id]);
            }

            $unit->fill([
                'name' => trim($input['name']),
                'multiplier' => $multiplier,
                'is_purchase_unit' => $input['is_purchase_unit'],
                'is_sale_unit' => $input['is_sale_unit'] ?? true,
                'is_active' => true,
            ])->save();
            $kept[] = $unit->id;
            $this->syncBarcodes($product, $unit, $input['barcodes']);
        }

        // Left out: deactivate (prices — and from Phase 2 stock — point at units).
        $product->units()->whereNotIn('id', $kept)->get()->each(function (ProductUnit $unit) {
            $unit->barcodes()->delete();
            $unit->update(['is_active' => false, 'is_purchase_unit' => false]);
        });
    }

    private function syncBarcodes(Product $product, ProductUnit $unit, array $codes): void
    {
        $taken = ProductBarcode::with('product')->whereIn('barcode', $codes)->where('product_id', '!=', $product->id)->first();
        if ($taken) {
            throw new BusinessRuleException(
                "Barcode {$taken->barcode} already belongs to {$taken->product->displayName()} ({$taken->product->code}).",
                ['units' => ["Barcode {$taken->barcode} is already used."]],
            );
        }

        ProductBarcode::where('product_unit_id', $unit->id)->whereNotIn('barcode', $codes)->delete();
        foreach ($codes as $code) {
            $barcode = ProductBarcode::where('barcode', $code)->first();
            if ($barcode) {
                $barcode->update(['product_unit_id' => $unit->id]);

                continue;
            }
            ProductBarcode::create([
                'product_id' => $product->id,
                'product_unit_id' => $unit->id,
                'barcode' => $code,
                'type' => self::typeOf($code),
            ]);
        }
    }

    public static function typeOf(string $code): string
    {
        if (preg_match('/^2[0-9]\d{11}$/', $code) && Barcode::isEan13($code)) {
            return 'internal';
        }

        return strlen($code) === 14 && ctype_digit($code) ? 'gs1' : 'manufacturer';
    }

    /**
     * Gives every listed unit that has no barcode an internal EAN-13.
     *
     * @param  int[]  $unitIds
     * @return array<int, string> unit id → its (first) barcode
     */
    public function ensureBarcodes(array $unitIds): array
    {
        return DB::transaction(function () use ($unitIds) {
            $units = ProductUnit::with(['barcodes', 'product'])->whereIn('id', $unitIds)->orderBy('id')->lockForUpdate()->get();
            $missing = $units->filter(fn ($u) => $u->barcodes->isEmpty());
            $next = $missing->isEmpty() ? 0 : Sequence::next('internal_barcode', $missing->count());
            $result = [];
            foreach ($units as $unit) {
                if ($unit->barcodes->isEmpty()) {
                    $code = Barcode::internal($next++);
                    ProductBarcode::create([
                        'product_id' => $unit->product_id,
                        'product_unit_id' => $unit->id,
                        'barcode' => $code,
                        'type' => 'internal',
                    ]);
                    $result[$unit->id] = $code;
                } else {
                    $result[$unit->id] = $unit->barcodes->first()->barcode;
                }
            }
            if ($missing->isNotEmpty()) {
                Activity::log('barcode.generated', "Generated {$missing->count()} internal barcode(s)");
            }

            return $result;
        });
    }

    /** "Tablet×1, Strip×10 [123…], Box×100*" — what the audit log shows for unit changes. */
    private function unitsSummary(Product $product): string
    {
        return $product->units()->with('barcodes')->where('is_active', true)->get()
            ->map(fn (ProductUnit $u) => "{$u->name}×{$u->multiplier}".($u->is_purchase_unit ? '*' : '')
                .($u->barcodes->isNotEmpty() ? ' ['.$u->barcodes->pluck('barcode')->sort()->implode(' ').']' : ''))
            ->implode(', ');
    }
}
