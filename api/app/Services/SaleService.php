<?php

namespace App\Services;

use App\Exceptions\BusinessRuleException;
use App\Models\Batch;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\CustomerContact;
use App\Models\DiscountRequest;
use App\Models\ProductUnit;
use App\Models\Sale;
use App\Models\SaleItemBatch;
use App\Models\Setting;
use App\Models\User;
use App\Services\Fiscal\FiscalProvider;
use App\Support\AccountsConfig;
use App\Support\Activity;
use App\Support\CustomerLedger;
use App\Support\PaymentMethods;
use App\Support\Sequence;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Selling. The till sends intent — product unit, quantity, discount %, optionally the
 * batch it scanned — never prices or batches of its own choosing; everything else is
 * worked out here, so the web POS and the Android app can't disagree.
 *
 * Lines: `[{ product_unit_id, quantity, discount_percent?, batch_id? }]`.
 * Prices include tax (`tax_amount` = the tax inside the line total). Stock comes out of
 * non-expired batches, first expiry first (FEFO), or from the scanned batch only.
 */
class SaleService
{
    public function __construct(
        private readonly PricingService $pricing,
        private readonly StockService $stock,
        private readonly FiscalProvider $fiscal,
        private readonly DealService $deals,
    ) {}

    /**
     * The cart as the server sees it, without selling: prices, totals, stock per line and
     * warnings. `{ lines: [...], subtotal, discount_total, tax_total, rounding, total, deals: [{ id, name,
     * discount }], deal_hints: string[], needs_approval, discount_limit }`. Lines whose discount
     * is over the branch limit carry `needs_approval` (ask a manager: DiscountRequest) unless
     * `$approval` (an approved request for this bill) covers them.
     */
    public function quote(Branch $branch, User $user, array $items, ?Customer $customer = null, ?DiscountRequest $approval = null, ?array $billDiscount = null, ?array $dealChoice = null): array
    {
        $priced = $this->price($branch, $user, $items, $customer, $approval, quoting: true, billDiscount: $billDiscount, dealChoice: $dealChoice);
        $lines = $priced['lines'];
        $productIds = $lines->pluck('unit.product_id')->unique()->all();
        $today = today()->toDateString();
        $batches = Batch::where('branch_id', $branch->id)->whereIn('product_id', $productIds)->where('qty_on_hand', '>', 0)->sellable()
            ->orderByRaw('expiry_date IS NULL, expiry_date')->orderBy('id')->get()->groupBy('product_id');
        $order = $batches->map(fn ($bs) => $bs->pluck('id')->all())->all();
        $byId = $batches->flatten()->keyBy('id');
        $shelf = $byId->map(fn (Batch $b) => $b->qty_on_hand - $b->reserve_qty)->all();
        $reserve = $byId->map(fn (Batch $b) => $b->reserve_qty)->all();

        $out = $lines->map(function (array $l) use (&$shelf, &$reserve, $order, $byId, $branch, $today) {
            $unit = $l['unit'];
            $need = $l['quantity'] * $unit->multiplier;
            $pool = $order[$unit->product_id] ?? [];
            $warnings = [];
            if ($l['batch_id']) {
                $batch = $byId[$l['batch_id']] ?? Batch::where('branch_id', $branch->id)->find($l['batch_id']);
                if (! $batch || $batch->product_id !== $unit->product_id) {
                    $warnings[] = 'That batch is not in stock here.';
                } elseif ($batch->expiry_date && $batch->expiry_date->toDateString() < $today) {
                    $warnings[] = 'That batch has expired — it cannot be sold.';
                }
                $pool = isset($byId[$l['batch_id']]) ? [$l['batch_id']] : [];
            }
            $available = array_sum(array_map(fn ($id) => $shelf[$id] + $reserve[$id], $pool));
            [$taken, $fromReserve] = $this->take($pool, $shelf, $reserve, $need);
            $firstBatch = $taken ? $byId[array_key_first($taken)] : null;
            if ($available < $need) {
                $warnings[] = 'Only '.$this->qtyText($available, $unit).' in stock.';
            } elseif ($fromReserve > 0) {
                $warnings[] = $this->qtyText($fromReserve, $unit).' from the back store — bring it to the shelf.';
            }
            if ($firstBatch && $this->aboveMrp($l['unit_price'], $unit, $firstBatch)) {
                $warnings[] = 'Price is above the MRP of batch '.($firstBatch->batch_no ?: '—').'.';
            }

            return [
                ...$this->lineOut($l),
                'available' => $available,
                'batch' => $firstBatch ? ['id' => $firstBatch->id, 'batch_no' => $firstBatch->batch_no, 'expiry_date' => $firstBatch->expiry_date?->toDateString()] : null,
                'warnings' => $warnings,
            ];
        })->values();

        return [
            'lines' => $out,
            ...$this->totals($lines),
            'deals' => $priced['deals'],
            'deal_hints' => $priced['hints'],
            'available_deals' => $priced['available'],
            'needs_approval' => $lines->contains('needs_approval', true),
            'discount_limit' => $priced['limit'],
            'bill_discount' => $priced['bill_discount'],
        ];
    }

