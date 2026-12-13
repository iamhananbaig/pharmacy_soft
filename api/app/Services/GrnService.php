<?php

namespace App\Services;

use App\Exceptions\BusinessRuleException;
use App\Models\Batch;
use App\Models\Branch;
use App\Models\Grn;
use App\Models\GrnItem;
use App\Models\PriceList;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\Setting;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\SupplierProduct;
use App\Support\Activity;
use App\Support\Barcode;
use App\Support\ExpiryDate;
use App\Support\Gs1;
use App\Support\Sequence;
use App\Support\SupplierLedger;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;

/**
 * Receiving goods. A GRN is a draft on the server (scan or type lines, come back later)
 * until it is posted: then every line becomes stock (StockService::receive), the PO's
 * received quantities move, the supplier's last prices are remembered and the payable goes
 * to the supplier ledger — all in one transaction.
 *
 * Cost of a line per base unit = (paid qty × trade price − line discount − its share of the
 * invoice discount) ÷ (paid + bonus units). Free units therefore lower the unit cost.
 */
class GrnService
{
    public function __construct(
        private readonly ProductFinder $finder,
        private readonly PurchaseOrderService $orders,
        private readonly PricingService $pricing,
    ) {}

    /**
     * Selling price of each line's pack at this branch next to what the line says: the MRP
     * printed on the new stock and its cost. `status`: `mrp_differs` (the shop sells at
     * another price than the new MRP), `below_cost` (selling price not above the cost),
     * `no_price`, or null. → item id → `{ price, price_list_id, source, derived, mrp, cost, status }`.
     *
     * @return array<int, array>
     */
    public function priceChecks(Grn $grn): array
    {
        $grn->loadMissing(['items.unit', 'branch']);
        $units = $grn->items->pluck('unit')->unique('id')->values();
        $prices = $this->pricing->resolveMany($units, $grn->branch);
        $mainId = PriceList::main()->id;
        $out = [];
        foreach ($grn->items as $item) {
            $p = $prices[$item->product_unit_id] ?? null;
            $price = $p['price'] ?? null;
            // Real cost of one pack after the line discount (bonus units ignored: a fair floor).
            $cost = $item->unit_cost !== null ? (int) round($item->unit_cost * (100 - (float) $item->discount_percent) / 100) : null;
            $status = match (true) {
                $price === null => 'no_price',
                $item->mrp !== null && $item->mrp > 0 && $item->mrp !== $price => 'mrp_differs',
                $cost !== null && $cost > 0 && $price <= $cost => 'below_cost',
                default => null,
            };
            $out[$item->id] = [
                'price' => $price,
                'price_list_id' => $p['price_list_id'] ?? null,
                'source' => $p['source'] ?? null,
                'derived' => $p['derived'] ?? false,
                // Where a new price for this pack goes: the branch's own list if it prices it, else the main list.
                'set_on_list_id' => ($p['source'] ?? null) === 'branch' ? $p['price_list_id'] : $mainId,
                'mrp' => $item->mrp,
                'cost' => $cost,
                'status' => $status,
            ];
        }

        return $out;
    }

    /** `$header`: supplier_id, purchase_order_id?, supplier_invoice_no?, invoice_date?, notes?. From a PO, its outstanding lines are copied in. */
    public function create(Branch $branch, array $header): Grn
    {
        return DB::transaction(function () use ($branch, $header) {
            $order = null;
            if (! empty($header['purchase_order_id'])) {
                $order = PurchaseOrder::where('branch_id', $branch->id)->lockForUpdate()->find($header['purchase_order_id'])
                    ?? throw new BusinessRuleException('Purchase order not found in this branch.');
                if (! in_array($order->status, PurchaseOrder::OPEN, true)) {
                    throw new BusinessRuleException("{$order->number} is {$order->status}: nothing more to receive.");
                }
                $header['supplier_id'] = $order->supplier_id;
            }
            $supplier = Supplier::where('is_active', true)->find($header['supplier_id'] ?? 0)
                ?? throw new BusinessRuleException('Supplier not found or inactive.');

            if (($header['kind'] ?? 'stock') === 'asset' && $order) {
                throw new BusinessRuleException('Fixed assets are received without a purchase order.');
            }
            $grn = Grn::create([
                'branch_id' => $branch->id,
                'kind' => $header['kind'] ?? 'stock',
                'supplier_id' => $supplier->id,
                'purchase_order_id' => $order?->id,
                'number' => Sequence::monthly('GRN'),
                'supplier_invoice_no' => $header['supplier_invoice_no'] ?? null,
                'invoice_date' => $header['invoice_date'] ?? today()->toDateString(),
                'notes' => $header['notes'] ?? null,
                'created_by' => auth()->id(),
            ]);

            foreach ($order?->items()->with('unit')->get() ?? [] as $poItem) {
                $outstanding = $poItem->outstanding();
                if ($outstanding === 0) {
                    continue;
                }
                $grn->items()->create([
                    'product_id' => $poItem->product_id,
                    'product_unit_id' => $poItem->product_unit_id,
                    'purchase_order_item_id' => $poItem->id,
                    'quantity' => (int) ceil($outstanding / $poItem->unit->multiplier),
                    'bonus_qty' => $poItem->received_qty === 0 ? $poItem->bonus_qty : 0,
                    'unit_cost' => $poItem->unit_cost ?? $this->orders->lastCost($supplier->id, $poItem->product_id, $poItem->unit)['unit_cost'] ?? null,
                    'discount_percent' => $this->orders->lastCost($supplier->id, $poItem->product_id, $poItem->unit)['discount_percent'] ?? 0,
                    'mrp' => $this->lastMrp($branch, $poItem->product_id, $poItem->unit->multiplier),
                ]);
            }

            return $grn;
        });
    }

