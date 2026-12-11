<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Models\Batch;
use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\Product;
use App\Models\SaleItem;
use App\Models\StockAdjustment;
use App\Services\Bookkeeper;
use App\Services\StockService;
use App\Support\Activity;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Shelf counts of near-expiry stock, batch by batch. Every batch of a product is counted, not
 * only the one expiring: when the wrong batch was handed over at the till, one batch is short
 * and another over by the same amount — the product total still matches. Differences post as
 * one stock adjustment (reason `count`).
 */
class StockCountController extends Controller
{
    private const MISMATCH_DAYS = 30;

    public function __construct(private readonly StockService $stock) {}

    /**
     * `?within=90&search=` → products sorted by location, each with all its batches in stock
     * here: `[{ product: {id, code, name, units}, rack, reason: expiry|sticker, sticker_mismatches,
     * batches: [{ id, batch_no, expiry_date, days_left, expired, expected }] }]`. Products come in
     * when a batch expires within the window, or a batch sticker scanned at the till in the last
     * 30 days was one the system had already sold out (`sticker_mismatches`).
     */
    public function sheet(Request $request): array
    {
        $data = $request->validate([
            'within' => ['nullable', 'integer', 'min:0', 'max:730'],
            'search' => ['nullable', 'string', 'max:100'],
        ]);
        $branch = $this->branch($request);
        $until = today()->addDays((int) ($data['within'] ?? 90))->toDateString();
        $search = trim((string) ($data['search'] ?? ''));

        $expiring = Batch::where('branch_id', $branch->id)->where('qty_on_hand', '>', 0)
            ->whereNotNull('expiry_date')->where('expiry_date', '<=', $until)
            ->distinct()->pluck('product_id');
        $mismatches = SaleItem::query()
            ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
            ->where('sales.branch_id', $branch->id)->whereNull('sales.voided_at')
            ->whereNotNull('sale_items.scanned_batch_id')
            ->where('sales.created_at', '>=', now()->subDays(self::MISMATCH_DAYS))
            ->groupBy('sale_items.product_id')
            ->selectRaw('sale_items.product_id, COUNT(*) as n')->pluck('n', 'product_id');

        $products = Product::with(['units' => fn ($q) => $q->where('is_active', true)])
            ->whereIn('id', $expiring->merge($mismatches->keys())->unique())
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', "%{$search}%")->orWhere('code', $search)))
            ->limit(500)->get();
        $batches = Batch::where('branch_id', $branch->id)->whereIn('product_id', $products->pluck('id'))->where('qty_on_hand', '>', 0)
            ->orderByRaw('expiry_date IS NULL, expiry_date')->orderBy('id')->get()->groupBy('product_id');
        $racks = BranchProduct::where('branch_id', $branch->id)->whereIn('product_id', $products->pluck('id'))->pluck('rack', 'product_id');

        return $products
            ->filter(fn (Product $p) => isset($batches[$p->id]) || isset($mismatches[$p->id]))
            ->map(fn (Product $p) => [
                'product' => [
                    'id' => $p->id, 'code' => $p->code, 'name' => $p->displayName(),
                    'units' => $p->units->map(fn ($u) => ['name' => $u->name, 'multiplier' => $u->multiplier])->values(),
                ],
                'rack' => $racks[$p->id] ?? null,
                'reason' => $expiring->contains($p->id) ? 'expiry' : 'sticker',
                'sticker_mismatches' => (int) ($mismatches[$p->id] ?? 0),
                'batches' => ($batches[$p->id] ?? collect())->map(fn (Batch $b) => [
                    'id' => $b->id,
                    'batch_no' => $b->batch_no,
                    'expiry_date' => $b->expiry_date?->toDateString(),
                    'days_left' => $b->expiry_date ? (int) today()->diffInDays($b->expiry_date, false) : null,
                    'expired' => $b->isExpired(),
                    'expected' => $b->qty_on_hand,
                    'expected_shelf' => $b->qty_on_hand - $b->reserve_qty,
                    'expected_reserve' => $b->reserve_qty,
                ])->values(),
            ])
            // Unlocated products last, then by location and name: the order staff walk the shelves.
            ->sortBy(fn ($r) => [$r['rack'] === null ? 1 : 0, mb_strtolower((string) $r['rack']), mb_strtolower($r['product']['name'])])
            ->values()->all();
    }