    /**
     * Sells. `$data`: client_ref, items, customer_id?, customer_contact_id?, patient_name?,
     * doctor_name?, reference?, notes?, payments? ([{ method, amount, reference? }]; default all
     * cash), amount_received? (cash tendered), credit_override?.
     * A repeated `client_ref` returns the sale already made (`replayed: true`).
     *
     * @return array{sale: Sale, replayed: bool}
     */
    public function create(Branch $branch, User $user, array $data): array
    {
        if ($existing = Sale::where('branch_id', $branch->id)->where('client_ref', $data['client_ref'])->first()) {
            return ['sale' => $existing, 'replayed' => true];
        }
        $customer = $this->customer($data);
        $contactId = $data['customer_contact_id'] ?? null;
        if ($contactId && ! CustomerContact::where('customer_id', $customer?->id)->where('is_active', true)->whereKey($contactId)->exists()) {
            throw new BusinessRuleException('That person is not on this customer’s account.');
        }

        try {
            $sale = DB::transaction(fn () => $this->sell($branch, $user, $data, $customer, $contactId));
        } catch (QueryException $e) {
            // Two taps of "Pay" racing each other: the second hits the unique client_ref.
            if (($existing = Sale::where('branch_id', $branch->id)->where('client_ref', $data['client_ref'])->first()) !== null) {
                return ['sale' => $existing, 'replayed' => true];
            }
            throw $e;
        }

        $this->submitFiscal($sale);

        return ['sale' => $sale, 'replayed' => false];
    }