    public function updateHeader(Grn $grn, array $data): Grn
    {
        $this->assertDraft($grn);
        if (isset($data['supplier_id']) && $data['supplier_id'] !== $grn->supplier_id) {
            if ($grn->purchase_order_id) {
                throw new BusinessRuleException('The supplier comes from the purchase order and cannot be changed.');
            }
            Supplier::where('is_active', true)->find($data['supplier_id']) ?? throw new BusinessRuleException('Supplier not found or inactive.');
        }
        $grn->update($data);

        return $grn;
    }

    /**
     * Scan or type a line: `{ code? | product_id?, product_unit_id?, quantity?, bonus_qty?, batch_no?,
     * expiry? (text), unit_cost?, discount_percent?, mrp? }`.
     * A scan (no quantity given) of a pack already on the GRN with the same batch adds 1; a GS1
     * scan of an ordered line that has no batch yet fills in its batch and expiry.
     *
     * @return array{item: GrnItem, merged: bool}
     */
    public function addItem(Grn $grn, Branch $branch, array $in): array
    {
        $this->assertDraft($grn);
        $gs1 = null;
        $unit = null;
        if (! empty($in['product_id'])) {
            $product = Product::where('is_active', true)->find($in['product_id']) ?? throw new BusinessRuleException('Product not found or inactive.');
        } else {
            $code = trim((string) ($in['code'] ?? ''));
            $found = $code !== '' ? $this->finder->find($code) : null;
            if (! $found) {
                $gs1 = Gs1::parse($code);
                throw new HttpResponseException(response()->json([
                    'message' => "No product with barcode or code “{$code}”.",
                    'barcode' => Barcode::fromScan($code),
                    'gs1' => $gs1,
                ], 404));
            }
            ['product' => $product, 'unit' => $unit, 'gs1' => $gs1] = $found;
        }
        $units = $product->units()->where('is_active', true)->get();
        if (! empty($in['product_unit_id'])) {
            $unit = $units->firstWhere('id', (int) $in['product_unit_id']) ?? throw new BusinessRuleException('That unit belongs to another product.');
        }
        $unit ??= $this->orders->purchaseUnit($product);

        $batchNo = trim((string) ($in['batch_no'] ?? $gs1['batch_no'] ?? ''));
        $expiry = array_key_exists('expiry', $in) ? $this->expiry($in['expiry']) : ($gs1['expiry_date'] ?? null);
        $isScan = ! isset($in['quantity']);

        return DB::transaction(function () use ($grn, $branch, $in, $product, $unit, $batchNo, $expiry, $isScan) {
            $items = $grn->items()->lockForUpdate()->get();
            if ($isScan) {
                $same = $items->first(fn (GrnItem $i) => $i->product_unit_id === $unit->id && $i->batch_no === $batchNo
                    && $i->expiry_date?->toDateString() === $expiry);
                if ($same) {
                    $same->increment('quantity');

                    return ['item' => $same->refresh(), 'merged' => true];
                }
                $open = $batchNo !== '' ? $items->first(fn (GrnItem $i) => $i->product_id === $product->id && $i->batch_no === '' && $i->expiry_date === null) : null;
                if ($open) {
                    $open->update(['batch_no' => $batchNo, 'expiry_date' => $expiry]);

                    return ['item' => $open->refresh(), 'merged' => true];
                }
            }
            $last = $this->orders->lastCost($grn->supplier_id, $product->id, $unit);
            $poItem = $grn->purchase_order_id
                ? PurchaseOrderItem::where('purchase_order_id', $grn->purchase_order_id)->where('product_unit_id', $unit->id)->first()
                : null;
            $item = $grn->items()->create([
                'product_id' => $product->id,
                'product_unit_id' => $unit->id,
                'purchase_order_item_id' => $poItem?->id,
                'batch_no' => $batchNo,
                'expiry_date' => $expiry,
                'quantity' => $isScan ? 1 : $this->int($in['quantity'], 'Quantity'),
                'bonus_qty' => isset($in['bonus_qty']) ? $this->int($in['bonus_qty'], 'Bonus') : 0,
                'unit_cost' => array_key_exists('unit_cost', $in) ? $in['unit_cost'] : ($poItem?->unit_cost ?? $last['unit_cost'] ?? null),
                'discount_percent' => $in['discount_percent'] ?? $last['discount_percent'] ?? 0,
                'mrp' => array_key_exists('mrp', $in) ? $in['mrp'] : $this->lastMrp($branch, $product->id, $unit->multiplier),
            ]);

            return ['item' => $item, 'merged' => false];
        });
    }

