<?php

namespace App\Services;

use App\Exceptions\BusinessRuleException;
use App\Models\Branch;
use App\Models\CashClosing;
use App\Models\ReturnRequest;
use App\Models\Sale;
use App\Models\SaleItemBatch;
use App\Models\User;
use App\Models\VoidRequest;
use App\Support\Activity;
use App\Support\CustomerLedger;
use Illuminate\Support\Facades\DB;

/**
 * Cancelling a whole sale: someone asks, a manager approves — then every batch gets back
 * exactly what the sale took and any amount put on account is taken off. Only on the day
 * of the sale and before the cashier's drawer is closed, so closed days never change; a
 * sale with returns can't be voided either. Otherwise: a return.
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
        // Past days' figures are final: a void would rewrite them. Afterwards it's a return,
        // which counts on the day it is entered.
        if (! $sale->created_at->isToday()) {
            throw new BusinessRuleException("{$sale->number} is from ".$sale->created_at->format('d-M-Y').' — past days are closed. Take the items back as a return instead.');
        }
        // A bill in a shift whose drawer was already counted is final too.
        if (CashClosing::where('branch_id', $sale->branch_id)->where('user_id', $sale->user_id)->whereDate('date', $sale->created_at->toDateString())
            ->where('period_to', '>=', $sale->created_at)->exists()) {
            throw new BusinessRuleException('This bill’s shift is already closed — the drawer was counted. Take the items back as a return instead.');
        }
        if (ReturnRequest::where('sale_id', $sale->id)->where('status', ReturnRequest::PENDING)->exists()) {
            throw new BusinessRuleException("A return on {$sale->number} is waiting for approval — settle it first.");
        }
        if ($sale->returns()->exists()) {
            throw new BusinessRuleException("Items from {$sale->number} were returned — return the rest instead of voiding.");
        }
    }
}