    private function sell(Branch $branch, User $user, array $data, ?Customer $customer, ?int $contactId): Sale
    {
        $approval = $this->approval($branch, $user, $data);
        $billDiscount = $data['bill_discount'] ?? null;
        $priced = $this->price($branch, $user, $data['items'], $customer, $approval, billDiscount: $billDiscount, dealChoice: $data['deals'] ?? null);
        $lines = $priced['lines'];
        $settings = Setting::get('sales');

        // Lock every batch these lines might take from, in id order, then allocate.
        $productIds = $lines->pluck('unit.product_id')->unique()->all();
        $candidateIds = Batch::where('branch_id', $branch->id)->whereIn('product_id', $productIds)->where('qty_on_hand', '>', 0)->sellable()->pluck('id')->all();
        $picked = $lines->pluck('batch_id')->filter()->all();
        $batches = $this->stock->lockBatches($branch, array_values(array_unique([...$candidateIds, ...$picked])));
        $shelf = $batches->map(fn (Batch $b) => $b->qty_on_hand - $b->reserve_qty)->all();
        $reserve = $batches->map(fn (Batch $b) => $b->reserve_qty)->all();
        $fefo = $batches->sortBy(fn (Batch $b) => [$b->expiry_date === null ? 1 : 0, $b->expiry_date?->toDateString() ?? '', $b->id])
            ->groupBy('product_id')->map(fn ($bs) => $bs->pluck('id')->all());

        $allocations = [];
        foreach ($lines as $i => $l) {
            $unit = $l['unit'];
            $need = $l['quantity'] * $unit->multiplier;
            if ($l['batch_id']) {
                $batch = $batches[$l['batch_id']];
                if ($batch->product_id !== $unit->product_id) {
                    throw new BusinessRuleException("That batch is not {$unit->product->displayName()}.");
                }
                if ($batch->isExpired()) {
                    throw new BusinessRuleException("Batch {$batch->batch_no} of {$unit->product->displayName()} has expired and cannot be sold.");
                }
                $pool = [$batch->id];
            } else {
                $pool = $fefo[$unit->product_id] ?? [];
            }
            $available = array_sum(array_map(fn ($id) => $shelf[$id] + $reserve[$id], $pool));
            if ($available < $need) {
                throw new BusinessRuleException("{$unit->product->displayName()}: only ".$this->qtyText($available, $unit).' in stock.');
            }
            // The shelf first (earliest expiry first), then the back store.
            [$taken] = $this->take($pool, $shelf, $reserve, $need);
            $allocations[$i] = array_map(fn ($id, $n) => [$batches[$id], $n], array_keys($taken), $taken);
            $above = collect($allocations[$i])->contains(fn ($a) => $this->aboveMrp($l['unit_price'], $unit, $a[0]));
            if ($above && $settings['above_mrp'] === 'block') {
                throw new BusinessRuleException("{$unit->product->displayName()}: the price is above the batch MRP.");
            }
            $lines[$i] = [...$l, 'above_mrp' => $above];
        }

        $totals = $this->totals($lines);
        [$payments, $credit, $received, $change] = $this->payments($data, $totals['total'], $settings);
        if ($credit > 0) {
            $this->checkCredit($customer, $credit, $user, (bool) ($data['credit_override'] ?? false));
        }

        $sale = Sale::create([
            'branch_id' => $branch->id,
            'number' => Sequence::invoice($settings['invoice_prefix'], $branch),
            'client_ref' => $data['client_ref'],
            'user_id' => $user->id,
            'customer_id' => $customer?->id,
            'customer_contact_id' => $contactId,
            'price_list_id' => $customer?->price_list_id,
            'discount_request_id' => $approval?->id,
            'bill_discount_type' => ($billDiscount['value'] ?? 0) > 0 ? ($billDiscount['type'] ?? 'percent') : null,
            'bill_discount_value' => ($billDiscount['value'] ?? 0) > 0 ? $billDiscount['value'] : null,
            'patient_name' => $data['patient_name'] ?? null,
            'doctor_name' => $data['doctor_name'] ?? null,
            'reference' => $data['reference'] ?? null,
            'notes' => $data['notes'] ?? null,
            ...$totals,
            'credit_amount' => $credit,
            'amount_received' => $received,
            'change' => $change,
        ]);

        foreach ($lines as $i => $l) {
            $item = $sale->items()->create([
                'product_id' => $l['unit']->product_id,
                'product_unit_id' => $l['unit']->id,
                'quantity' => $l['quantity'],
                'base_qty' => $l['quantity'] * $l['unit']->multiplier,
                'unit_price' => $l['unit_price'],
                'price_list_id' => $l['price_list_id'],
                'price_source' => $l['price_source'],
                'discount_percent' => $l['discount_percent'],
                'discount_amount' => $l['discount_amount'],
                'deal_discount' => $l['deal_discount'],
                'bill_discount' => $l['bill_discount'],
                'tax_rate' => $l['tax_rate'],
                'tax_amount' => $l['tax_amount'],
                'total' => $l['total'],
                'cost' => 0,
                'above_mrp' => $l['above_mrp'],
                'scanned_batch_id' => $this->mismatchedSticker($l, $branch, $allocations[$i]),
            ]);
            $cost = 0.0;
            foreach ($allocations[$i] as [$batch, $n]) {
                $this->stock->remove($batch, $n, 'sale', $sale);
                SaleItemBatch::create(['sale_item_id' => $item->id, 'batch_id' => $batch->id, 'qty' => $n, 'unit_cost' => $batch->unit_cost]);
                $cost += $n * (float) $batch->unit_cost;
            }
            $item->update(['cost' => (int) round($cost)]);
        }
        // The bank / provider keeps a % of card and wallet payments: kept on the payment at today's rate.
        $fees = AccountsConfig::get()['method_fees'];
        foreach ($payments as $p) {
            $sale->payments()->create([...$p, 'fee' => (int) round($p['amount'] * (float) ($fees[$p['method']] ?? 0) / 100)]);
        }
        foreach ($priced['deals'] as $d) {
            $sale->deals()->create(['deal_id' => $d['id'], 'name' => $d['name'], 'discount' => $d['discount']]);
        }
        if ($approval) {
            $approval->update(['status' => DiscountRequest::USED, 'sale_id' => $sale->id]);
            Activity::log('sale.discount-approved', "{$sale->number}: discount of Rs ".number_format($sale->discount_total / 100, 2).' given with approval #'.$approval->id, $sale);
        }
        if ($credit > 0) {
            CustomerLedger::post($customer, $branch, 'sale', $credit, "{$sale->number}".($sale->patient_name ? " ({$sale->patient_name})" : ''), $sale, $contactId);
        }
        app(Bookkeeper::class)->sale($sale);

        return $sale;
    }

