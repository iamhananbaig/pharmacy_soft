<?php

namespace App\Services;

use App\Exceptions\BusinessRuleException;
use App\Models\Branch;
use App\Models\ReturnRequest;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\User;
use App\Support\Activity;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Returns with approval: `request()` only records what is asked for (no stock or money moves);
 * `approve()` makes the return through SaleReturnService, in the name of the person who asked.
 */
class ReturnRequestService
{
    public function __construct(private readonly SaleReturnService $returns) {}

    /** `$data`: reason, refund_method?, client_ref?, items: [{ sale_item_id, base_qty }]. */
    public function request(Sale $sale, Branch $branch, User $user, array $data): ReturnRequest
    {
        return DB::transaction(function () use ($sale, $branch, $user, $data) {
            $sale = Sale::whereKey($sale->id)->lockForUpdate()->firstOrFail();
            if ($sale->voided_at) {
                throw new BusinessRuleException("{$sale->number} was voided — nothing to return.");
            }
            if ($sale->branch_id !== $branch->id) {
                throw new BusinessRuleException("{$sale->number} was sold at another branch; return it there.");
            }
            if (ReturnRequest::where('sale_id', $sale->id)->where('status', ReturnRequest::PENDING)->exists()) {
                throw new BusinessRuleException("A return on {$sale->number} is already waiting for approval.");
            }
            $items = SaleItem::with('product')->where('sale_id', $sale->id)->whereIn('id', array_column($data['items'], 'sale_item_id'))->get()->keyBy('id');
            $amount = 0;
            foreach ($data['items'] as $in) {
                $item = $items[$in['sale_item_id']] ?? throw new BusinessRuleException('A line is not on this sale.');
                $open = $item->base_qty - $item->returned_qty;
                if ($in['base_qty'] <= 0 || $in['base_qty'] > $open) {
                    throw new BusinessRuleException("{$item->product->displayName()}: at most {$open} can be returned.");
                }
                $amount += (int) round($item->total * $in['base_qty'] / max(1, $item->base_qty));
            }
            $request = ReturnRequest::create([
                'branch_id' => $branch->id, 'sale_id' => $sale->id, 'requested_by' => $user->id,
                'client_ref' => $data['client_ref'] ?? (string) Str::uuid(), 'reason' => $data['reason'],
                'refund_method' => $data['refund_method'] ?? null,
                'items' => array_map(fn ($i) => ['sale_item_id' => (int) $i['sale_item_id'], 'base_qty' => (int) $i['base_qty']], $data['items']),
                'amount' => $amount,
            ]);
            Activity::log('return.requested', "Asked to take back items of {$sale->number} (about Rs ".number_format($amount / 100, 2)."): {$data['reason']}", $request);

            return $request;
        });
    }

    /** Makes the return (stock back, refund, customer ledger) as the person who asked. */
    public function approve(ReturnRequest $request, User $reviewer, ?string $note): ReturnRequest
    {
        return DB::transaction(function () use ($request, $reviewer, $note) {
            $request = $this->pending($request);
            $sale = Sale::findOrFail($request->sale_id);
            ['return' => $return] = $this->returns->create($sale, Branch::findOrFail($request->branch_id), User::findOrFail($request->requested_by), [
                'client_ref' => $request->client_ref, 'reason' => $request->reason, 'refund_method' => $request->refund_method, 'items' => $request->items,
            ]);
            $request->update(['status' => ReturnRequest::APPROVED, 'reviewed_by' => $reviewer->id, 'review_note' => $note, 'reviewed_at' => now(), 'sale_return_id' => $return->id]);
            Activity::log('return.approved', "Approved return {$return->number} on {$sale->number}: Rs ".number_format($return->total / 100, 2).($note ? " — {$note}" : ''), $request);

            return $request;
        });
    }

    public function reject(ReturnRequest $request, User $reviewer, ?string $note): ReturnRequest
    {
        return DB::transaction(function () use ($request, $reviewer, $note) {
            $request = $this->pending($request);
            $request->update(['status' => ReturnRequest::REJECTED, 'reviewed_by' => $reviewer->id, 'review_note' => $note, 'reviewed_at' => now()]);
            Activity::log('return.rejected', "Rejected the return on {$request->sale->number}".($note ? " — {$note}" : ''), $request);

            return $request;
        });
    }

    /** The person who asked withdraws it (the customer left, wrong items). */
    public function cancel(ReturnRequest $request): ReturnRequest
    {
        return DB::transaction(function () use ($request) {
            $request = $this->pending($request);
            $request->update(['status' => ReturnRequest::CANCELLED]);
            Activity::log('return.cancelled', "Cancelled the return request on {$request->sale->number}", $request);

            return $request;
        });
    }

    private function pending(ReturnRequest $request): ReturnRequest
    {
        $request = ReturnRequest::whereKey($request->id)->lockForUpdate()->firstOrFail();
        if ($request->status !== ReturnRequest::PENDING) {
            throw new BusinessRuleException("This request was already {$request->status}.");
        }

        return $request;
    }
}
