<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Services\PurchaseOrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Purchase orders of the active branch 🏬 and the reorder short list. Quantities in the line's unit, money in paisa. */
class PurchaseOrderController extends Controller
{
    public function __construct(private readonly PurchaseOrderService $orders) {}

    /** Paginated, newest first. `?status=open|draft|sent|partial|received|closed|cancelled&supplier_id&search` (number). */
    public function index(Request $request)
    {
        $request->validate([
            'status' => ['nullable', Rule::in(['open', 'draft', 'sent', 'partial', 'received', 'closed', 'cancelled'])],
            'supplier_id' => ['nullable', 'integer'],
            'search' => ['nullable', 'string', 'max:50'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);
        $status = $request->input('status');

        return PurchaseOrder::with(['supplier:id,name', 'creator:id,name', 'items.unit'])
            ->where('branch_id', $this->branch($request)->id)
            ->when($status === 'open', fn ($q) => $q->whereIn('status', PurchaseOrder::OPEN))
            ->when($status && $status !== 'open', fn ($q) => $q->where('status', $status))
            ->when($request->filled('supplier_id'), fn ($q) => $q->where('supplier_id', $request->supplier_id))
            ->when($request->filled('search'), fn ($q) => $q->where('number', 'like', '%'.$request->search.'%'))
            ->orderByDesc('id')
            ->paginate($request->integer('per_page', 25))
            ->through(fn (PurchaseOrder $o) => $this->summary($o));
    }

    /** With items (ordered, received, still due) and the GRNs made against it. */
    public function show(Request $request, PurchaseOrder $purchaseOrder): array
    {
        $this->own($request, $purchaseOrder);

        return $this->detail($purchaseOrder);
    }

    /** `{ supplier_id, expected_date?, notes?, items: [{ product_id, product_unit_id?, quantity, bonus_qty?, unit_cost? }] }` → 201 */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'supplier_id' => ['required', 'integer'],
            ...$this->rules(),
        ]);
        $order = $this->orders->create($this->branch($request), $data['supplier_id'], $data['items'] ?? [], $data);

        return response()->json($this->detail($order), 201);
    }

    /** Same fields, all optional (items replace the list). Only while nothing has been received. */
    public function update(Request $request, PurchaseOrder $purchaseOrder): array
    {
        $this->own($request, $purchaseOrder);
        $data = $request->validate(['supplier_id' => ['sometimes', 'integer'], ...$this->rules()]);

        return $this->detail($this->orders->update($purchaseOrder, $data));
    }

    public function send(Request $request, PurchaseOrder $purchaseOrder): array
    {
        $this->own($request, $purchaseOrder);

        return $this->detail($this->orders->send($purchaseOrder));
    }

    /** Cancels (nothing received) or closes (partly received) the order. */
    public function close(Request $request, PurchaseOrder $purchaseOrder): array
    {
        $this->own($request, $purchaseOrder);

        return $this->detail($this->orders->close($purchaseOrder));
    }

    /**
     * Short list: products at or below their minimum, with the suggested quantity in the purchase
     * pack, stock on order and the preferred supplier. `?supplier_id` (0 = no preferred supplier).
     */
    public function suggestions(Request $request): array
    {
        $request->validate(['supplier_id' => ['nullable', 'integer', 'min:0']]);

        return ['items' => $this->orders->suggestions($this->branch($request), $request->filled('supplier_id') ? $request->integer('supplier_id') : null)];
    }

    /** `{ lines: [{ product_id, supplier_id, product_unit_id?, quantity }] }` → one draft PO per supplier. */
    public function fromSuggestions(Request $request): JsonResponse
    {
        $data = $request->validate([
            'lines' => ['required', 'array', 'min:1', 'max:1000'],
            'lines.*.product_id' => ['required', 'integer'],
            'lines.*.supplier_id' => ['required', 'integer'],
            'lines.*.product_unit_id' => ['nullable', 'integer'],
            'lines.*.quantity' => ['required', 'integer', 'min:1', 'max:1000000'],
        ]);
        $orders = $this->orders->fromSuggestions($this->branch($request), $data['lines']);

        return response()->json(['orders' => $orders->map(fn ($o) => $this->summary($o->load(['supplier', 'items.unit'])))], 201);
    }

    private function rules(): array
    {
        return [
            'expected_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:500'],
            'items' => ['sometimes', 'array', 'max:500'],
            'items.*.product_id' => ['required', 'integer'],
            'items.*.product_unit_id' => ['nullable', 'integer'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:1000000'],
            'items.*.bonus_qty' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'items.*.unit_cost' => ['nullable', 'integer', 'min:0'],
        ];
    }

    private function summary(PurchaseOrder $o): array
    {
        return [
            'id' => $o->id,
            'number' => $o->number,
            'status' => $o->status,
            'supplier' => ['id' => $o->supplier->id, 'name' => $o->supplier->name],
            'expected_date' => $o->expected_date?->toDateString(),
            'items' => $o->items->count(),
            'total' => $o->items->sum(fn ($i) => $i->quantity * ($i->unit_cost ?? 0)),
            'received_lines' => $o->items->filter(fn ($i) => $i->outstanding() === 0)->count(),
            'created_by' => $o->creator?->name,
            'created_at' => $o->created_at,
            'sent_at' => $o->sent_at,
        ];
    }

    private function detail(PurchaseOrder $o): array
    {
        $o->load(['supplier', 'creator:id,name', 'items.unit', 'items.product.units', 'grns' => fn ($q) => $q->orderBy('id')]);

        return [
            ...$this->summary($o),
            'notes' => $o->notes,
            'supplier' => ['id' => $o->supplier->id, 'name' => $o->supplier->name, 'phone' => $o->supplier->phone, 'address' => $o->supplier->address],
            'lines' => $o->items->map(fn (PurchaseOrderItem $i) => [
                'id' => $i->id,
                'product' => [
                    'id' => $i->product->id, 'code' => $i->product->code, 'name' => $i->product->displayName(),
                    'units' => $i->product->units->where('is_active', true)->map(fn ($u) => ['id' => $u->id, 'name' => $u->name, 'multiplier' => $u->multiplier])->values(),
                ],
                'unit' => ['id' => $i->unit->id, 'name' => $i->unit->name, 'multiplier' => $i->unit->multiplier],
                'quantity' => $i->quantity,
                'bonus_qty' => $i->bonus_qty,
                'unit_cost' => $i->unit_cost,
                'received_base' => $i->received_qty,
                'outstanding_base' => $i->outstanding(),
            ])->values(),
            'grns' => $o->grns->map(fn ($g) => ['id' => $g->id, 'number' => $g->number, 'status' => $g->status, 'total' => $g->total, 'created_at' => $g->created_at])->values(),
        ];
    }

    private function own(Request $request, PurchaseOrder $order): void
    {
        abort_if($order->branch_id !== $this->branch($request)->id, 404);
    }

    private function branch(Request $request): Branch
    {
        return $request->attributes->get('branch');
    }
}