    /** `{ product_unit_id?, batch_no?, expiry? (text, '' = none), quantity?, bonus_qty?, unit_cost?, discount_percent?, mrp? }` */
    public function updateItem(GrnItem $item, array $data): GrnItem
    {
        $this->assertDraft($item->grn);
        if (isset($data['product_unit_id']) && ! $item->product->units()->where('is_active', true)->whereKey($data['product_unit_id'])->exists()) {
            throw new BusinessRuleException('That unit belongs to another product.');
        }
        if (array_key_exists('expiry', $data)) {
            $data['expiry_date'] = $this->expiry($data['expiry']);
            unset($data['expiry']);
        }
        if (array_key_exists('batch_no', $data)) {
            $data['batch_no'] = trim((string) $data['batch_no']);
        }
        $item->update($data);

        return $item;
    }

    /**
     * Another batch of the same line (one delivery, two batches): moves `$quantity` of the
     * line's packs onto a new line with the same product, unit, prices and PO line, and no
     * batch / expiry yet. `$quantity` 0 adds an empty line to fill in.
     */
    public function splitItem(GrnItem $item, int $quantity): GrnItem
    {
        $this->assertDraft($item->grn);
        if ($quantity < 0 || ($quantity > 0 && $quantity >= $item->quantity)) {
            throw new BusinessRuleException('Move between 1 and '.max(1, $item->quantity - 1)." {$item->unit->name} to the new batch.");
        }

        return DB::transaction(function () use ($item, $quantity) {
            $item->decrement('quantity', $quantity);

            return $item->grn->items()->create([
                'product_id' => $item->product_id,
                'product_unit_id' => $item->product_unit_id,
                'purchase_order_item_id' => $item->purchase_order_item_id,
                'batch_no' => '',
                'expiry_date' => null,
                'quantity' => $quantity,
                'bonus_qty' => 0,
                'unit_cost' => $item->unit_cost,
                'discount_percent' => $item->discount_percent,
                'mrp' => $item->mrp,
            ]);
        });
    }

    public function deleteItem(GrnItem $item): void
    {
        $this->assertDraft($item->grn);
        $item->delete();
    }