    /**
     * Posts a count: `{ note?, lines: [{ batch_id, location?, expected, counted }] }` (base units;
     * `expected` is what the sheet showed, so sales made while counting don't count as
     * differences). With a back store, `location` = `shelf` (default) or `store` counts that
     * place only; without one the whole batch is counted.
     * → `{ checked, differences, adjustment_id, value_short, value_over, lines: [...], swapped: [...] }`;
     * `swapped` lists products whose batches differ but whose total matches (wrong batch sold).
     */
    public function store(Request $request): array
    {
        $data = $request->validate([
            'note' => ['nullable', 'string', 'max:300'],
            'lines' => ['required', 'array', 'min:1', 'max:2000'],
            'lines.*.batch_id' => ['required', 'integer'],
            'lines.*.location' => ['nullable', 'in:shelf,store'],
            'lines.*.expected' => ['required', 'integer', 'min:0'],
            'lines.*.counted' => ['required', 'integer', 'min:0', 'max:10000000'],
        ]);
        $branch = $this->branch($request);
        $canCost = $request->user()->can('stock:view-cost');
        foreach ($data['lines'] as $i => $l) {
            $data['lines'][$i]['location'] = $branch->has_back_store ? ($l['location'] ?? 'shelf') : 'all';
        }
        $keys = array_map(fn ($l) => $l['batch_id'].'|'.$l['location'], $data['lines']);
        if (count($keys) !== count(array_unique($keys))) {
            throw new BusinessRuleException('The same batch is on the count twice.');
        }

        $result = DB::transaction(function () use ($data, $branch) {
            $batches = $this->stock->lockBatches($branch, array_column($data['lines'], 'batch_id'));
            $diffs = collect($data['lines'])->map(fn ($l) => [...$l, 'diff' => $l['counted'] - $l['expected']]);
            $changed = $diffs->where('diff', '!=', 0);
            $checked = $diffs->count();

            $adjustment = null;
            $out = [];
            $short = 0;
            $over = 0;
            if ($changed->isNotEmpty()) {
                $note = trim("Shelf count: {$checked} batches, {$changed->count()} different. ".($data['note'] ?? ''));
                $adjustment = StockAdjustment::create(['branch_id' => $branch->id, 'reason' => 'count', 'note' => mb_substr($note, 0, 500), 'value' => 0, 'user_id' => auth()->id()]);
                foreach ($changed as $l) {
                    $batch = $batches[$l['batch_id']];
                    $inStore = $l['location'] === 'store';
                    $here = match ($l['location']) {
                        'store' => $batch->reserve_qty, 'shelf' => $batch->qty_on_hand - $batch->reserve_qty, default => $batch->qty_on_hand
                    };
                    // Sold meanwhile below what the sheet showed: take out only what is left.
                    $qty = $l['diff'] > 0 ? $l['diff'] : min(-$l['diff'], $here);
                    if ($qty <= 0) {
                        continue;
                    }
                    $note = $inStore ? 'Back store count' : 'Shelf count';
                    $movement = $l['diff'] > 0
                        ? $this->stock->add($batch, $qty, 'adjustment', $adjustment, $note, toReserve: $inStore)
                        : $this->stock->remove($batch, $qty, 'adjustment', $adjustment, $note, match ($l['location']) {
                            'store' => StockService::FROM_RESERVE, 'shelf' => StockService::FROM_SHELF, default => StockService::FROM_SHELF_FIRST,
                        });
                    $value = (int) round($movement->qty * (float) $movement->unit_cost);
                    $value < 0 ? $short += -$value : $over += $value;
                }
                $adjustment->update(['value' => $over - $short]);
                app(Bookkeeper::class)->stockAdjustment($adjustment);
            }

            foreach ($changed as $l) {
                $b = $batches[$l['batch_id']];
                $out[] = ['batch_id' => $b->id, 'product_id' => $b->product_id, 'product' => $b->product->displayName(), 'batch_no' => $b->batch_no, 'location' => $l['location'], 'expected' => $l['expected'], 'counted' => $l['counted'], 'diff' => $l['diff']];
            }
            $swapped = collect($out)->groupBy(fn ($r) => $r['product_id'].'|'.$r['location'])
                ->filter(fn ($rows) => $rows->count() > 1 && $rows->sum('diff') === 0)
                ->map(fn ($rows) => ['product_id' => $rows[0]['product_id'], 'product' => $rows[0]['product'], 'qty' => $rows->where('diff', '>', 0)->sum('diff')])
                ->values()->all();

            Activity::log('stock.counted', "Shelf count: {$checked} batches checked, {$changed->count()} different", $adjustment, [
                'checked' => $checked, 'differences' => $changed->count(), 'swapped' => count($swapped),
            ]);

            return ['checked' => $checked, 'differences' => $changed->count(), 'adjustment_id' => $adjustment?->id, 'value_short' => $short, 'value_over' => $over, 'lines' => $out, 'swapped' => $swapped];
        });

        if (! $canCost) {
            $result['value_short'] = $result['value_over'] = null;
        }

        return $result;
    }

    private function branch(Request $request): Branch
    {
        return $request->attributes->get('branch');
    }
}
