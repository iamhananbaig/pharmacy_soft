<?php

namespace App\Services;

use App\Exceptions\BusinessRuleException;
use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Setting;
use App\Models\StockImport;
use App\Models\StockImportRow;
use App\Models\StockMovement;
use App\Support\Activity;
use App\Support\CatalogText;
use App\Support\ExpiryDate;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Opening stock for a branch: rows come from a spreadsheet (mapped in the browser), from
 * scanning, or are typed in. A draft is checked row by row and can be fixed in the app;
 * posting creates batches + `opening` movements in one transaction. A posted import can be
 * reversed while nothing else has touched its batches.
 *
 * Row input: { row?, code? (barcode / GS1 / product code), name?, strength?, product_id?,
 * unit? (name), product_unit_id?, batch_no?, expiry? (text), quantity, unit_cost? and mrp?
 * (paisa per unit), rack?, location? ("store" / "godown" / "back" = the back store) }. Blank unit
 * = the barcode's pack, else the purchase pack.
 */
class StockImportService
{
    public const MAX_ROWS = 10000;

    public function __construct(private readonly ProductFinder $finder) {}

    public function create(Branch $branch, string $name, array $rows): StockImport
    {
        $this->assertOpen($branch);
        if (count($rows) > self::MAX_ROWS) {
            throw new BusinessRuleException('Too many rows: at most '.self::MAX_ROWS.' per import.');
        }

        return DB::transaction(function () use ($branch, $name, $rows) {
            $import = StockImport::create(['branch_id' => $branch->id, 'name' => $name, 'created_by' => auth()->id()]);
            $now = now();
            $resolved = array_map(fn ($r, $i) => $this->resolve(is_array($r) ? $r : [], $i + 1), $rows, array_keys($rows));
            foreach (array_chunk($resolved, 500) as $chunk) {
                StockImportRow::insert(array_map(fn ($r) => [
                    ...$r,
                    'stock_import_id' => $import->id,
                    'raw' => json_encode($r['raw']),
                    'created_at' => $now,
                    'updated_at' => $now,
                ], $chunk));
            }
            $this->revalidate($import);

            return $import;
        });
    }

    /** A row from scanning or typing. */
    public function addRow(StockImport $import, array $input): StockImportRow
    {
        $this->assertDraft($import);
        $next = (int) $import->rows()->max('row_no') + 1;
        $row = $import->rows()->create($this->resolve($input, $next));
        $this->revalidate($import);

        return $row->refresh();
    }

    /** Edit by hand: fields are taken as they are (no file text any more). */
    public function updateRow(StockImportRow $row, array $data): StockImportRow
    {
        $import = StockImport::findOrFail($row->stock_import_id);
        $this->assertDraft($import);
        if (array_key_exists('product_id', $data) && $data['product_id'] !== $row->product_id) {
            $row->product_unit_id = null; // a unit of the old product makes no sense
        }
        if (isset($data['product_unit_id']) && ! ProductUnit::where('id', $data['product_unit_id'])->where('product_id', $data['product_id'] ?? $row->product_id)->exists()) {
            throw new BusinessRuleException('That unit belongs to another product.');
        }
        $row->fill($data);
        $row->raw = null;
        $row->save();
        $this->revalidate($import);

        return $row->refresh();
    }

    public function deleteRow(StockImportRow $row): void
    {
        $import = StockImport::findOrFail($row->stock_import_id);
        $this->assertDraft($import);
        $row->delete();
        $this->revalidate($import);
    }