    /**
     * Problems that stop posting (`errors`) or are worth a look (`warnings`), per line id and
     * for the whole GRN (key 0).
     *
     * @return array<int, array{errors: string[], warnings: string[]}>
     */
    public function issues(Grn $grn): array
    {
        $grn->loadMissing(['items.unit', 'items.product']);
        $today = today();
        $shortDays = $this->shortExpiryDays();
        $last = SupplierProduct::where('supplier_id', $grn->supplier_id)->whereIn('product_id', $grn->items->pluck('product_id'))->get()->keyBy('product_id');
        $poItems = PurchaseOrderItem::with('unit')->whereIn('id', $grn->items->pluck('purchase_order_item_id')->filter())->get()->keyBy('id');
        $issues = [0 => ['errors' => [], 'warnings' => []]];
        $seen = [];
        $perPoItem = [];

        foreach ($grn->items as $item) {
            $e = [];
            $w = [];
            $mult = $item->unit->multiplier;
            if ($item->quantity + $item->bonus_qty <= 0) {
                $e[] = 'Enter the quantity received.';
            }
            if ($item->quantity > 0 && $item->unit_cost === null) {
                $e[] = 'Enter the cost (trade price).';
            }
            if ($item->expiry_date && $item->expiry_date->lt($today)) {
                $e[] = 'Already expired ('.$item->expiry_date->format('d-M-Y').'): don’t receive it, or return it.';
            } elseif ($item->expiry_date && $item->expiry_date->lte($today->copy()->addDays($shortDays))) {
                $w[] = 'Short expiry: '.(int) $today->diffInDays($item->expiry_date).' days left.';
            }
            if (! $item->expiry_date && $item->product->dosage_form !== 'device') {
                $w[] = 'No expiry date.';
            }
            if ($item->batch_no === '') {
                $w[] = 'No batch number.';
            }
            if ($item->mrp !== null && $item->unit_cost !== null && $item->unit_cost > $item->mrp) {
                $w[] = 'Cost is higher than MRP.';
            } elseif ($mult > 1 && $item->mrp && $item->unit_cost !== null && $item->unit_cost > 0 && $item->unit_cost * 5 < $item->mrp) {
                // A cost per tablet typed on a Pack line: stock would be valued far too low.
                $w[] = "Cost is under a fifth of the MRP — is that the price of one {$item->product->units->firstWhere('multiplier', 1)?->name} instead of one {$item->unit->name}?";
            }
            $sp = $last[$item->product_id] ?? null;
            if ($sp?->last_cost !== null && $item->unit_cost !== null && (float) $sp->last_cost > 0) {
                $was = (float) $sp->last_cost * $mult;
                $change = ($item->unit_cost - $was) / $was * 100;
                if (abs($change) >= 0.5) {
                    $w[] = sprintf('Cost %s %.1f%% since last time (Rs %s).', $change > 0 ? 'up' : 'down', abs($change), number_format($was / 100, 2));
                }
            }
            $key = $item->product_id.'|'.$item->batch_no.'|'.$item->expiry_date?->toDateString();
            if (isset($seen[$key])) {
                $w[] = 'Same batch is on another line too — both will be added.';
            }
            $seen[$key] = true;
            if ($item->purchase_order_item_id) {
                $perPoItem[$item->purchase_order_item_id] = ($perPoItem[$item->purchase_order_item_id] ?? 0) + $item->quantity * $mult;
            }
            $issues[$item->id] = ['errors' => $e, 'warnings' => $w];
        }
        foreach ($perPoItem as $poItemId => $base) {
            $po = $poItems[$poItemId] ?? null;
            if ($po && $base > $po->outstanding()) {
                $line = $grn->items->firstWhere('purchase_order_item_id', $poItemId);
                $issues[$line->id]['warnings'][] = 'More than ordered (still due: '.intdiv($po->outstanding(), $po->unit->multiplier)." {$po->unit->name}).";
            }
        }

        if ($grn->items->isEmpty()) {
            $issues[0]['errors'][] = 'No items yet.';
        }
        if ($grn->discount > $this->subtotal($grn)) {
            $issues[0]['errors'][] = 'Invoice discount is more than the items’ total.';
        }
        if ($grn->supplier_invoice_no) {
            // One invoice may arrive in parts (several GRNs): only a reminder, so it isn't entered twice.
            $others = Grn::where('supplier_id', $grn->supplier_id)->where('supplier_invoice_no', $grn->supplier_invoice_no)
                ->where('status', 'posted')->where('id', '!=', $grn->id)->get(['number', 'total']);
            if ($others->isNotEmpty()) {
                $issues[0]['warnings'][] = "Invoice {$grn->supplier_invoice_no} is also on ".$others->map(fn ($g) => $g->number.' (Rs '.number_format($g->total / 100, 2).')')->join(', ')
                    .' — fine if the invoice came in parts; make sure the same goods are not received twice.';
            }
        } else {
            $issues[0]['warnings'][] = 'No supplier invoice number — fine if the invoice comes later: post now and add it on the GRN when it arrives.';
        }

        return $issues;
    }

