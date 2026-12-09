<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Batch;
use App\Models\BranchProduct;
use App\Models\Grn;
use App\Models\ProductUnit;
use App\Services\PricingService;
use App\Support\Barcode;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class LabelController extends Controller
{
    /**
     * What to print on shelf / item labels at the active branch 🏬:
     * `?product_unit_ids[]=` → `[{ product_unit_id, code, name, unit_name, barcode, barcode_is_ean13, price }]`.
     * `barcode` prefers an EAN-13 (printable by the label generator); null if the unit has none
     * (call POST /barcodes/generate first).
     */
    public function index(Request $request, PricingService $pricing): array
    {
        $ids = $request->validate([
            'product_unit_ids' => ['required', 'array', 'min:1', 'max:500'],
            'product_unit_ids.*' => ['integer'],
        ])['product_unit_ids'];

        $units = ProductUnit::with(['product', 'barcodes'])->whereIn('id', $ids)->get();
        $prices = $pricing->resolveMany($units, $request->attributes->get('branch'));

        return $units->map(function (ProductUnit $u) use ($prices) {
            $codes = $u->barcodes->pluck('barcode');
            $barcode = $codes->first(fn ($c) => Barcode::isEan13($c)) ?? $codes->first();

            return [
                'product_unit_id' => $u->id,
                'code' => $u->product->code,
                'name' => $u->product->displayName(),
                'unit_name' => $u->name,
                'barcode' => $barcode,
                'barcode_is_ean13' => $barcode !== null && Barcode::isEan13($barcode),
                'price' => $prices[$u->id]['price'] ?? null,
            ];
        })->values()->all();
    }

    /**
     * Batch stickers for the active branch 🏬: `?grn_id=` (a posted GRN: one sticker per pack
     * received, bonus included) or `?batch_ids[]=` (stock already on the shelf: one per pack in
     * stock). → `[{ batch_id, product_id, code, name, unit_name, barcode, batch_no, expiry_date,
     * price, count }]`. Stickers go on the purchase pack; `barcode` is the batch's own EAN-13.
     */
    public function batches(Request $request, PricingService $pricing): array
    {
        $data = $request->validate([
            'grn_id' => ['nullable', 'integer'],
            'batch_ids' => ['nullable', 'array', 'max:500'],
            'rack' => ['nullable', 'string', 'max:30'], // every batch in stock at this location ("-" = none)
            'batch_ids.*' => ['integer'],
        ]);
        $branch = $request->attributes->get('branch');
        abort_if(empty($data['grn_id']) && empty($data['batch_ids']) && ! $request->filled('rack'), response()->json(['message' => 'Give a GRN, batches or a location.'], 422));
        if ($request->filled('rack')) {
            $data['batch_ids'] = $this->rackBatches($branch, (string) $request->input('rack'))->all();
        }

        $counts = []; // batch id → base units to cover
        if (! empty($data['grn_id'])) {
            $grn = Grn::with('items.unit')->where('branch_id', $branch->id)->findOrFail($data['grn_id']);
            abort_if($grn->status !== 'posted', response()->json(['message' => 'Only a posted GRN has batches to label.'], 422));
            foreach ($grn->items as $item) {
                if ($item->batch_id) {
                    $counts[$item->batch_id] = ($counts[$item->batch_id] ?? 0) + ($item->quantity + $item->bonus_qty) * $item->unit->multiplier;
                }
            }
        }
        $batches = Batch::with(['product.units' => fn ($q) => $q->where('is_active', true)])
            ->where('branch_id', $branch->id)
            ->whereIn('id', $counts ? array_keys($counts) : ($data['batch_ids'] ?? []))
            ->orderBy('id')->get();

        $packs = $batches->mapWithKeys(fn (Batch $b) => [$b->id => $b->product->units->firstWhere('is_purchase_unit', true) ?? $b->product->units->sortByDesc('multiplier')->first()]);
        $prices = $pricing->resolveMany($packs->filter()->values(), $branch);

        return $batches->map(function (Batch $b) use ($packs, $prices, $counts) {
            $unit = $packs[$b->id];
            $base = $counts[$b->id] ?? $b->qty_on_hand;

            return [
                'batch_id' => $b->id,
                'product_id' => $b->product_id,
                'code' => $b->product->code,
                'name' => $b->product->displayName(),
                'unit_name' => $unit?->name,
                'barcode' => Barcode::batch($b->id),
                'batch_no' => $b->batch_no,
                'expiry_date' => $b->expiry_date?->toDateString(),
                'price' => $unit ? ($prices[$unit->id]['price'] ?? null) : null,
                'count' => $unit ? max(1, (int) ceil($base / $unit->multiplier)) : 1,
            ];
        })->values()->all();
    }

    /**
     * Shelf locations at the active branch 🏬 with stock, for stickering it rack by rack:
     * `[{ rack (null = no location), products, batches }]`.
     */
    public function racks(Request $request): array
    {
        $branch = $request->attributes->get('branch');

        return DB::table('batches')
            ->leftJoin('branch_products as bp', fn ($j) => $j->on('bp.product_id', '=', 'batches.product_id')->where('bp.branch_id', $branch->id))
            ->where('batches.branch_id', $branch->id)->where('batches.qty_on_hand', '>', 0)
            ->groupBy('bp.rack')
            ->selectRaw('bp.rack, COUNT(DISTINCT batches.product_id) as products, COUNT(*) as batches')
            ->orderByRaw('bp.rack IS NULL, bp.rack')
            ->get()
            ->map(fn ($r) => ['rack' => $r->rack, 'products' => (int) $r->products, 'batches' => (int) $r->batches])
            ->all();
    }

    /** @return Collection<int, int> ids of batches in stock at a location ("-" = products with none) */
    private function rackBatches($branch, string $rack): Collection
    {
        return Batch::where('branch_id', $branch->id)->where('qty_on_hand', '>', 0)
            ->whereIn('product_id', BranchProduct::where('branch_id', $branch->id)->when($rack === '-', fn ($q) => $q->whereNull('rack'), fn ($q) => $q->where('rack', $rack))->select('product_id'))
            ->when($rack === '-', fn ($q) => $q->orWhere(fn ($w) => $w->where('branch_id', $branch->id)->where('qty_on_hand', '>', 0)
                ->whereNotIn('product_id', BranchProduct::where('branch_id', $branch->id)->select('product_id'))))
            ->limit(500)->pluck('id');
    }
}
