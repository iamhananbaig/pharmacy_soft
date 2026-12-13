<?php

namespace App\Services;

use App\Exceptions\BusinessRuleException;
use App\Models\Branch;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Support\Activity;
use App\Support\Sequence;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Purchase orders of a branch and the reorder suggestions ("short list") they come from.
 *
 * Items: `[{ product_id, product_unit_id? (default: purchase pack), quantity, bonus_qty?,
 * unit_cost? (paisa per unit; default: the supplier's last price) }]`.
 */
class PurchaseOrderService
{
    public function create(Branch $branch, int $supplierId, array $items, array $header = []): PurchaseOrder
    {
        $supplier = $this->activeSupplier($supplierId);

        return DB::transaction(function () use ($branch, $supplier, $items, $header) {
            $order = PurchaseOrder::create([
                'branch_id' => $branch->id,
                'supplier_id' => $supplier->id,
                'number' => Sequence::document('PO', $branch),
                'expected_date' => $header['expected_date'] ?? null,
                'notes' => $header['notes'] ?? null,
                'created_by' => auth()->id(),
            ]);
            $this->replaceItems($order, $items);
            Activity::log('purchase-order.created', "Created {$order->number} for {$supplier->name}", $order);

            return $order;
        });
    }

    /** Header and items of an order nothing has been received on yet. */
    public function update(PurchaseOrder $order, array $data): PurchaseOrder
    {
        return DB::transaction(function () use ($order, $data) {
            $order = PurchaseOrder::whereKey($order->id)->lockForUpdate()->firstOrFail();
            if (! in_array($order->status, ['draft', 'sent'], true) || $order->items()->where('received_qty', '>', 0)->exists()) {
                throw new BusinessRuleException("{$order->number} is {$order->status} and can no longer be changed.");
            }
            $before = $this->snapshot($order);
            if (isset($data['supplier_id']) && $data['supplier_id'] !== $order->supplier_id) {
                $order->supplier_id = $this->activeSupplier($data['supplier_id'])->id;
            }
            $order->fill(array_intersect_key($data, array_flip(['expected_date', 'notes'])))->save();
            if (array_key_exists('items', $data)) {
                $this->replaceItems($order, $data['items']);
            }
            $after = $this->snapshot($order->refresh());
            if ($before != $after) {
                Activity::log('purchase-order.updated', "Changed {$order->number}".($order->status === 'sent' ? ' (already sent)' : ''), $order, compact('before', 'after'));
            }

            return $order;
        });
    }

    /** What an edit can change: supplier, expected date, notes and the lines (unit, qty, price). */
    private function snapshot(PurchaseOrder $order): array
    {
        return [
            ...$order->only(['supplier_id', 'expected_date', 'notes']),
            'items' => $order->items()->orderBy('id')->get()->map(fn ($i) => array_intersect_key($i->toArray(), array_flip(['product_id', 'product_unit_id', 'quantity', 'unit_cost', 'bonus_qty'])))->values()->all(),
        ];
    }

    /** draft → sent (the order went to the supplier). */
    public function send(PurchaseOrder $order): PurchaseOrder
    {
        if ($order->status !== 'draft') {
            throw new BusinessRuleException("{$order->number} is already {$order->status}.");
        }
        if (! $order->items()->exists()) {
            throw new BusinessRuleException('Add items before sending the order.');
        }
        $order->update(['status' => 'sent', 'sent_at' => now()]);
        Activity::log('purchase-order.sent', "Sent {$order->number}", $order);

        return $order;
    }