    /** @return array{subtotal: int, discount: int, other_charges: int, total: int, items: int, base_qty: int} */
    public function totals(Grn $grn): array
    {
        if ($grn->kind === 'asset') {
            $grn->loadMissing('assetItems');
            $sum = (int) $grn->assetItems->sum(fn ($i) => $i->quantity * $i->unit_cost);

            return ['subtotal' => $sum, 'discount' => 0, 'other_charges' => 0, 'total' => $sum, 'items' => $grn->assetItems->count(), 'base_qty' => (int) $grn->assetItems->sum('quantity')];
        }
        $grn->loadMissing('items.unit');
        $subtotal = $this->subtotal($grn);

        return [
            'subtotal' => $subtotal,
            'discount' => $grn->discount,
            'other_charges' => $grn->other_charges,
            'total' => $subtotal - $grn->discount + $grn->other_charges,
            'items' => $grn->items->count(),
            'base_qty' => $grn->items->sum(fn ($i) => ($i->quantity + $i->bonus_qty) * $i->unit->multiplier),
        ];
    }

    public function post(Grn $grn, Branch $branch, StockService $stock): Grn
    {
        return DB::transaction(function () use ($grn, $branch, $stock) {
            $grn = Grn::whereKey($grn->id)->lockForUpdate()->firstOrFail();
            $this->assertDraft($grn);
            if ($grn->kind === 'asset') {
                return app(FixedAssets::class)->postGrn($grn, $branch);
            }
            $order = $grn->purchase_order_id ? PurchaseOrder::whereKey($grn->purchase_order_id)->lockForUpdate()->first() : null;
            $grn->load(['items.unit', 'items.product', 'supplier']);
            $issues = $this->issues($grn);
            $errors = collect($issues)->sum(fn ($i) => count($i['errors']));
            if ($errors) {
                $first = collect($issues)->flatMap(fn ($i) => $i['errors'])->first();
                throw new BusinessRuleException($errors === 1 ? $first : "{$errors} problems to fix first, e.g.: {$first}");
            }

            $totals = $this->totals($grn);
            $subtotal = $totals['subtotal'];
            $date = ($grn->invoice_date ?? today())->toDateString();
            foreach ($grn->items as $item) {
                $mult = $item->unit->multiplier;
                $net = $item->amount() - ($subtotal > 0 ? $grn->discount * $item->amount() / $subtotal : 0);
                $units = ($item->quantity + $item->bonus_qty) * $mult;
                $baseCost = round($net / $units, 4);
                $movement = $stock->receive($branch, $item->product_id, [
                    'batch_no' => $item->batch_no,
                    'expiry_date' => $item->expiry_date?->toDateString(),
                    'unit_cost' => $baseCost,
                    'mrp' => $item->mrp !== null ? round($item->mrp / $mult, 4) : null,
                    'supplier_id' => $grn->supplier_id,
                ], $units, 'grn', $grn, $item->bonus_qty ? "{$item->bonus_qty} {$item->unit->name} free" : null, toReserve: ! $grn->to_shelf);
                $item->update(['base_cost' => $baseCost, 'batch_id' => $movement->batch_id]);

                if ($item->purchase_order_item_id && $item->quantity > 0) {
                    PurchaseOrderItem::whereKey($item->purchase_order_item_id)->increment('received_qty', $item->quantity * $mult);
                }
                if ($item->quantity > 0 && $item->unit_cost !== null) {
                    $this->rememberPrice($grn->supplier_id, $item, $date);
                }
            }
            if ($order) {
                $this->orders->refreshStatus($order);
            }

            $grn->update(['status' => 'posted', 'total' => $totals['total'], 'posted_by' => auth()->id(), 'posted_at' => now()]);
            SupplierLedger::post($branch, $grn->supplier_id, 'grn', $totals['total'],
                $grn->number.($grn->supplier_invoice_no ? " (invoice {$grn->supplier_invoice_no})" : ''), $grn, $date);
            app(Bookkeeper::class)->grn($grn);
            Activity::log('grn.posted', "Received {$grn->number} from {$grn->supplier->name}: {$totals['items']} lines, Rs ".number_format($totals['total'] / 100, 2), $grn);

            return $grn;
        });
    }