    /**
     * Resolves units, prices, deals, discounts and tax for each line (no stock).
     * Deals come first (DealService); a line's own discount % applies to what is left; a
     * bill-total offer comes last. A line's discount % over the branch limit needs a manager:
     * selling refuses it unless `$approval` covers it; a quote flags the line.
     *
     * @return array{lines: Collection<int, array>, deals: list<array{id: int, name: string, discount: int}>, hints: string[], limit: ?float}
     */
    private function price(Branch $branch, User $user, array $items, ?Customer $customer, ?DiscountRequest $approval = null, bool $quoting = false, ?array $billDiscount = null, ?array $dealChoice = null): array
    {
        if (! $items) {
            throw new BusinessRuleException('The bill is empty.');
        }
        $units = ProductUnit::with('product')->whereIn('id', array_column($items, 'product_unit_id'))->get()->keyBy('id');
        $prices = $this->pricing->resolveMany($units->values(), $branch, $customer?->priceList);
        // Without `sales:discount` every discount goes to a manager.
        $limit = $user->can('sales:discount-override') ? null : ($user->can('sales:discount') ? $branch->discountLimit() : 0.0);
        $approved = $approval?->approvedPercents() ?? [];

        $lines = collect($items)->map(function (array $in) use ($units, $prices, $quoting) {
            $unit = $units[$in['product_unit_id']] ?? null;
            if (! $unit || ! $unit->is_active || ! $unit->product->is_active) {
                throw new BusinessRuleException('A product on the bill is not available for sale.');
            }
            if ($unit->multiplier === 1 && ! $unit->product->allow_loose_sale && $unit->product->units()->where('is_active', true)->where('multiplier', '>', 1)->exists()) {
                throw new BusinessRuleException("{$unit->product->displayName()} is not sold loose — sell a whole {$unit->product->units()->where('is_active', true)->where('multiplier', '>', 1)->orderBy('multiplier')->value('name')}.");
            }
            $price = $prices[$unit->id] ?? null;
            if ($price === null) {
                throw new BusinessRuleException("{$unit->product->displayName()} ({$unit->name}) has no price. Set it on the price list first.");
            }
            $qty = (int) $in['quantity'];
            $pct = round((float) ($in['discount_percent'] ?? 0), 2);
            $discountable = (bool) $unit->product->is_discountable;
            if ($pct > 0 && ! $discountable) {
                if (! $quoting) {
                    throw new BusinessRuleException("{$unit->product->displayName()} can’t be discounted.");
                }
                $pct = 0.0;
            }

            return [
                'unit' => $unit,
                'quantity' => $qty,
                'batch_id' => isset($in['batch_id']) ? (int) $in['batch_id'] : null,
                'scanned_batch_id' => isset($in['scanned_batch_id']) ? (int) $in['scanned_batch_id'] : null,
                'unit_price' => $price['price'],
                'price_list_id' => $price['price_list_id'],
                'price_source' => $price['source'],
                'gross' => $qty * $price['price'],
                'discount_percent' => $pct,
                'discountable' => $discountable,
            ];
        })->values();

        // Deals that apply by themselves, unless taken off this bill; the others ("packages") only when picked.
        $all = $this->deals->running($branch);
        $apply = array_map('intval', $dealChoice['apply'] ?? []);
        $skip = array_map('intval', $dealChoice['skip'] ?? []);
        $running = $all->filter(fn ($d) => $d->auto_apply ? ! in_array($d->id, $skip, true) : in_array($d->id, $apply, true))->values();
        $itemDeals = $this->deals->items($running, $lines);
        $manual = [];
        foreach ($lines as $i => $l) {
            $manual[$i] = (int) round(($l['gross'] - $itemDeals['discounts'][$i]) * $l['discount_percent'] / 100);
        }
        // Bill offers and the bill discount leave non-discountable items alone.
        $nets = fn (array $extra = []) => $lines->filter(fn ($l) => $l['discountable'])
            ->map(fn ($l, $i) => $l['gross'] - $itemDeals['discounts'][$i] - $manual[$i] - ($extra[$i] ?? 0))->all();
        $bill = $this->deals->bill($running, $nets());
        // Deals this bill would get but doesn't (picked off, or waiting to be picked): offered at the till.
        $available = [];
        if ($quoting && $all->count() > $running->count()) {
            $others = $all->reject(fn ($d) => $running->contains('id', $d->id));
            $could = $this->deals->items($all, $lines)['applied'];
            $couldBill = $this->deals->bill($all, $nets())['deal'];
            foreach ($others as $d) {
                if (isset($could[$d->id]) || $couldBill?->id === $d->id) {
                    $available[] = ['id' => $d->id, 'name' => $d->name, 'summary' => $d->describe(), 'auto_apply' => $d->auto_apply];
                }
            }
        }
        $billShares = $this->billDiscount($billDiscount, $nets($bill['lines']));

        $dealNames = [];
        foreach ($itemDeals['applied'] as $id => $d) {
            foreach ($d['lines'] as $i => $v) {
                $dealNames[$i][] = $d['name'];
            }
        }
        $auto = $running->pluck('auto_apply', 'id');
        $applied = collect($itemDeals['applied'])->map(fn ($d, $id) => ['id' => $id, 'name' => $d['name'], 'discount' => $d['discount'], 'auto_apply' => (bool) ($auto[$id] ?? true)])->values()->all();
        if ($bill['deal']) {
            $applied[] = ['id' => $bill['deal']->id, 'name' => $bill['deal']->name, 'discount' => $bill['discount'], 'auto_apply' => (bool) $bill['deal']->auto_apply];
            foreach ($bill['lines'] as $i => $v) {
                $dealNames[$i][] = $bill['deal']->name;
            }
        }

        $lines = $lines->map(function (array $l, int $i) use ($itemDeals, $manual, $bill, $billShares, $dealNames, $limit, $approved, $quoting) {
            $deal = $itemDeals['discounts'][$i] + ($bill['lines'][$i] ?? 0);
            $share = $billShares[$i] ?? 0;
            $own = $manual[$i] + $share;
            $discount = $deal + $own;
            $total = $l['gross'] - $discount;
            $rate = (float) $l['unit']->product->tax_rate;
            // What the staff gave on this line (its own % plus its share of the bill discount), as a % of what was left after deals.
            $base = $l['gross'] - $deal;
            $effective = $base > 0 ? round($own * 100 / $base, 2) : 0.0;
            $needsApproval = $limit !== null && $own > 0 && $effective > $limit + 0.01 && $effective > ($approved[$l['unit']->id] ?? -1) + 0.01;
            if ($needsApproval && ! $quoting) {
                throw new BusinessRuleException($limit > 0 ? "Discounts above {$limit}% need a manager’s approval." : 'Discounts need a manager’s approval.');
            }

            return [
                ...$l,
                'deal_discount' => $deal,
                'deal_names' => $dealNames[$i] ?? [],
                'bill_discount' => $share,
                'effective_percent' => $effective,
                'needs_approval' => $needsApproval,
                'discount_amount' => $discount,
                'tax_rate' => $rate,
                'tax_amount' => $rate > 0 ? (int) round($total * $rate / (100 + $rate)) : 0,
                'total' => $total,
            ];
        });

        return [
            'lines' => $lines,
            'deals' => $applied,
            'hints' => array_values(array_filter([...$itemDeals['hints'], $bill['hint']])),
            'limit' => $limit,
            'bill_discount' => array_sum($billShares),
            'available' => $available,
        ];
    }

