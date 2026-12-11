<?php

namespace App\Services;

use App\Exceptions\BusinessRuleException;
use App\Models\Category;
use App\Models\Generic;
use App\Models\Manufacturer;
use App\Models\PriceList;
use App\Models\PriceListItem;
use App\Models\Product;
use App\Models\ProductBarcode;
use App\Models\ProductUnit;
use App\Support\Activity;
use App\Support\Barcode;
use App\Support\CatalogText;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Imports a distributor's product / price list. The browser reads the spreadsheet and
 * maps its columns; this service gets plain rows:
 *   { row, name, strength?, pack?, dosage_form?, manufacturer?, generic?, category?, barcode?, price? (paisa, per pack),
 *     discountable? (yes / no; blank = leave as it is — new products: yes) }
 *
 * Each row is matched to an existing product by barcode, else by name + strength + pack
 * size (CatalogText::matchKey + largest multiplier). preview() reports what would happen;
 * commit() runs the same analysis again (the client is never trusted) and applies it:
 * new products are created with units from the pack, matched products only get their
 * price (and a barcode if they had none, and "discountable" when the column says so). Prices go on the chosen list, on the pack unit.
 */
class CatalogImportService
{
    public const MAX_ROWS = 10000;

    public function __construct(private readonly ProductService $products) {}

    /** @return array{summary: array<string, int>, rows: list<array>} */
    public function preview(array $rows, PriceList $list): array
    {
        $analysed = $this->analyse($rows, $list);

        return [
            'summary' => $this->summary($analysed),
            'rows' => array_map(fn ($r) => array_diff_key($r, ['input' => 1, 'unit_id' => 1, 'attach_barcode' => 1]), $analysed),
        ];
    }

    /** @return array<string, int> counts per status, plus created / updated */
    public function commit(array $rows, PriceList $list): array
    {
        $analysed = $this->analyse($rows, $list);

        return DB::transaction(function () use ($analysed, $list) {
            $lookups = ['manufacturer' => [], 'generic' => [], 'category' => []];
            $userId = auth()->id();
            foreach ($analysed as $row) {
                $input = $row['input'];
                if ($row['status'] === 'new') {
                    $product = $this->products->save(null, [
                        'name' => $input['name'],
                        'strength' => $input['strength'],
                        'dosage_form' => $input['dosage_form'],
                        'manufacturer_id' => $this->lookupId(Manufacturer::class, $input['manufacturer'], $lookups['manufacturer']),
                        'generic_id' => $this->lookupId(Generic::class, $input['generic'], $lookups['generic']),
                        'category_id' => $this->lookupId(Category::class, $input['category'], $lookups['category']),
                        'is_discountable' => $input['discountable'] ?? true,
                        'units' => array_map(fn ($u) => [
                            ...$u,
                            'barcodes' => $u['is_purchase_unit'] && $input['barcode'] ? [$input['barcode']] : [],
                        ], $row['units']),
                    ], log: false); // one catalog.imported entry instead of one per product
                    $unitId = $product->units()->where('is_purchase_unit', true)->value('id');
                } elseif (in_array($row['status'], ['update', 'unchanged'], true)) {
                    $unitId = $row['unit_id'];
                    if ($row['discountable_to'] !== null) {
                        Product::whereKey($row['product_id'])->update(['is_discountable' => $row['discountable_to']]);
                    }
                    if ($row['attach_barcode']) {
                        ProductBarcode::create([
                            'product_id' => $row['product_id'], 'product_unit_id' => $unitId,
                            'barcode' => $input['barcode'], 'type' => ProductService::typeOf($input['barcode']),
                        ]);
                    }
                } else {
                    continue;
                }

                if ($input['price'] !== null && $row['status'] !== 'unchanged') {
                    PriceListItem::updateOrCreate(
                        ['price_list_id' => $list->id, 'product_unit_id' => $unitId],
                        ['price' => $input['price'], 'updated_by' => $userId],
                    );
                }
            }

            $summary = $this->summary($analysed);
            Activity::log('catalog.imported', "Imported a product list into {$list->name}: {$summary['new']} new, {$summary['update']} price updates", $list, [
                'rows' => ['from' => null, 'to' => $summary],
            ]);

            return $summary;
        });
    }

