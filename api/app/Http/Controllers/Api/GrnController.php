<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Grn;
use App\Models\GrnAssetItem;
use App\Models\GrnItem;
use App\Models\Product;
use App\Models\SaleItem;
use App\Models\SupplierProduct;
use App\Services\FixedAssets;
use App\Services\GrnService;
use App\Services\StockService;
use App\Support\Activity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Goods received (GRN) in the active branch 🏬. Quantities in the line's unit; costs and MRP
 * in paisa per that unit. Every change to a draft returns the whole GRN with its problems.
 */
class GrnController extends Controller
{
    public function __construct(private readonly GrnService $grns) {}

    /**
     * Paginated, newest first. `?status=draft|posted|reversed|not_invoiced&supplier_id&search`
     * (GRN or invoice no.). `not_invoiced` (alias `invoice_pending`) = posted, no supplier invoice posted against it yet.
     */
    public function index(Request $request)
    {
        $request->validate([
            'status' => ['nullable', Rule::in(['draft', 'posted', 'reversed', 'not_invoiced', 'invoice_pending'])],
            'supplier_id' => ['nullable', 'integer'],
            'search' => ['nullable', 'string', 'max:50'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        $notInvoiced = in_array($request->status, ['not_invoiced', 'invoice_pending'], true);

        return Grn::with(['supplier:id,name', 'creator:id,name', 'purchaseOrder:id,number', 'items.unit', 'branch:id,code,name', 'invoice'])
            ->where('branch_id', $this->branch($request)->id)
            ->when($notInvoiced, fn ($q) => $q->where('status', 'posted')->whereDoesntHave('invoice'))
            ->when($request->filled('status') && ! $notInvoiced, fn ($q) => $q->where('status', $request->status))
            ->when($request->filled('supplier_id'), fn ($q) => $q->where('supplier_id', $request->supplier_id))
            ->when($request->filled('search'), fn ($q) => $q->where(fn ($q) => $q
                ->where('number', 'like', '%'.$request->search.'%')->orWhere('supplier_invoice_no', 'like', '%'.$request->search.'%')
                ->orWhereHas('invoice', fn ($i) => $i->where('invoice_no', 'like', '%'.$request->search.'%'))))
            ->orderByDesc('id')
            ->paginate($request->integer('per_page', 25))
            ->through(fn (Grn $g) => $this->summary($g));
    }

    /** `{ supplier_id | purchase_order_id, kind?: stock|asset, supplier_invoice_no?, invoice_date?, notes? }` → 201 draft (lines copied from the PO). */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'supplier_id' => ['required_without:purchase_order_id', 'nullable', 'integer'],
            'purchase_order_id' => ['nullable', 'integer'],
            'kind' => ['nullable', Rule::in(['stock', 'asset'])],
            'supplier_invoice_no' => ['nullable', 'string', 'max:50'],
            'invoice_date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);
        $grn = $this->grns->create($this->branch($request), $data);

        return response()->json($this->detail($grn), 201);
    }

    public function show(Request $request, Grn $grn): array
    {
        $this->own($request, $grn);

        return $this->detail($grn);
    }

    /** Header of a draft: `{ supplier_id?, supplier_invoice_no?, invoice_date?, discount?, other_charges?, notes? }` */
    public function update(Request $request, Grn $grn): array
    {
        $this->own($request, $grn);
        $data = $request->validate([
            'supplier_id' => ['sometimes', 'integer'],
            'supplier_invoice_no' => ['sometimes', 'nullable', 'string', 'max:50'],
            'invoice_date' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'discount' => ['sometimes', 'integer', 'min:0'],
            'other_charges' => ['sometimes', 'integer', 'min:0'],
            'to_shelf' => ['sometimes', 'boolean'], // straight onto the shelf, not the back store
            'notes' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);
        // Advance tax is entered on the supplier invoice now (the accountant); 0 is still accepted.
        if (($data['other_charges'] ?? 0) > 0) {
            throw new BusinessRuleException('Advance tax goes on the supplier’s invoice now — the accountant enters it in Supplier invoices.', ['other_charges' => ['Enter it on the invoice.']]);
        }
        if (array_key_exists('supplier_invoice_no', $data)) {
            $data['supplier_invoice_no'] = trim((string) $data['supplier_invoice_no']) ?: null;
        }

        return $this->detail($this->grns->updateHeader($grn, $data));
    }

    /**
     * Scan or add a line: `{ code? | product_id?, product_unit_id?, quantity?, bonus_qty?, batch_no?, expiry?,
     * unit_cost?, discount_percent?, mrp? }` → `{ grn, item_id, merged }`. Without `quantity` it's a
     * scan: the same pack + batch adds 1. Unknown code → 404 `{ message, barcode, gs1 }`.
     */
    public function addItem(Request $request, Grn $grn): JsonResponse
    {
        $this->own($request, $grn);
        if ($grn->kind === 'asset') {
            throw new BusinessRuleException('A fixed-asset GRN takes asset lines, not products.');
        }
        $result = $this->grns->addItem($grn, $this->branch($request), $request->validate([
            'code' => ['required_without:product_id', 'nullable', 'string', 'max:120'],
            'product_id' => ['required_without:code', 'nullable', 'integer'],
            'product_unit_id' => ['nullable', 'integer'],
            'quantity' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'bonus_qty' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'batch_no' => ['nullable', 'string', 'max:50'],
            'expiry' => ['nullable', 'string', 'max:30'],
            'unit_cost' => ['nullable', 'integer', 'min:0'],
            'discount_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'mrp' => ['nullable', 'integer', 'min:0'],
        ]));

        return response()->json(['grn' => $this->detail($grn->refresh()), 'item_id' => $result['item']->id, 'merged' => $result['merged']], $result['merged'] ? 200 : 201);
    }

    /** `{ product_unit_id?, batch_no?, expiry? (text; '' clears), quantity?, bonus_qty?, unit_cost?, discount_percent?, mrp? }` */
    public function updateItem(Request $request, Grn $grn, GrnItem $item): array
    {
        $this->own($request, $grn, $item);
        $this->grns->updateItem($item, $request->validate([
            'product_unit_id' => ['sometimes', 'integer'],
            'batch_no' => ['sometimes', 'nullable', 'string', 'max:50'],
            'expiry' => ['sometimes', 'nullable', 'string', 'max:30'],
            'quantity' => ['sometimes', 'integer', 'min:0', 'max:1000000'],
            'bonus_qty' => ['sometimes', 'integer', 'min:0', 'max:1000000'],
            'unit_cost' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'discount_percent' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'mrp' => ['sometimes', 'nullable', 'integer', 'min:0'],
        ]));

        return $this->detail($grn->refresh());
    }

    /** Another batch of this line: `{ quantity }` packs move to a new line (0 = an empty one). */
    public function splitItem(Request $request, Grn $grn, GrnItem $item): array
    {
        $this->own($request, $grn, $item);
        $qty = $request->validate(['quantity' => ['required', 'integer', 'min:0', 'max:1000000']])['quantity'];
        $this->grns->splitItem($item, $qty);

        return $this->detail($grn->refresh());
    }

    public function deleteItem(Request $request, Grn $grn, GrnItem $item): array
    {
        $this->own($request, $grn, $item);
        $this->grns->deleteItem($item);

        return $this->detail($grn->refresh());
    }

    /**
     * The supplier's invoice arrived after the goods: `{ supplier_invoice_no, invoice_date? }` on a
     * posted GRN. Stock, costs and the amount owed stay as posted. → detail + `notice` when the
     * same invoice no. is already on another GRN of this supplier.
     */
    public function invoice(Request $request, Grn $grn): array
    {
        $this->own($request, $grn);
        $data = $request->validate([
            'supplier_invoice_no' => ['required', 'string', 'max:50'],
            'invoice_date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
        ]);
        if ($grn->status !== 'posted') {
            throw new BusinessRuleException($grn->status === 'draft' ? 'Enter the invoice on the draft itself.' : 'This GRN was reversed.');
        }
        $data['supplier_invoice_no'] = trim($data['supplier_invoice_no']);
        $before = $grn->only(['supplier_invoice_no', 'invoice_date']);
        $grn->update(['supplier_invoice_no' => $data['supplier_invoice_no'], 'invoice_date' => $data['invoice_date'] ?? $grn->invoice_date]);
        Activity::log('grn.invoice', "{$grn->number}: supplier invoice {$grn->supplier_invoice_no} entered", $grn,
            Activity::diff(['supplier_invoice_no' => $before['supplier_invoice_no'], 'invoice_date' => $before['invoice_date']?->toDateString()],
                ['supplier_invoice_no' => $grn->supplier_invoice_no, 'invoice_date' => $grn->invoice_date?->toDateString()]));
        $others = Grn::where('supplier_id', $grn->supplier_id)->where('supplier_invoice_no', $grn->supplier_invoice_no)
            ->where('status', 'posted')->where('id', '!=', $grn->id)->pluck('number');

        return [
            ...$this->detail($grn->refresh()),
            'notice' => $others->isNotEmpty() ? "Invoice {$grn->supplier_invoice_no} is also on ".$others->join(', ').' — fine if it covers both deliveries.' : null,
        ];
    }

    /** Throw away a draft. */
    public function destroy(Request $request, Grn $grn)
    {
        $this->own($request, $grn);
        if ($grn->status !== 'draft') {
            throw new BusinessRuleException('Only drafts can be deleted. Reverse a posted GRN instead.');
        }
        $grn->load('supplier:id,name')->loadCount('items');
        Activity::log('grn.draft-deleted', "Deleted draft {$grn->number} ({$grn->supplier?->name}, {$grn->items_count} lines".($grn->supplier_invoice_no ? ", invoice {$grn->supplier_invoice_no}" : '').')', null,
            ['before' => $grn->only(['id', 'number', 'supplier_id', 'supplier_invoice_no', 'total'])]);
        $grn->delete();

        return response()->noContent();
    }

    public function post(Request $request, Grn $grn, StockService $stock): array
    {
        $this->own($request, $grn);

        return $this->detail($this->grns->post($grn, $this->branch($request), $stock));
    }

    /** `{ reason }` — only while its stock is untouched. */
    public function reverse(Request $request, Grn $grn, StockService $stock): array
    {
        $this->own($request, $grn);
        $reason = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:200']])['reason'];

        return $this->detail($this->grns->reverse($grn, $this->branch($request), $stock, trim($reason)));
    }

    /**
     * Item history of a product in this branch: the last 20 received lines, the last 20
     * sales and every supplier's last price. Costs only with `stock:view-cost`.
     */
    public function productHistory(Request $request, Product $product): array
    {
        $canCost = $request->user()->can('stock:view-cost');
        $lines = GrnItem::with(['grn.supplier:id,name', 'unit:id,name,multiplier'])
            ->where('product_id', $product->id)
            ->whereHas('grn', fn ($q) => $q->where('branch_id', $this->branch($request)->id)->where('status', 'posted'))
            ->orderByDesc('id')->limit(20)->get();

        return [
            'purchases' => $lines->map(fn (GrnItem $i) => [
                'grn_id' => $i->grn_id,
                'number' => $i->grn->number,
                'date' => ($i->grn->invoice_date ?? $i->grn->posted_at)?->toDateString(),
                'supplier' => $i->grn->supplier->name,
                'unit' => $i->unit->name,
                'multiplier' => $i->unit->multiplier,
                'quantity' => $i->quantity,
                'bonus_qty' => $i->bonus_qty,
                'unit_cost' => $canCost ? $i->unit_cost : null,
                'discount_percent' => $canCost ? (float) $i->discount_percent : null,
                'base_cost' => $canCost ? (float) $i->base_cost : null,
                'mrp' => $i->mrp,
                'batch_no' => $i->batch_no,
                'expiry_date' => $i->expiry_date?->toDateString(),
            ])->values(),
            'sales' => SaleItem::with(['sale:id,number,created_at,customer_id,patient_name,voided_at', 'sale.customer:id,name', 'unit:id,name'])
                ->where('product_id', $product->id)
                ->whereHas('sale', fn ($q) => $q->where('branch_id', $this->branch($request)->id)->whereNull('voided_at'))
                ->orderByDesc('id')->limit(20)->get()
                ->map(fn (SaleItem $i) => [
                    'sale_id' => $i->sale_id,
                    'number' => $i->sale->number,
                    'date' => $i->sale->created_at,
                    'customer' => $i->sale->customer?->name ?? $i->sale->patient_name,
                    'quantity' => $i->quantity,
                    'unit' => $i->unit->name,
                    'unit_price' => $i->unit_price,
                    'discount_percent' => (float) $i->discount_percent,
                    'returned_qty' => $i->returned_qty,
                ])->values(),
            'suppliers' => SupplierProduct::with('supplier:id,name,is_active')->where('product_id', $product->id)
                ->orderByDesc('is_preferred')->orderByDesc('last_received_at')->get()
                ->map(fn (SupplierProduct $sp) => [
                    'supplier' => ['id' => $sp->supplier->id, 'name' => $sp->supplier->name, 'is_active' => $sp->supplier->is_active],
                    'supplier_sku' => $sp->supplier_sku,
                    'last_cost' => $canCost && $sp->last_cost !== null ? (float) $sp->last_cost : null,
                    'last_discount_percent' => $canCost && $sp->last_discount_percent !== null ? (float) $sp->last_discount_percent : null,
                    'last_received_at' => $sp->last_received_at?->toDateString(),
                    'is_preferred' => $sp->is_preferred,
                ])->values(),
        ];
    }

    private function summary(Grn $g): array
    {
        $totals = $g->status === 'draft' ? $this->grns->totals($g) : null;

        return [
            'id' => $g->id,
            'number' => $g->number,
            // Shown as a tag beside the number (GRN numbers don't carry the branch).
            'branch' => $g->branch ? ['id' => $g->branch->id, 'code' => $g->branch->code, 'name' => $g->branch->name] : null,
            'status' => $g->status,
            'kind' => $g->kind ?? 'stock',
            'to_shelf' => (bool) $g->to_shelf,
            'supplier' => ['id' => $g->supplier->id, 'name' => $g->supplier->name],
            'purchase_order' => $g->purchaseOrder ? ['id' => $g->purchaseOrder->id, 'number' => $g->purchaseOrder->number] : null,
            // Typed on the GRN before invoices were posted separately (kept for reference).
            'supplier_invoice_no' => $g->supplier_invoice_no,
            'invoice_date' => $g->invoice_date?->toDateString(),
            // The supplier's invoice the accountant posted against it.
            'invoice' => $g->invoice ? ['id' => $g->invoice->id, 'invoice_no' => $g->invoice->invoice_no, 'invoice_date' => $g->invoice->invoice_date->toDateString(), 'amount' => $g->invoice->amount] : null,
            // Goods received, no invoice posted against it yet.
            'invoice_pending' => $g->status === 'posted' && ! $g->invoice,
            'items' => $g->items->count(),
            'total' => $totals['total'] ?? $g->total,
            'created_by' => $g->creator?->name,
            'created_at' => $g->created_at,
            'posted_at' => $g->posted_at,
            'reversed_at' => $g->reversed_at,
        ];
    }

    /** A line of a fixed-asset GRN: `{ description, asset_category_id, quantity, unit_cost, serial_no?, location? }` (new or `{item}` changed). */
    public function saveAssetItem(Request $request, Grn $grn, ?GrnAssetItem $item = null): array
    {
        $this->own($request, $grn);
        abort_if($item && $item->grn_id !== $grn->id, 404);
        $req = $item ? 'sometimes' : 'required';
        $data = $request->validate([
            'description' => [$req, 'string', 'min:2', 'max:200'],
            'asset_category_id' => [$req, 'integer', 'exists:asset_categories,id'],
            'quantity' => [$req, 'integer', 'min:1', 'max:1000'],
            'unit_cost' => [$req, 'integer', 'min:1'],
            'serial_no' => ['sometimes', 'nullable', 'string', 'max:100'],
            'location' => ['sometimes', 'nullable', 'string', 'max:100'],
        ]);
        app(FixedAssets::class)->saveItem($grn, $data, $item);

        return $this->detail($grn->refresh());
    }

    public function updateAssetItem(Request $request, Grn $grn, GrnAssetItem $item): array
    {
        return $this->saveAssetItem($request, $grn, $item);
    }

    public function deleteAssetItem(Request $request, Grn $grn, GrnAssetItem $item): array
    {
        $this->own($request, $grn);
        abort_if($item->grn_id !== $grn->id || $grn->status !== 'draft', 404);
        $item->delete();

        return $this->detail($grn->refresh());
    }

    private function detail(Grn $g): array
    {
        $g->load(['supplier', 'creator:id,name', 'poster:id,name', 'purchaseOrder:id,number', 'items.unit', 'items.product.units']);
        $issues = $g->status === 'draft' ? $this->grns->issues($g) : [];
        $prices = $this->grns->priceChecks($g);
        $racks = DB::table('branch_products')->where('branch_id', $g->branch_id)->whereIn('product_id', $g->items->pluck('product_id'))->pluck('rack', 'product_id');

        return [
            ...$this->summary($g),
            'notes' => $g->notes,
            'posted_by' => $g->poster?->name,
            ...$this->grns->totals($g),
            'asset_items' => $g->kind === 'asset' ? $g->assetItems()->with('category:id,name')->get()->map(fn ($i) => [
                'id' => $i->id, 'description' => $i->description, 'category' => ['id' => $i->asset_category_id, 'name' => $i->category?->name],
                'quantity' => $i->quantity, 'unit_cost' => $i->unit_cost, 'serial_no' => $i->serial_no, 'location' => $i->location, 'amount' => $i->quantity * $i->unit_cost,
            ])->values() : [],
            'errors' => $issues[0]['errors'] ?? [],
            'warnings' => $issues[0]['warnings'] ?? [],
            'lines' => $g->items->map(fn (GrnItem $i) => [
                'id' => $i->id,
                'product' => [
                    'id' => $i->product->id, 'code' => $i->product->code, 'name' => $i->product->displayName(),
                    'units' => $i->product->units->where('is_active', true)->map(fn ($u) => ['id' => $u->id, 'name' => $u->name, 'multiplier' => $u->multiplier])->values(),
                ],
                'unit' => ['id' => $i->unit->id, 'name' => $i->unit->name, 'multiplier' => $i->unit->multiplier],
                'purchase_order_item_id' => $i->purchase_order_item_id,
                'batch_no' => $i->batch_no,
                'expiry_date' => $i->expiry_date?->toDateString(),
                'quantity' => $i->quantity,
                'bonus_qty' => $i->bonus_qty,
                'unit_cost' => $i->unit_cost,
                'discount_percent' => (float) $i->discount_percent,
                'mrp' => $i->mrp,
                'amount' => $i->amount(),
                'base_cost' => $i->base_cost !== null ? (float) $i->base_cost : null,
                'batch_id' => $i->batch_id,
                'rack' => $racks[$i->product_id] ?? null,
                // Selling price of this pack here vs the new MRP / cost (see GrnService::priceChecks).
                'selling' => $prices[$i->id] ?? null,
                'errors' => $issues[$i->id]['errors'] ?? [],
                'warnings' => $issues[$i->id]['warnings'] ?? [],
            ])->values(),
        ];
    }

    private function own(Request $request, Grn $grn, ?GrnItem $item = null): void
    {
        abort_if($grn->branch_id !== $this->branch($request)->id || ($item && $item->grn_id !== $grn->id), 404);
    }

    private function branch(Request $request): Branch
    {
        return $request->attributes->get('branch');
    }
}