    public function post(StockImport $import, Branch $branch, StockService $stock): StockImport
    {
        $this->assertOpen($branch);

        return DB::transaction(function () use ($import, $branch, $stock) {
            $import = StockImport::whereKey($import->id)->lockForUpdate()->firstOrFail();
            $this->assertDraft($import);
            $rows = $import->rows()->with('unit')->get();
            if ($rows->isEmpty()) {
                throw new BusinessRuleException('The import has no rows.');
            }
            $bad = $rows->filter(fn ($r) => ! empty($r->errors))->count();
            if ($bad) {
                throw new BusinessRuleException("{$bad} row(s) still have errors. Fix or delete them first.");
            }

            foreach ($rows as $row) {
                $multiplier = $row->unit->multiplier;
                $movement = $stock->receive($branch, $row->product_id, [
                    'batch_no' => $row->batch_no,
                    'expiry_date' => $row->expiry_date?->toDateString(),
                    'unit_cost' => round(($row->unit_cost ?? 0) / $multiplier, 4),
                    'mrp' => $row->mrp !== null ? round($row->mrp / $multiplier, 4) : null,
                ], $row->quantity * $multiplier, 'opening', $import, toReserve: (bool) $row->in_reserve);
                $row->update(['batch_id' => $movement->batch_id]);
                if ($row->rack) {
                    BranchProduct::updateOrCreate(['branch_id' => $branch->id, 'product_id' => $row->product_id], ['rack' => $row->rack]);
                }
            }

            $import->update(['status' => 'posted', 'posted_by' => auth()->id(), 'posted_at' => now()]);
            app(Bookkeeper::class)->stockImport($import);
            $totals = $this->totals($import);
            Activity::log('stock.opening-posted', "Posted opening stock “{$import->name}”: {$totals['rows']} rows, Rs ".number_format($totals['value'] / 100, 2), $import);

            return $import;
        });
    }

    /** Takes the stock back out, if nothing has happened to those batches since. */
    public function reverse(StockImport $import, Branch $branch, StockService $stock): StockImport
    {
        return DB::transaction(function () use ($import, $branch, $stock) {
            $import = StockImport::whereKey($import->id)->lockForUpdate()->firstOrFail();
            if ($import->status !== 'posted') {
                throw new BusinessRuleException('Only a posted import can be reversed.');
            }
            $movements = StockMovement::where('reference_type', 'StockImport')->where('reference_id', $import->id)->orderBy('id')->get();
            $batches = $stock->lockBatches($branch, $movements->pluck('batch_id')->all());
            $later = StockMovement::whereIn('batch_id', $batches->keys())
                ->where('id', '>', $movements->min('id'))
                ->where(fn ($q) => $q->where('reference_type', '!=', 'StockImport')->orWhere('reference_id', '!=', $import->id)->orWhereNull('reference_type'))
                ->where('source', '!=', 'move')
                ->exists();
            if ($later) {
                throw new BusinessRuleException('Stock from this import has been sold, adjusted or added to since — it can no longer be reversed. Use a stock adjustment instead.');
            }
            foreach ($movements as $m) {
                $stock->remove($batches[$m->batch_id], $m->qty, 'opening', $import, 'Opening stock reversed', $m->reserve_change > 0 ? StockService::FROM_RESERVE_FIRST : StockService::FROM_SHELF_FIRST);
            }
            $import->update(['status' => 'reversed', 'reversed_by' => auth()->id(), 'reversed_at' => now()]);
            app(Bookkeeper::class)->stockImportReversal($import);
            Activity::log('stock.opening-reversed', "Reversed opening stock “{$import->name}”", $import);

            return $import;
        });
    }

    /** @return array{rows: int, errors: int, warnings: int, base_qty: int, value: int} */
    public function totals(StockImport $import): array
    {
        $t = DB::table('stock_import_rows as r')
            ->leftJoin('product_units as u', 'u.id', '=', 'r.product_unit_id')
            ->where('r.stock_import_id', $import->id)
            ->selectRaw('COUNT(*) as rows_count')
            ->selectRaw('SUM(CASE WHEN r.errors IS NOT NULL THEN 1 ELSE 0 END) as error_rows')
            ->selectRaw('SUM(CASE WHEN r.warnings IS NOT NULL THEN 1 ELSE 0 END) as warning_rows')
            ->selectRaw('SUM(r.quantity * COALESCE(u.multiplier, 0)) as base_qty')
            ->selectRaw('SUM(r.quantity * COALESCE(r.unit_cost, 0)) as value')
            ->first();

        return [
            'rows' => (int) $t->rows_count,
            'errors' => (int) $t->error_rows,
            'warnings' => (int) $t->warning_rows,
            'base_qty' => (int) $t->base_qty,
            'value' => (int) $t->value,
        ];
    }

    public function isLocked(Branch $branch): bool
    {
        return in_array($branch->id, array_map('intval', Setting::get('inventory')['opening_locked_branch_ids'] ?? []), true);
    }