    /** @return list<array{row: int, status: string, errors: string[], input: array, product_id: ?int, product: ?string, unit: ?string, units: array, price_from: ?int, price_to: ?int, unit_id: ?int, attach_barcode: bool}> */
    private function analyse(array $rows, PriceList $list): array
    {
        if (count($rows) > self::MAX_ROWS) {
            throw new BusinessRuleException('Too many rows: import at most '.self::MAX_ROWS.' at a time.');
        }

        $inputs = array_map(fn ($r, $i) => $this->clean($r, $i), $rows, array_keys($rows));
        $barcodes = ProductBarcode::with('unit.product')
            ->whereIn('barcode', collect($inputs)->pluck('barcode')->filter()->flatMap(fn ($b) => Barcode::candidates($b)))
            ->get()->keyBy('barcode');
        $candidates = $this->productsByKey(collect($inputs)->pluck('match_key')->filter()->unique());
        $currentPrices = PriceListItem::where('price_list_id', $list->id)->pluck('price', 'product_unit_id');

        $seen = [];
        $result = [];
        foreach ($inputs as $input) {
            $row = [
                'row' => $input['row'], 'status' => 'error', 'errors' => $input['errors'], 'input' => $input,
                'product_id' => null, 'product' => null, 'unit' => null, 'units' => $input['units'],
                'price_from' => null, 'price_to' => $input['price'], 'unit_id' => null, 'attach_barcode' => false,
                // Set only when it changes a product (new ones: what the column says).
                'discountable_to' => $input['discountable'],
            ];
            if ($input['errors']) {
                $result[] = $row;

                continue;
            }

            $dupKey = $input['match_key'].'|'.$input['pack_size'];
            $earlier = $seen[$dupKey] ?? ($input['barcode'] ? ($seen['barcode:'.$input['barcode']] ?? null) : null);
            if ($earlier !== null) {
                $result[] = [...$row, 'status' => 'duplicate', 'errors' => ["Same product as row {$earlier}."]];

                continue;
            }
            $seen[$dupKey] = $input['row'];
            if ($input['barcode']) {
                $seen['barcode:'.$input['barcode']] = $input['row'];
            }

            // Match: barcode first, then name + strength + pack size.
            $unit = null;
            $byBarcode = collect(Barcode::candidates((string) $input['barcode']))->map(fn ($c) => $barcodes->get($c))->filter()->first();
            if ($input['barcode'] && $byBarcode) {
                $unit = $byBarcode->unit;
            } else {
                $unit = $candidates->get($input['match_key'])?->get($input['pack_size']);
                if ($unit && $input['barcode']) {
                    $row['attach_barcode'] = ! ProductBarcode::where('product_unit_id', $unit->id)->exists();
                }
            }

            if (! $unit) {
                $result[] = [...$row, 'status' => 'new'];

                continue;
            }

            $from = $currentPrices->get($unit->id);
            $changed = $input['price'] !== null && (int) $from !== $input['price'];
            $flag = $input['discountable'] !== null && $input['discountable'] !== (bool) $unit->product->is_discountable ? $input['discountable'] : null;
            $result[] = [
                ...$row,
                'discountable_to' => $flag,
                'status' => $changed || $row['attach_barcode'] || $flag !== null ? 'update' : 'unchanged',
                'product_id' => $unit->product_id,
                'product' => $unit->product->code.' — '.$unit->product->displayName(),
                'unit' => "{$unit->name} ×{$unit->multiplier}",
                'unit_id' => $unit->id,
                'units' => [],
                'price_from' => $from !== null ? (int) $from : null,
            ];
        }

        return $result;
    }