    /** Nothing received → cancelled; partly received → closed (the rest won't come). */
    public function close(PurchaseOrder $order): PurchaseOrder
    {
        return DB::transaction(function () use ($order) {
            $order = PurchaseOrder::whereKey($order->id)->lockForUpdate()->firstOrFail();
            if (! in_array($order->status, PurchaseOrder::OPEN, true)) {
                throw new BusinessRuleException("{$order->number} is already {$order->status}.");
            }
            if ($order->grns()->where('status', 'draft')->exists()) {
                throw new BusinessRuleException('A goods-received draft is open for this order. Post or delete it first.');
            }
            $received = $order->items()->where('received_qty', '>', 0)->exists();
            $order->update(['status' => $received ? 'closed' : 'cancelled']);
            Activity::log($received ? 'purchase-order.closed' : 'purchase-order.cancelled', ($received ? 'Closed ' : 'Cancelled ').$order->number, $order);

            return $order;
        });
    }

    /** After a GRN is posted or reversed: draft / sent / partial / received from what has arrived. */
    public function refreshStatus(PurchaseOrder $order): void
    {
        if (! in_array($order->status, [...PurchaseOrder::OPEN, 'received'], true)) {
            return; // closed / cancelled stay so
        }
        $items = $order->items()->with('unit')->get();
        $any = $items->contains(fn ($i) => $i->received_qty > 0);
        $all = $items->isNotEmpty() && $items->every(fn ($i) => $i->outstanding() === 0);
        $status = $all ? 'received' : ($any ? 'partial' : ($order->sent_at ? 'sent' : 'draft'));
        if ($status !== $order->status) {
            $order->update(['status' => $status]);
        }
    }