    /**
     * A discount on the whole bill — `{ type: percent|amount, value }` (value: % or paisa) —
     * spread over the discountable lines by their value (the last line takes the rounding).
     *
     * @param  array<int, int>  $nets  line index → net paisa
     * @return array<int, int> line index → share
     */
    private function billDiscount(?array $bill, array $nets): array
    {
        $value = (float) ($bill['value'] ?? 0);
        if ($value <= 0) {
            return [];
        }
        $sum = array_sum(array_filter($nets, fn ($v) => $v > 0));
        if ($sum <= 0) {
            throw new BusinessRuleException('Nothing on this bill can be discounted.');
        }
        $off = ($bill['type'] ?? 'percent') === 'amount' ? min((int) round($value), $sum) : (int) round($sum * min($value, 100) / 100);
        $shares = [];
        $given = 0;
        $keys = array_keys(array_filter($nets, fn ($v) => $v > 0));
        foreach ($keys as $n => $i) {
            $share = $n === count($keys) - 1 ? $off - $given : (int) floor($off * $nets[$i] / $sum);
            $shares[$i] = $share;
            $given += $share;
        }

        return $shares;
    }

    /**
     * The manager's approval this sale relies on (`discount_request_id`): approved, for this
     * bill (`client_ref`), asked by this cashier at this branch, and not used yet (locked).
     */
    private function approval(Branch $branch, User $user, array $data): ?DiscountRequest
    {
        if (empty($data['discount_request_id'])) {
            return null;
        }
        $r = DiscountRequest::lockForUpdate()->find($data['discount_request_id']);
        if (! $r || $r->branch_id !== $branch->id || $r->requested_by !== $user->id || $r->client_ref !== $data['client_ref']) {
            throw new BusinessRuleException('That discount approval is not for this bill.');
        }
        if ($r->status !== DiscountRequest::APPROVED) {
            throw new BusinessRuleException(match ($r->status) {
                DiscountRequest::PENDING => 'The manager has not approved the discount yet.',
                DiscountRequest::REJECTED => 'The manager turned the discount down.',
                default => 'That discount approval has already been used.',
            });
        }

        return $r;
    }