    private function clean(mixed $raw, int $index): array
    {
        $raw = is_array($raw) ? $raw : [];
        $text = fn (string $key, int $max) => ($v = trim((string) ($raw[$key] ?? ''))) === '' ? null : Str::limit($v, $max, '');
        $errors = [];

        $name = $text('name', 150);
        if ($name === null || mb_strlen($name) < 2) {
            $errors[] = 'Name is missing.';
        }
        $form = Str::lower((string) $text('dosage_form', 30));
        $form = in_array($form, Product::DOSAGE_FORMS, true) ? $form
            : (CatalogText::formFromPack($text('pack', 30)) ?? $this->guessForm((string) $name));

        $price = $raw['price'] ?? null;
        if ($price === '' || $price === null) {
            $price = null;
        } elseif (! is_numeric($price) || (int) $price != $price || (int) $price < 0) {
            $errors[] = is_numeric($price) ? 'Price can\'t be below 0.' : "Price “{$price}” is not an amount.";
            $price = null;
        } else {
            $price = (int) $price;
        }

        $barcode = $text('barcode', 64);
        $barcode = $barcode === null ? null : Barcode::clean($barcode);
        if ($barcode !== null && ! preg_match('/^[\x21-\x7E]{3,64}$/', $barcode)) {
            $errors[] = 'Barcode has invalid characters.';
        }

        // Yes / No (Y/N, 1/0, true/false); blank = leave it.
        $flag = Str::lower((string) $text('discountable', 20));
        $discountable = match (true) {
            $flag === '' => null,
            in_array($flag, ['yes', 'y', '1', 'true', 'discountable'], true) => true,
            in_array($flag, ['no', 'n', '0', 'false', 'non-discountable', 'not discountable', 'x'], true) => false,
            default => null,
        };
        if ($flag !== '' && $discountable === null) {
            $errors[] = "Discountable “{$flag}” should be Yes or No.";
        }

        $units = CatalogText::parsePack($text('pack', 30), $form);
        $strength = $text('strength', 50);

        return [
            'row' => (int) ($raw['row'] ?? $index + 1),
            'name' => $name,
            'strength' => $strength,
            'dosage_form' => $form,
            'manufacturer' => $text('manufacturer', 150),
            'generic' => $text('generic', 150),
            'category' => $text('category', 150),
            'barcode' => $barcode,
            'price' => $price,
            'discountable' => $discountable,
            'units' => $units,
            'pack_size' => end($units)['multiplier'],
            'match_key' => $name ? CatalogText::matchKey($name, $strength) : null,
            'errors' => $errors,
        ];
    }

    /** Distributor lists often say "TAB." / "SYP." in the name instead of a form column. */
    private function guessForm(string $name): ?string
    {
        $prefix = Str::lower(Str::before(trim($name), ' '));

        return match (rtrim($prefix, '.')) {
            'tab', 'tabs', 'tablet' => 'tablet',
            'cap', 'caps', 'capsule' => 'capsule',
            'syp', 'syr', 'syrup' => 'syrup',
            'susp', 'suspension' => 'suspension',
            'inj', 'injection' => 'injection',
            'drop', 'drops' => 'drops',
            'cream', 'crm' => 'cream',
            'oint', 'ointment' => 'ointment',
            'gel' => 'gel',
            'sach', 'sachet' => 'sachet',
            // Otherwise a form word anywhere in the name: "Apifocus Syrup", "Collagatin Powder".
            default => preg_match('/\\b(syrup|suspension|drops|cream|ointment|gel|lotion|serum|solution|powder|sachets?|injection|spray|inhaler)\\b/i', $name, $m)
                ? match (Str::lower($m[1])) {
                    'sachets' => 'sachet', 'serum' => 'solution', default => Str::lower($m[1])
                }
            : null,
        };
    }

    /** @return Collection<string, Collection<int, ProductUnit>> match_key → (pack size → that product's pack unit) */
    private function productsByKey(Collection $keys): Collection
    {
        $products = Product::with(['units' => fn ($q) => $q->where('is_active', true)])
            ->whereIn('match_key', $keys)->where('is_active', true)->orderBy('id')->get();

        $map = collect();
        foreach ($products as $product) {
            $largest = $product->units->sortByDesc('multiplier')->first();
            if (! $largest) {
                continue;
            }
            $largest->setRelation('product', $product);
            $byPack = $map->get($product->match_key, collect());
            if (! $byPack->has($largest->multiplier)) {
                $byPack->put($largest->multiplier, $largest);
            }
            $map->put($product->match_key, $byPack);
        }

        return $map;
    }

    /** Finds a manufacturer / generic / category by name (case-insensitive) or creates it. */
    private function lookupId(string $model, ?string $name, array &$cache): ?int
    {
        if ($name === null) {
            return null;
        }
        $key = Str::lower($name);

        return $cache[$key] ??= $model::whereRaw('LOWER(name) = ?', [$key])->value('id')
            ?? $model::create(['name' => $name])->id;
    }

    private function summary(array $analysed): array
    {
        $counts = ['total' => count($analysed), 'new' => 0, 'update' => 0, 'unchanged' => 0, 'duplicate' => 0, 'error' => 0];
        foreach ($analysed as $row) {
            $counts[$row['status']]++;
        }

        return $counts;
    }
}
