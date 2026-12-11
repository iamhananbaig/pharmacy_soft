<?php

namespace App\Services;

use App\Exceptions\BusinessRuleException;
use App\Models\Branch;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SaleItemBatch;
use App\Models\SaleReturn;
use App\Models\SaleReturnItem;
use App\Models\Setting;
use App\Models\User;
use App\Support\Activity;
use App\Support\CustomerLedger;
use App\Support\Sequence;
use Illuminate\Support\Facades\DB;

/**
 * Items brought back. Stock goes back to the batches the line was sold from (last taken,
 * first back); the refund is the line's share of what was paid for it.
 */
class SaleReturnService
{
    public function __construct(private readonly StockService $stock) {}

    /**
     * `$data`: client_ref?, reason?, refund_method? (default: on account if the sale was, else
     * cash), items: [{ sale_item_id, base_qty }].
     *
     * @return array{return: SaleReturn, replayed: bool}
     */
    public function create(Sale $sale, Branch $branch, User $user, array $data): array
    {
        if (! empty($data['client_ref']) && ($existing = SaleReturn::where('branch_id', $branch->id)->where('client_ref', $data['client_ref'])->first())) {
            return ['return' => $existing, 'replayed' => true];
        }

        $return = DB::transaction(function () use ($sale, $branch, $user, $data) {
            $sale = Sale::whereKey($sale->id)->lockForUpdate()->firstOrFail();
            if ($sale->voided_at) {
                throw new BusinessRuleException("{$sale->number} was voided — nothing to return.");
            }
            if ($sale->branch_id !== $branch->id) {
                throw new BusinessRuleException("{$sale->number} was sold at another branch; return it there.");
            }
            $method = $data['refund_method'] ?? ($sale->credit_amount > 0 && $sale->customer_id ? 'credit' : 'cash');
            if ($method === 'credit' && ! $sale->customer_id) {
                throw new BusinessRuleException('This sale has no customer account to credit. Refund in cash instead.');
            }
            if ($method !== 'credit' && ! in_array($method, Setting::get('sales')['payment_methods'], true)) {
                throw new BusinessRuleException('That refund method is not used at the till.');
            }

            $items = SaleItem::with(['batches', 'product'])->where('sale_id', $sale->id)->whereIn('id', array_column($data['items'], 'sale_item_id'))->get()->keyBy('id');
            $plan = [];
            $batchIds = [];
            foreach ($data['items'] as $in) {
                $item = $items[$in['sale_item_id']] ?? throw new BusinessRuleException('A line is not on this sale.');
                $qty = (int) $in['base_qty'];
                $open = $item->base_qty - $item->returned_qty;
                if ($qty <= 0 || $qty > $open) {
                    throw new BusinessRuleException("{$item->product->displayName()}: at most {$open} can be returned.");
                }
                $plan[] = [$item, $qty];
                $batchIds = [...$batchIds, ...$item->batches->pluck('batch_id')->all()];
            }
            $batches = $this->stock->lockBatches($branch, $batchIds);

            $return = SaleReturn::create([
                'branch_id' => $branch->id,
                'sale_id' => $sale->id,
                'number' => Sequence::document('RET', $branch),
                'client_ref' => $data['client_ref'] ?? null,
                'reason' => $data['reason'] ?? null,
                'refund_method' => $method,
                'total' => 0,
                'user_id' => $user->id,
            ]);
            $total = 0;
            foreach ($plan as [$item, $qty]) {
                $refunded = (int) SaleReturnItem::where('sale_item_id', $item->id)->sum('amount');
                $amount = $qty === $item->base_qty - $item->returned_qty
                    ? $item->total - $refunded // the rest of the line: exactly what is left of it
                    : (int) round($item->total * $qty / $item->base_qty);
                $left = $qty;
                foreach ($item->batches->sortByDesc('id') as $sib) {
                    /** @var SaleItemBatch $sib */
                    $n = min($left, $sib->qty - $sib->returned_qty);
                    if ($n <= 0) {
                        continue;
                    }
                    $this->stock->add($batches[$sib->batch_id], $n, 'sale-return', $return, "Return of {$sale->number}");
                    $sib->increment('returned_qty', $n);
                    $left -= $n;
                    if ($left === 0) {
                        break;
                    }
                }
                $item->increment('returned_qty', $qty);
                $return->items()->create(['sale_item_id' => $item->id, 'base_qty' => $qty, 'amount' => $amount]);
                $total += $amount;
            }
            // Cash goes back in whole rupees, like the bill was paid (no paisa in the drawer).
            $rounding = $method === 'cash' && Setting::get('sales')['round_to_rupee'] ? (int) (round($total / 100) * 100 - $total) : 0;
            $total += $rounding;
            $return->update(['total' => $total, 'rounding' => $rounding]);
            app(Bookkeeper::class)->saleReturn($return);
            if ($method === 'credit' && $total > 0) {
                CustomerLedger::post($sale->customer, $branch, 'return', -$total, "{$return->number} (return on {$sale->number})", $return, $sale->customer_contact_id);
            }
            Activity::log('sale.returned', "Return {$return->number} on {$sale->number}: Rs ".number_format($total / 100, 2)." refunded ({$method})", $return);

            return $return;
        });

        return ['return' => $return, 'replayed' => false];
    }
}