    /** @return array{subtotal: int, discount_total: int, tax_total: int, rounding: int, total: int} */
    private function totals(Collection $lines): array
    {
        $net = $lines->sum('total');
        $rounding = Setting::get('sales')['round_to_rupee'] ? (int) (round($net / 100) * 100 - $net) : 0;

        return [
            'subtotal' => $lines->sum('gross'),
            'discount_total' => $lines->sum('discount_amount'),
            'tax_total' => $lines->sum('tax_amount'),
            'rounding' => $rounding,
            'total' => $net + $rounding,
        ];
    }

    /** @return array{0: list<array>, 1: int, 2: ?int, 3: int} payments, credit part, cash received, change */
    private function payments(array $data, int $total, array $settings): array
    {
        $payments = $data['payments'] ?? null;
        if (! $payments) {
            $payments = $total > 0 ? [['method' => 'cash', 'amount' => $total]] : [];
        }
        $allowed = [...$settings['payment_methods'], 'credit'];
        $seen = [];
        foreach ($payments as $p) {
            if (! in_array($p['method'], $allowed, true)) {
                throw new BusinessRuleException(PaymentMethods::label($p['method']).' is not accepted at the till.');
            }
            if (isset($seen[$p['method']])) {
                throw new BusinessRuleException(PaymentMethods::label($p['method']).' appears twice.');
            }
            $seen[$p['method']] = true;
        }
        $sum = array_sum(array_column($payments, 'amount'));
        if ($sum !== $total) {
            throw new BusinessRuleException('Payments add up to Rs '.number_format($sum / 100, 2).' but the bill is Rs '.number_format($total / 100, 2).'.');
        }
        $cash = (int) (collect($payments)->firstWhere('method', 'cash')['amount'] ?? 0);
        $credit = (int) (collect($payments)->firstWhere('method', 'credit')['amount'] ?? 0);
        $received = null;
        $change = 0;
        if ($cash > 0 && isset($data['amount_received'])) {
            $received = (int) $data['amount_received'];
            if ($received < $cash) {
                throw new BusinessRuleException('Cash received is less than the cash to pay (Rs '.number_format($cash / 100, 2).').');
            }
            $change = $received - $cash;
        }
        $rows = array_map(fn ($p) => [
            'method' => $p['method'],
            'amount' => (int) $p['amount'],
            'reference' => $p['method'] === 'cash' ? null : ($p['reference'] ?? null),
        ], $payments);

        return [$rows, $credit, $received, $change];
    }