    /** Input → row attributes. Problems finding things are kept in raw._problems for revalidate(). */
    private function resolve(array $in, int $defaultRowNo): array
    {
        $text = fn ($k, $max = 150) => ($v = trim((string) ($in[$k] ?? ''))) === '' ? null : Str::limit($v, $max, '');
        $problems = [];
        $product = null;
        $unit = null;
        $gs1 = null;

        if (! empty($in['product_id'])) {
            $product = Product::where('is_active', true)->find((int) $in['product_id']);
        } elseif ($code = $text('code', 120)) {
            $found = $this->finder->find($code);
            if ($found) {
                [$product, $unit, $gs1] = [$found['product'], $found['unit'], $found['gs1']];
            } else {
                $problems['product'] = "No product with code or barcode “{$code}”.";
            }
        } elseif ($name = $text('name')) {
            $matches = Product::with('units')->where('is_active', true)->where('match_key', CatalogText::matchKey($name, $text('strength', 50)))->get();
            if ($matches->isEmpty() && $text('strength', 50) === null) {
                // No strength given: the name alone, if it points at one product ("Calpol" → Calpol 120mg/5ml).
                $matches = Product::with('units')->where('is_active', true)->where('match_key', 'like', CatalogText::matchKey($name).'%')->limit(6)->get();
            }
            if ($matches->count() === 1) {
                $product = $matches->first();
            } elseif ($matches->count() > 1) {
                $problems['product'] = "Several products match “{$name}”: ".$matches->map(fn ($p) => "{$p->code} ({$this->packs($p)})")->implode(', ').'. Pick one, or use the code.';
                $problems['candidates'] = $matches->pluck('id')->all();
            } else {
                $problems['product'] = 'Unknown product “'.trim($name.' '.$text('strength', 50)).'”.'.$this->suggest($name);
            }
        } else {
            $problems['product'] = 'Product is missing.';
        }

        if ($product) {
            $units = $product->units()->where('is_active', true)->get();
            if (! empty($in['product_unit_id'])) {
                $unit = $units->firstWhere('id', (int) $in['product_unit_id']);
            } elseif ($unitText = $text('unit', 30)) {
                $unit = $this->matchUnit($units, $unitText);
                if (! $unit) {
                    $problems['unit'] = "Unit “{$unitText}” not found; use ".$units->pluck('name')->implode(', ').'.';
                }
            }
            $unit ??= $units->firstWhere('is_purchase_unit', true) ?? $units->sortByDesc('multiplier')->first();
        }

        $expiryText = $text('expiry', 30);
        $expiry = $gs1['expiry_date'] ?? null;
        if ($expiryText !== null) {
            $expiry = ExpiryDate::parse($expiryText);
            if ($expiry === null) {
                $problems['expiry'] = "Can't read the expiry “{$expiryText}” — use e.g. 12/2027 or 31/12/2027.";
            }
        }

        $money = function ($key) use ($in, &$problems) {
            $v = $in[$key] ?? null;
            if ($v === null || $v === '') {
                return null;
            }
            if (! is_numeric($v) || (int) $v != $v || (int) $v < 0) {
                $problems[$key] = ($key === 'mrp' ? 'MRP' : 'Cost').' must be an amount of 0 or more.';

                return null;
            }

            return (int) $v;
        };
        $qty = $in['quantity'] ?? null;
        if (! is_numeric($qty) || (int) $qty != $qty || (int) $qty <= 0) {
            $problems['quantity'] = 'Quantity must be a whole number above 0'.(is_numeric($qty) ? ' (use a smaller unit for loose stock).' : '.');
            $qty = 0;
        }

        return [
            'row_no' => (int) ($in['row'] ?? $defaultRowNo),
            'raw' => [...array_intersect_key($in, array_flip(['code', 'name', 'strength', 'unit', 'batch_no', 'expiry', 'quantity', 'unit_cost', 'mrp', 'rack', 'location'])), '_problems' => $problems],
            'product_id' => $product?->id,
            'product_unit_id' => $unit?->id,
            'batch_no' => $text('batch_no', 50) ?? ($gs1['batch_no'] ?? ''),
            'expiry_date' => $expiry,
            'quantity' => (int) $qty,
            'unit_cost' => $money('unit_cost'),
            'mrp' => $money('mrp'),
            'rack' => $text('rack', 30),
            // "Store" / "Godown" / "Back" in a location column: the back store; anything else the shelf.
            'in_reserve' => (bool) preg_match('/^(back|store|godown|reserve)/i', (string) $text('location', 30)),
            'errors' => null,
            'warnings' => null,
        ];
    }

