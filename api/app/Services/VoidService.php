<?php

namespace App\Services;

use App\Exceptions\BusinessRuleException;
use App\Models\Branch;
use App\Models\Sale;
use App\Models\SaleItemBatch;
use App\Models\User;
use App\Models\VoidRequest;
use App\Support\Activity;
use App\Support\CustomerLedger;
use Illuminate\Support\Facades\DB;

/**
 * Cancelling a whole sale: someone asks, a manager approves — then every batch gets back
 * exactly what the sale took and any amount put on account is taken off. A sale with
 * returns can't be voided (return the rest instead).
 */
class VoidService
{
    public function __construct(private readonly StockService $stock) {}

    public function request(Sale $sale, User $user, string $reason): VoidRequest
    {
        $request = DB::transaction(function () use ($sale, $user, $reason) {
            $sale = Sale::whereKey($sale->id)->lockForUpdate()->firstOrFail();
            $this->assertVoidable($sale);
            if ($sale->voidRequests()->where('status', VoidRequest::PENDING)->exists()) {
                throw new BusinessRuleException('A void request for this sale is already waiting.');
            }
            $request = VoidRequest::create(['sale_id' => $sale->id, 'requested_by' => $user->id, 'reason' => $reason]);
            Activity::log('void.requested', "Asked to void {$sale->number} (Rs ".number_format($sale->total / 100, 2)."): {$reason}", $sale);

            return $request;
        });

        // A manager asking doesn't need to wait for themselves.
        return $user->can('sales:void-approve') ? $this->approve($request, $user, null) : $request;
    }

    public function approve(VoidRequest $request, User $reviewer, ?string $note): VoidRequest
    {
        return DB::transaction(function () use ($request, $reviewer, $note) {
            $request = $this->pending($request);
            $sale = Sale::with(['items.batches', 'customer'])->whereKey($request->sale_id)->lockForUpdate()->firstOrFail();
            $this->assertVoidable($sale);
            $branch = Branch::findOrFail($sale->branch_id);

            $taken = $sale->items->flatMap->batches;
            $batches = $this->stock->lockBatches($branch, $taken->pluck('batch_id')->all());
            foreach ($taken as $sib) {
                /** @var SaleItemBatch $sib */
                $this->stock->add($batches[$sib->batch_id], $sib->qty, 'void', $sale, "Void of {$sale->number}");
            }
            if ($sale->credit_amount > 0 && $sale->customer) {
                CustomerLedger::post($sale->customer, $branch, 'sale-void', -$sale->credit_amount, "{$sale->number} voided", $sale, $sale->customer_contact_id);
            }
            $sale->update(['voided_at' => now(), 'voided_by' => $reviewer->id]);
            $request->update(['status' => VoidRequest::APPROVED, 'reviewed_by' => $reviewer->id, 'review_note' => $note, 'reviewed_at' => now()]);
            Activity::log('void.approved', "Voided {$sale->number} (Rs ".number_format($sale->total / 100, 2).')', $sale);

            return $request;
        });
    }

    public function reject(VoidRequest $request, User $reviewer, ?string $note): VoidRequest
    {
        return DB::transaction(function () use ($request, $reviewer, $note) {
            $request = $this->pending($request);
            $request->update(['status' => VoidRequest::REJECTED, 'reviewed_by' => $reviewer->id, 'review_note' => $note, 'reviewed_at' => now()]);
            Activity::log('void.rejected', 'Rejected the void of sale #'.$request->sale_id, $request);

            return $request;
        });
    }

    private function pending(VoidRequest $request): VoidRequest
    {
        $request = VoidRequest::whereKey($request->id)->lockForUpdate()->firstOrFail();
        if ($request->status !== VoidRequest::PENDING) {
            throw new BusinessRuleException("This request was already {$request->status}.");
        }

        return $request;
    }

    private function assertVoidable(Sale $sale): void
    {
        if ($sale->voided_at) {
            throw new BusinessRuleException("{$sale->number} is already voided.");
        }
        if ($sale->returns()->exists()) {
            throw new BusinessRuleException("Items from {$sale->number} were returned — return the rest instead of voiding.");
        }
    }
}