    /** Credit limit, hold and overdue checks; a manager may override (logged). */
    private function checkCredit(?Customer $customer, int $credit, User $user, bool $override): void
    {
        if (! $customer) {
            throw new BusinessRuleException('Choose the customer to put this bill on account.');
        }
        $ageing = CustomerLedger::ageing([$customer->id])[$customer->id];
        $problems = [];
        if ($customer->is_on_hold) {
            $problems[] = 'the account is on hold';
        }
        if ($customer->credit_limit !== null && $customer->credit_limit < $ageing['balance'] + $credit) {
            $problems[] = 'this takes the balance to Rs '.number_format(($ageing['balance'] + $credit) / 100, 2).', over the limit of Rs '.number_format($customer->credit_limit / 100, 2);
        }
        if ($ageing['overdue'] > 0) {
            $problems[] = 'Rs '.number_format($ageing['overdue'] / 100, 2).' is overdue';
        }
        if (! $problems) {
            return;
        }
        $text = ucfirst(implode('; ', $problems)).'.';
        if (! $override || ! $user->can('customers:credit-override')) {
            throw new BusinessRuleException("{$customer->name}: {$text}".($user->can('customers:credit-override') ? ' Override to sell anyway.' : ' A manager can allow it.'));
        }
        Activity::log('customer.credit-override', "Credit sale for {$customer->name} allowed: {$text}", $customer);
    }

    private function customer(array $data): ?Customer
    {
        if (empty($data['customer_id'])) {
            return null;
        }
        $customer = Customer::with('priceList')->find($data['customer_id']);
        if (! $customer || ! $customer->is_active) {
            throw new BusinessRuleException('Customer not found or inactive.');
        }

        return $customer;
    }

