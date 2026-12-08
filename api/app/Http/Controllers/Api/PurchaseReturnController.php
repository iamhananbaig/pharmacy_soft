<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Batch;
use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\PurchaseReturn;
use App\Models\PurchaseReturnItem;
use App\Services\PurchaseReturnService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Returns to suppliers from the active branch 🏬. Credit amounts in paisa. */
class PurchaseReturnController extends Controller
{
    /** Paginated, newest first. `?supplier_id`. */
    public function index(Request $request)
    {
        $request->validate(['supplier_id' => ['nullable', 'integer'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:200']]);

        return PurchaseReturn::with(['supplier:id,name', 'creator:id,name'])->withCount('items')
            ->where('branch_id', $this->branch($request)->id)
            ->when($request->filled('supplier_id'), fn ($q) => $q->where('supplier_id', $request->supplier_id))
            ->orderByDesc('id')
            ->paginate($request->integer('per_page', 25))
            ->through(fn (PurchaseReturn $r) => $this->summary($r));
    }

    public function show(Request $request, PurchaseReturn $purchaseReturn): array
    {
        abort_if($purchaseReturn->branch_id !== $this->branch($request)->id, 404);

        return $this->detail($purchaseReturn);
    }

    /**
     * `{ supplier_id, reason, notes?, items: [{ batch_id, product_unit_id?, quantity, unit_price? }] }` → 201.
     * `unit_price` = credit per unit (default: what the batch cost). Posted at once.
     */
    public function store(Request $request, PurchaseReturnService $returns): JsonResponse
    {
        $data = $request->validate([
            'supplier_id' => ['required', 'integer'],
            'reason' => ['required', Rule::in(PurchaseReturn::REASONS)],
            'notes' => ['nullable', 'string', 'max:500'],
            'items' => ['required', 'array', 'min:1', 'max:500'],
            'items.*.batch_id' => ['required', 'integer'],
            'items.*.product_unit_id' => ['nullable', 'integer'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:1000000'],
            'items.*.unit_price' => ['nullable', 'integer', 'min:0'],
        ]);

        return response()->json($this->detail($returns->create($this->branch($request), $data)), 201);
    }

    /**
     * Batches with stock to pick from: `?supplier_id` (batches it supplied first), `?search`,
     * `?expiring_within=` days (includes expired). Costs only with `stock:view-cost`.
     */
    public function batches(Request $request)
    {
        $request->validate([
            'supplier_id' => ['nullable', 'integer'],
            'search' => ['nullable', 'string', 'max:100'],
            'expiring_within' => ['nullable', 'integer', 'min:0', 'max:730'],
            'only_supplier' => ['nullable', 'boolean'],
        ]);
        $canCost = $request->user()->can('stock:view-cost');
        $search = trim((string) $request->input('search'));
        $supplierId = $request->integer('supplier_id') ?: null;

        $racks = BranchProduct::where('branch_id', $this->branch($request)->id)->whereNotNull('rack')->pluck('rack', 'product_id');

        return Batch::with(['product.units' => fn ($q) => $q->where('is_active', true), 'supplier:id,name'])
            ->where('branch_id', $this->branch($request)->id)->where('qty_on_hand', '>', 0)
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->where('batch_no', $search)
                ->orWhereHas('product', fn ($p) => $p->where('name', 'like', "%{$search}%")->orWhere('code', $search))))
            ->when($request->filled('expiring_within'), fn ($q) => $q->whereNotNull('expiry_date')
                ->where('expiry_date', '<=', today()->addDays($request->integer('expiring_within'))->toDateString()))
            ->when($supplierId && $request->boolean('only_supplier'), fn ($q) => $q->where('supplier_id', $supplierId))
            ->when($supplierId, fn ($q) => $q->orderByRaw('supplier_id = ? DESC', [$supplierId]))
            ->orderByRaw('expiry_date IS NULL, expiry_date')->orderBy('id')
            ->paginate(50)
            ->through(fn (Batch $b) => [
                'id' => $b->id,
                'batch_no' => $b->batch_no,
                'expiry_date' => $b->expiry_date?->toDateString(),
                'expired' => $b->isExpired(),
                'qty_on_hand' => $b->qty_on_hand,
                'unit_cost' => $canCost ? (float) $b->unit_cost : null,
                'supplier' => $b->supplier ? ['id' => $b->supplier->id, 'name' => $b->supplier->name] : null,
                'rack' => $racks[$b->product_id] ?? null,
                'product' => [
                    'id' => $b->product->id, 'code' => $b->product->code, 'name' => $b->product->displayName(),
                    'units' => $b->product->units->map(fn ($u) => ['id' => $u->id, 'name' => $u->name, 'multiplier' => $u->multiplier])->values(),
                ],
            ]);
    }

    private function summary(PurchaseReturn $r): array
    {
        return [
            'id' => $r->id,
            'number' => $r->number,
            'supplier' => ['id' => $r->supplier->id, 'name' => $r->supplier->name],
            'reason' => $r->reason,
            'notes' => $r->notes,
            'items' => $r->items_count ?? $r->items->count(),
            'total' => $r->total,
            'created_by' => $r->creator?->name,
            'created_at' => $r->created_at,
        ];
    }

    private function detail(PurchaseReturn $r): array
    {
        $r->load(['supplier', 'creator:id,name', 'items.batch', 'items.product', 'items.unit']);

        return [
            ...$this->summary($r),
            'lines' => $r->items->map(fn (PurchaseReturnItem $i) => [
                'id' => $i->id,
                'product' => ['id' => $i->product->id, 'code' => $i->product->code, 'name' => $i->product->displayName()],
                'batch' => ['id' => $i->batch->id, 'batch_no' => $i->batch->batch_no, 'expiry_date' => $i->batch->expiry_date?->toDateString()],
                'unit' => ['id' => $i->unit->id, 'name' => $i->unit->name, 'multiplier' => $i->unit->multiplier],
                'quantity' => $i->quantity,
                'unit_price' => $i->unit_price,
                'amount' => $i->amount,
            ])->values(),
        ];
    }

    private function branch(Request $request): Branch
    {
        return $request->attributes->get('branch');
    }
}