    /**
     * Products at or below their minimum here, with how much to order:
     * `(max_stock or 2 × min_stock) − sellable − on order`, rounded up to whole purchase packs.
     * `$supplierId`: only products whose preferred supplier it is (0 = no preferred supplier).
     *
     * @return Collection<int, array>
     */
    public function suggestions(Branch $branch, ?int $supplierId = null): Collection
    {
        $today = today()->toDateString();
        $stock = DB::table('batches')->where('branch_id', $branch->id)->groupBy('product_id')->select('product_id')
            ->selectRaw('SUM(CASE WHEN expiry_date IS NULL OR expiry_date >= ? THEN qty_on_hand ELSE 0 END) as sellable', [$today]);
        $onOrder = $this->onOrderQuery($branch);

        $rows = DB::table('branch_products as bp')
            ->join('products as p', 'p.id', '=', 'bp.product_id')
            ->leftJoinSub($stock, 's', 's.product_id', '=', 'bp.product_id')
            ->leftJoinSub($onOrder, 'o', 'o.product_id', '=', 'bp.product_id')
            ->leftJoin('supplier_products as sp', fn ($j) => $j->on('sp.product_id', '=', 'bp.product_id')->where('sp.is_preferred', true))
            ->leftJoin('suppliers as sup', 'sup.id', '=', 'sp.supplier_id')
            ->where('bp.branch_id', $branch->id)->where('bp.min_stock', '>', 0)->where('p.is_active', true)
            ->whereRaw('COALESCE(s.sellable, 0) <= bp.min_stock')
            ->when($supplierId !== null, fn ($q) => $supplierId === 0 ? $q->whereNull('sp.supplier_id') : $q->where('sp.supplier_id', $supplierId))
            ->orderBy('sup.name')->orderBy('p.name')
            ->select('bp.product_id', 'bp.min_stock', 'bp.max_stock', 'sp.supplier_id', 'sup.name as supplier_name', 'sp.last_cost')
            ->selectRaw('COALESCE(s.sellable, 0) as sellable, COALESCE(o.on_order, 0) as on_order')
            ->get();

        // Products without a minimum level are judged by what they sold in the last 30 days:
        // below two weeks of sales (stock + on order) → order up to a month of sales.
        $sold = DB::table('sale_items as si')->join('sales as sa', 'sa.id', '=', 'si.sale_id')
            ->where('sa.branch_id', $branch->id)->whereNull('sa.voided_at')->where('sa.created_at', '>=', now()->subDays(30))
            ->groupBy('si.product_id')->selectRaw('si.product_id, SUM(si.base_qty - si.returned_qty) as sold')
            ->havingRaw('SUM(si.base_qty - si.returned_qty) > 0')->pluck('sold', 'product_id');
        $withLevel = DB::table('branch_products')->where('branch_id', $branch->id)->where('min_stock', '>', 0)->pluck('product_id')->flip();
        $velocityIds = $sold->keys()->reject(fn ($id) => isset($withLevel[$id]))->values();
        if ($velocityIds->isNotEmpty()) {
            $stockNow = DB::table('batches')->where('branch_id', $branch->id)->whereIn('product_id', $velocityIds)
                ->where(fn ($q) => $q->whereNull('expiry_date')->orWhere('expiry_date', '>=', $today))
                ->groupBy('product_id')->selectRaw('product_id, SUM(qty_on_hand) as q')->pluck('q', 'product_id');
            $ordered = DB::query()->fromSub($onOrder, 'o')->whereIn('product_id', $velocityIds)->pluck('on_order', 'product_id');
            $preferred = DB::table('supplier_products as sp')->join('suppliers as sup', 'sup.id', '=', 'sp.supplier_id')
                ->whereIn('sp.product_id', $velocityIds)->where('sp.is_preferred', true)
                ->select('sp.product_id', 'sp.supplier_id', 'sup.name as supplier_name', 'sp.last_cost')->get()->keyBy('product_id');
            foreach ($velocityIds as $id) {
                $have = (int) ($stockNow[$id] ?? 0) + (int) ($ordered[$id] ?? 0);
                $perDay = (int) $sold[$id] / 30;
                $sp = $preferred[$id] ?? null;
                if ($have >= $perDay * 14 || ($supplierId !== null && ($supplierId === 0 ? $sp !== null : $sp?->supplier_id != $supplierId))) {
                    continue;
                }
                $rows->push((object) [
                    'product_id' => $id, 'min_stock' => 0, 'max_stock' => (int) $sold[$id], 'sold_30d' => (int) $sold[$id],
                    'supplier_id' => $sp?->supplier_id, 'supplier_name' => $sp?->supplier_name, 'last_cost' => $sp?->last_cost,
                    'sellable' => (int) ($stockNow[$id] ?? 0), 'on_order' => (int) ($ordered[$id] ?? 0),
                ]);
            }
        }

        $products = Product::with(['units' => fn ($q) => $q->where('is_active', true)])->whereIn('id', $rows->pluck('product_id'))->where('is_active', true)->get()->keyBy('id');

        return $rows->map(function ($r) use ($products) {
            $product = $products[$r->product_id] ?? null;
            if (! $product) {
                return null;
            }
            $unit = $this->purchaseUnit($product);
            $target = $r->max_stock !== null && $r->max_stock > 0 ? (int) $r->max_stock : 2 * (int) $r->min_stock;
            $need = $target - (int) $r->sellable - (int) $r->on_order;
            if ($need <= 0) {
                return null;
            }

            return [
                'product_id' => $product->id,
                'code' => $product->code,
                'name' => $product->displayName(),
                'units' => $product->units->map(fn ($u) => ['id' => $u->id, 'name' => $u->name, 'multiplier' => $u->multiplier, 'is_purchase_unit' => $u->is_purchase_unit])->values(),
                'sellable' => (int) $r->sellable,
                'on_order' => (int) $r->on_order,
                'min_stock' => (int) $r->min_stock,
                'max_stock' => $r->max_stock !== null ? (int) $r->max_stock : null,
                // Why it is here: below its minimum level, or (no level set) selling faster than stock lasts.
                'reason' => isset($r->sold_30d) ? 'selling' : 'min_level',
                'sold_30d' => $r->sold_30d ?? null,
                'need' => $need,
                'product_unit_id' => $unit->id,
                'quantity' => (int) ceil($need / $unit->multiplier),
                'supplier' => $r->supplier_id ? ['id' => (int) $r->supplier_id, 'name' => $r->supplier_name] : null,
                'unit_cost' => $r->last_cost !== null ? (int) round((float) $r->last_cost * $unit->multiplier) : null,
            ];
        })->filter()->values();
    }

