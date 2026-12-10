<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Models\Batch;
use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\Product;
use App\Services\StockService;
use App\Support\Activity;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Back store ↔ shelf, for branches with a back store (`branches.has_back_store`). Stock
 * received goes to the back store; the till sells from the shelf first.
 */
class StockMoveController extends Controller
{
    public function __construct(private readonly StockService $stock) {}

    /**
     * What to bring to the shelf: products with stock in the back store and the shelf empty,
     * below its shelf minimum, or holding a later batch than the back store (the older one
     * should be sold first). → `[{ product, rack, shelf, reserve, shelf_min, reason:
     * empty|low|older_in_store, batches: [{ id, batch_no, expiry_date, shelf, reserve }],
     * suggest: [{ batch_id, qty }] }]`, emptiest first. `?search=`.
     */
    public function refill(Request $request): array
    {
        $search = trim((string) ($request->validate(['search' => ['nullable', 'string', 'max:100']])['search'] ?? ''));
        $branch = $this->branch($request);
        if (! $branch->has_back_store) {
            return [];
        }
        $batches = Batch::where('branch_id', $branch->id)->where('qty_on_hand', '>', 0)->sellable()
            ->whereIn('product_id', Batch::where('branch_id', $branch->id)->where('reserve_qty', '>', 0)->select('product_id'))
            ->orderByRaw('expiry_date IS NULL, expiry_date')->orderBy('id')->get()->groupBy('product_id');
        $levels = BranchProduct::where('branch_id', $branch->id)->whereIn('product_id', $batches->keys())->get()->keyBy('product_id');
        $products = Product::with(['units' => fn ($q) => $q->where('is_active', true)])->whereIn('id', $batches->keys())
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', "%{$search}%")->orWhere('code', $search)))
            ->get()->keyBy('id');

        $rows = [];
        foreach ($batches as $productId => $bs) {
            $product = $products[$productId] ?? null;
            if (! $product) {
                continue;
            }
            $shelf = $bs->sum(fn (Batch $b) => $b->qty_on_hand - $b->reserve_qty);
            $reserve = $bs->sum('reserve_qty');
            if ($reserve === 0) {
                continue;
            }
            $min = $levels[$productId]->shelf_min ?? null;
            $oldestStored = $bs->first(fn (Batch $b) => $b->reserve_qty > 0);
            $oldestOnShelf = $bs->first(fn (Batch $b) => $b->qty_on_hand > $b->reserve_qty);
            $olderInStore = $oldestOnShelf && $oldestStored->expiry_date && $oldestOnShelf->expiry_date
                && $oldestStored->expiry_date->lt($oldestOnShelf->expiry_date);
            $reason = match (true) {
                $shelf === 0 => 'empty',
                $min !== null && $shelf < $min => 'low',
                $olderInStore => 'older_in_store',
                default => null,
            };
            if (! $reason) {
                continue;
            }

            // Bring up to the shelf minimum (at least one pack), in whole packs, oldest first.
            $pack = $product->units->firstWhere('is_purchase_unit', true) ?? $product->units->sortByDesc('multiplier')->first();
            $mult = $pack?->multiplier ?? 1;
            // An older batch waiting: bring out about what the shelf holds now (or its minimum), not
            // the whole delivery — the newer packs on the shelf can go back to the store.
            $want = $reason === 'older_in_store'
                ? min($oldestStored->reserve_qty, max($min ?? 0, $shelf, $mult))
                : max(($min ?? 0) - $shelf, $mult);
            $want = (int) (ceil($want / $mult) * $mult);
            $suggest = [];
            foreach ($bs as $b) {
                if ($want <= 0) {
                    break;
                }
                $n = min($b->reserve_qty, $want);
                if ($n > 0) {
                    $suggest[] = ['batch_id' => $b->id, 'qty' => $n];
                    $want -= $n;
                }
            }

            $rows[] = [
                'product' => [
                    'id' => $product->id, 'code' => $product->code, 'name' => $product->displayName(),
                    'units' => $product->units->map(fn ($u) => ['name' => $u->name, 'multiplier' => $u->multiplier])->values(),
                ],
                'rack' => $levels[$productId]->rack ?? null,
                'shelf' => $shelf,
                'reserve' => $reserve,
                'shelf_min' => $min,
                'reason' => $reason,
                'batches' => $bs->map(fn (Batch $b) => [
                    'id' => $b->id, 'batch_no' => $b->batch_no, 'expiry_date' => $b->expiry_date?->toDateString(),
                    'shelf' => $b->qty_on_hand - $b->reserve_qty, 'reserve' => $b->reserve_qty,
                ])->values(),
                'suggest' => $suggest,
            ];
        }
        $order = ['empty' => 0, 'low' => 1, 'older_in_store' => 2];
        usort($rows, fn ($a, $b) => [$order[$a['reason']], $a['rack'] ?? '~', $a['product']['name']] <=> [$order[$b['reason']], $b['rack'] ?? '~', $b['product']['name']]);

        return $rows;
    }

    /** `{ to: shelf|store, note?, items: [{ batch_id, qty }] }` (base units) → `{ moved, lines }`. */
    public function store(Request $request): array
    {
        $data = $request->validate([
            'to' => ['required', 'in:shelf,store'],
            'note' => ['nullable', 'string', 'max:200'],
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.batch_id' => ['required', 'integer', 'distinct'],
            'items.*.qty' => ['required', 'integer', 'min:1', 'max:10000000'],
        ]);
        $branch = $this->branch($request);
        if (! $branch->has_back_store) {
            throw new BusinessRuleException("{$branch->name} has no back store. Turn it on in Branches first.");
        }
        $toShelf = $data['to'] === 'shelf';

        return DB::transaction(function () use ($data, $branch, $toShelf) {
            $batches = $this->stock->lockBatches($branch, array_column($data['items'], 'batch_id'));
            $moved = 0;
            foreach ($data['items'] as $item) {
                $this->stock->move($batches[$item['batch_id']], $item['qty'], $toShelf, null, $data['note'] ?? null);
                $moved += $item['qty'];
            }
            Activity::log('stock.moved', 'Moved '.count($data['items']).' batch line(s) '.($toShelf ? 'from the back store to the shelf' : 'from the shelf to the back store'), null, [
                'to' => $data['to'], 'items' => $data['items'],
            ]);

            return ['moved' => $moved, 'lines' => count($data['items'])];
        });
    }

    private function branch(Request $request): Branch
    {
        return $request->attributes->get('branch');
    }
}