    /** Takes the stock back out and cancels the payable, if nothing has happened to those batches since. */
    public function reverse(Grn $grn, Branch $branch, StockService $stock, string $reason): Grn
    {
        return DB::transaction(function () use ($grn, $branch, $stock, $reason) {
            $grn = Grn::whereKey($grn->id)->lockForUpdate()->firstOrFail();
            if ($grn->status !== 'posted') {
                throw new BusinessRuleException('Only a posted GRN can be reversed.');
            }
            if ($invoice = SupplierInvoice::where('grn_id', $grn->id)->whereNull('voided_at')->first()) {
                throw new BusinessRuleException("Invoice {$invoice->invoice_no} is posted against this GRN — the accountant must void it first.");
            }
            if ($grn->kind === 'asset') {
                return app(FixedAssets::class)->reverseGrn($grn, $branch, $reason);
            }
            $order = $grn->purchase_order_id ? PurchaseOrder::whereKey($grn->purchase_order_id)->lockForUpdate()->first() : null;
            $movements = StockMovement::where('reference_type', 'Grn')->where('reference_id', $grn->id)->orderBy('id')->get();
            $batches = $stock->lockBatches($branch, $movements->pluck('batch_id')->all());
            $later = StockMovement::whereIn('batch_id', $batches->keys())
                ->where('id', '>', $movements->min('id'))
                ->where(fn ($q) => $q->where('reference_type', '!=', 'Grn')->orWhere('reference_id', '!=', $grn->id)->orWhereNull('reference_type'))
                ->where('source', '!=', 'move') // moved to the shelf: still all there
                ->exists();
            if ($later) {
                throw new BusinessRuleException('Stock from this GRN has been sold, returned or adjusted since — it can no longer be reversed. Use a purchase return instead.');
            }
            foreach ($movements as $m) {
                $stock->remove($batches[$m->batch_id], $m->qty, 'grn', $grn, 'GRN reversed: '.$reason, StockService::FROM_RESERVE_FIRST);
            }
            foreach ($grn->items()->with('unit')->whereNotNull('purchase_order_item_id')->get() as $item) {
                if ($item->quantity > 0) {
                    PurchaseOrderItem::whereKey($item->purchase_order_item_id)->decrement('received_qty', $item->quantity * $item->unit->multiplier);
                }
            }
            if ($order) {
                $this->orders->refreshStatus($order);
            }
            $grn->update(['status' => 'reversed', 'reversed_by' => auth()->id(), 'reversed_at' => now()]);
            SupplierLedger::post($branch, $grn->supplier_id, 'grn-reversal', -$grn->total, "{$grn->number} reversed: {$reason}", $grn);
            app(Bookkeeper::class)->grnReversal($grn);
            Activity::log('grn.reversed', "Reversed {$grn->number}: {$reason}", $grn);

            return $grn;
        });
    }

    private function rememberPrice(int $supplierId, GrnItem $item, string $date): void
    {
        $sp = SupplierProduct::firstOrNew(['supplier_id' => $supplierId, 'product_id' => $item->product_id]);
        if ($sp->last_received_at && $sp->last_received_at->toDateString() > $date) {
            return; // an older invoice entered late doesn't overwrite a newer price
        }
        $sp->fill([
            'last_cost' => round($item->unit_cost / $item->unit->multiplier, 4),
            'last_discount_percent' => $item->discount_percent,
            'last_received_at' => $date,
        ]);
        if (! $sp->exists && ! SupplierProduct::where('product_id', $item->product_id)->where('is_preferred', true)->exists()) {
            $sp->is_preferred = true; // first supplier of a product becomes its preferred one
        }
        $sp->save();
    }

    private function subtotal(Grn $grn): int
    {
        return $grn->items->sum(fn (GrnItem $i) => $i->amount());
    }

    /** MRP per `$multiplier` units from the newest batch here that has one. */
    private function lastMrp(Branch $branch, int $productId, int $multiplier): ?int
    {
        $mrp = Batch::where('branch_id', $branch->id)->where('product_id', $productId)->whereNotNull('mrp')->orderByDesc('id')->value('mrp');

        return $mrp !== null ? (int) round((float) $mrp * $multiplier) : null;
    }

    private function expiry(?string $text): ?string
    {
        $text = trim((string) $text);
        if ($text === '') {
            return null;
        }

        return ExpiryDate::parse($text) ?? throw new BusinessRuleException("Can't read the expiry “{$text}” — use e.g. 12/2027 or 31/12/2027.");
    }

    private function int(mixed $v, string $label): int
    {
        if (! is_numeric($v) || (int) $v != $v || (int) $v < 0) {
            throw new BusinessRuleException("{$label} must be a whole number.");
        }

        return (int) $v;
    }

    private function shortExpiryDays(): int
    {
        $days = array_filter(array_map('intval', Setting::get('general')['near_expiry_days'] ?? []));

        return $days ? max($days) : 90;
    }

    private function assertDraft(Grn $grn): void
    {
        if ($grn->status !== 'draft') {
            throw new BusinessRuleException("{$grn->number} is already {$grn->status} and can no longer be changed.");
        }
    }
}