    /**
     * Takes `$need` base units from these batches (earliest expiry first): what is on their
     * shelves first, then from the back store. `$shelf` / `$reserve` (batch id → left) are
     * updated. → [batch id → qty taken (in taking order), qty that came from the back store].
     *
     * @param  int[]  $order
     * @return array{0: array<int, int>, 1: int}
     */
    private function take(array $order, array &$shelf, array &$reserve, int $need): array
    {
        $taken = [];
        $fromReserve = 0;
        foreach ([false, true] as $back) {
            foreach ($order as $id) {
                if ($need === 0) {
                    break 2;
                }
                $n = min($back ? $reserve[$id] : $shelf[$id], $need);
                if ($n <= 0) {
                    continue;
                }
                if ($back) {
                    $reserve[$id] -= $n;
                    $fromReserve += $n;
                } else {
                    $shelf[$id] -= $n;
                }
                $taken[$id] = ($taken[$id] ?? 0) + $n;
                $need -= $n;
            }
        }

        return [$taken, $fromReserve];
    }

    /**
     * The sticker's batch, kept on the line only when it is a batch of this product here that
     * the line did not sell from (the system had sold it out: another batch went instead).
     */
    private function mismatchedSticker(array $l, Branch $branch, array $allocations): ?int
    {
        $id = $l['scanned_batch_id'] ?? null;
        if (! $id || collect($allocations)->contains(fn ($a) => $a[0]->id === $id)) {
            return null;
        }

        return Batch::where('id', $id)->where('branch_id', $branch->id)->where('product_id', $l['unit']->product_id)->exists() ? $id : null;
    }

    /** Unit price per base unit above the batch's MRP (half a paisa of slack for rounding). */
    private function aboveMrp(int $unitPrice, ProductUnit $unit, Batch $batch): bool
    {
        return $batch->mrp !== null && (float) $batch->mrp > 0 && $unitPrice / $unit->multiplier > (float) $batch->mrp + 0.5;
    }

    /** 23 tablets as a Strip ×10 line → "2 Strip 3 Tablet"-ish: whole units of the line, then loose. */
    private function qtyText(int $base, ProductUnit $unit): string
    {
        if ($unit->multiplier === 1) {
            return "{$base} {$unit->name}";
        }
        $whole = intdiv($base, $unit->multiplier);
        $rest = $base % $unit->multiplier;

        if ($whole === 0) {
            return "{$rest} loose";
        }

        return "{$whole} {$unit->name}".($rest ? " + {$rest} loose" : '');
    }

    private function lineOut(array $l): array
    {
        return [
            'product_unit_id' => $l['unit']->id,
            'product_id' => $l['unit']->product_id,
            'name' => $l['unit']->product->displayName(),
            'unit' => $l['unit']->name,
            'multiplier' => $l['unit']->multiplier,
            'quantity' => $l['quantity'],
            'batch_id' => $l['batch_id'],
            'unit_price' => $l['unit_price'],
            'price_source' => $l['price_source'],
            'discount_percent' => $l['discount_percent'],
            'discount_amount' => $l['discount_amount'],
            'deal_discount' => $l['deal_discount'],
            'deals' => $l['deal_names'],
            'bill_discount' => $l['bill_discount'],
            'effective_percent' => $l['effective_percent'],
            'discountable' => $l['discountable'],
            'needs_approval' => $l['needs_approval'],
            'tax_amount' => $l['tax_amount'],
            'total' => $l['total'],
        ];
    }

    private function submitFiscal(Sale $sale): void
    {
        try {
            $status = $this->fiscal->submit($sale);
        } catch (\Throwable $e) {
            report($e);
            $status = 'failed';
        }
        if ($status !== $sale->fiscal_status) {
            $sale->update(['fiscal_status' => $status]);
        }
    }
}