    /** Recomputes errors / warnings of every row (including duplicates across rows); saves only what changed. */
    private function revalidate(StockImport $import): void
    {
        $rows = StockImportRow::where('stock_import_id', $import->id)->orderBy('row_no')->orderBy('id')->get();
        $seen = [];
        $today = today()->toDateString();
        foreach ($rows as $row) {
            $problems = $row->raw['_problems'] ?? [];
            $errors = [];
            $warnings = [];

            if (! $row->product_id) {
                $errors[] = $problems['product'] ?? 'Pick the product.';
            } elseif (! $row->product_unit_id) {
                $errors[] = $problems['unit'] ?? 'Pick the unit.';
            } elseif (isset($problems['unit'])) {
                $errors[] = $problems['unit'];
            }
            foreach (['quantity', 'expiry', 'unit_cost', 'mrp'] as $key) {
                if (isset($problems[$key])) {
                    $errors[] = $problems[$key];
                }
            }
            if (! isset($problems['quantity']) && $row->quantity <= 0) {
                $errors[] = 'Quantity must be above 0.';
            }
            if ($row->expiry_date && $row->expiry_date->toDateString() < $today) {
                $errors[] = 'Already expired ('.$row->expiry_date->format('d-M-Y').') — expired stock is not entered as opening stock.';
            }
            if (! $row->expiry_date && ! isset($problems['expiry'])) {
                $warnings[] = 'No expiry date.';
            }
            if ($row->batch_no === '') {
                $warnings[] = 'No batch number.';
            }
            if ($row->unit_cost === null && ! isset($problems['unit_cost'])) {
                $warnings[] = 'No cost price — this stock will be valued at Rs 0.';
            }
            if ($row->unit_cost !== null && $row->mrp !== null && $row->unit_cost > $row->mrp) {
                $warnings[] = 'Cost is higher than MRP.';
            }

            // The same batch on several rows is normal (3 boxes + 4 loose strips): posting adds
            // them up. Flagged as a warning so a row typed twice by mistake still gets noticed.
            if ($row->product_id) {
                $key = $row->product_id.'|'.$row->batch_no.'|'.$row->expiry_date?->toDateString();
                if (isset($seen[$key])) {
                    $warnings[] = "Same batch also on row {$seen[$key]} — both will be added together.";
                } else {
                    $seen[$key] = $row->row_no;
                }
            }

            $errors = $errors ?: null;
            $warnings = $warnings ?: null;
            if ($errors !== $row->errors || $warnings !== $row->warnings) {
                $row->errors = $errors;
                $row->warnings = $warnings;
                $row->saveQuietly();
            }
        }
    }

    private function matchUnit(Collection $units, string $text): ?ProductUnit
    {
        $t = Str::lower(rtrim(trim($text), '.'));
        $singular = preg_replace('/(es|s)$/', '', $t);

        return $units->first(fn ($u) => in_array(Str::lower($u->name), [$t, $singular], true))
            ?? $units->first(fn ($u) => strlen($t) >= 3 && str_starts_with(Str::lower($u->name), substr($t, 0, 3)));
    }

    private function packs(Product $product): string
    {
        return $product->units->where('is_active', true)->map(fn ($u) => "{$u->name} ×{$u->multiplier}")->implode(', ');
    }

    private function suggest(string $name): string
    {
        $word = Str::before(trim(preg_replace('/^(tab|cap|syp|inj|susp)\.?\s+/i', '', $name)), ' ');
        if (mb_strlen($word) < 3) {
            return '';
        }
        $similar = Product::where('is_active', true)->where('name', 'like', "%{$word}%")->orderBy('name')->limit(3)->get();

        return $similar->isEmpty() ? '' : ' Did you mean '.$similar->map(fn ($p) => "{$p->displayName()} ({$p->code})")->implode(', ').'?';
    }

    private function assertDraft(StockImport $import): void
    {
        if ($import->status !== 'draft') {
            throw new BusinessRuleException('This import is already '.$import->status.' and can no longer be changed.');
        }
    }

    private function assertOpen(Branch $branch): void
    {
        if ($this->isLocked($branch)) {
            throw new BusinessRuleException('Opening stock is locked for this branch. An admin can unlock it in the opening stock page.');
        }
    }
}