    /**
     * One draft order per supplier from picked suggestion lines:
     * `[{ product_id, supplier_id, product_unit_id?, quantity }]`.
     *
     * @return Collection<int, PurchaseOrder>
     */
    public function fromSuggestions(Branch $branch, array $lines): Collection
    {
        return DB::transaction(fn () => collect($lines)->groupBy('supplier_id')
            ->map(fn ($items, $supplierId) => $this->create($branch, (int) $supplierId, $items->all()))
            ->values());
    }

    /** Base units still expected on open orders, per product. */
    public function onOrderQuery(Branch $branch): Builder
    {
        return DB::table('purchase_order_items as i')
            ->join('purchase_orders as o', 'o.id', '=', 'i.purchase_order_id')
            ->join('product_units as u', 'u.id', '=', 'i.product_unit_id')
            ->where('o.branch_id', $branch->id)->whereIn('o.status', PurchaseOrder::OPEN)
            ->groupBy('i.product_id')->select('i.product_id')
            ->selectRaw('SUM(GREATEST(CAST(i.quantity * u.multiplier AS SIGNED) - CAST(i.received_qty AS SIGNED), 0)) as on_order');
    }

    /** Trade price per `$unit` the supplier last charged, or null. */
    public function lastCost(int $supplierId, int $productId, ProductUnit $unit): ?array
    {
        $sp = SupplierProduct::where('supplier_id', $supplierId)->where('product_id', $productId)->first();
        if (! $sp || $sp->last_cost === null) {
            return null;
        }

        return ['unit_cost' => (int) round((float) $sp->last_cost * $unit->multiplier), 'discount_percent' => (float) ($sp->last_discount_percent ?? 0)];
    }

    public function purchaseUnit(Product $product): ProductUnit
    {
        $units = $product->relationLoaded('units') ? $product->units->where('is_active', true) : $product->units()->where('is_active', true)->get();

        return $units->firstWhere('is_purchase_unit', true) ?? $units->sortByDesc('multiplier')->first();
    }

    private function replaceItems(PurchaseOrder $order, array $items): void
    {
        $order->items()->delete();
        $seen = [];
        foreach ($items as $item) {
            $product = Product::with('units')->where('is_active', true)->find($item['product_id'] ?? 0)
                ?? throw new BusinessRuleException('A product on the order was not found or is inactive.');
            $unit = isset($item['product_unit_id'])
                ? $product->units->where('is_active', true)->firstWhere('id', (int) $item['product_unit_id'])
                : $this->purchaseUnit($product);
            if (! $unit) {
                throw new BusinessRuleException("{$product->displayName()}: that unit doesn't belong to the product.");
            }
            if (isset($seen[$unit->id])) {
                throw new BusinessRuleException("{$product->displayName()} ({$unit->name}) is on the order twice.");
            }
            $seen[$unit->id] = true;
            $qty = (int) ($item['quantity'] ?? 0);
            if ($qty <= 0) {
                throw new BusinessRuleException("{$product->displayName()}: quantity must be at least 1.");
            }
            $order->items()->create([
                'product_id' => $product->id,
                'product_unit_id' => $unit->id,
                'quantity' => $qty,
                'bonus_qty' => (int) ($item['bonus_qty'] ?? 0),
                'unit_cost' => array_key_exists('unit_cost', $item) ? $item['unit_cost'] : $this->lastCost($order->supplier_id, $product->id, $unit)['unit_cost'] ?? null,
            ]);
        }
    }

    private function activeSupplier(int $id): Supplier
    {
        $supplier = Supplier::find($id);
        if (! $supplier || ! $supplier->is_active) {
            throw new BusinessRuleException('Supplier not found or inactive.');
        }
        if (! $supplier->for_goods) {
            throw new BusinessRuleException("{$supplier->name} is set up for expenses only, not goods.");
        }

        return $supplier;
    }
}
