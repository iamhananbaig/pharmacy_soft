<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\ReturnRequest;
use App\Models\SaleItem;
use App\Services\ReturnRequestService;
use App\Support\PaymentMethods;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Return requests of the active branch 🏬. Approvers (`sales:return-approve`) see all; others their own. */
class ReturnRequestController extends Controller
{
    public function __construct(private readonly ReturnRequestService $requests) {}

    /** Paginated, newest first. `?status=pending|approved|rejected|cancelled&per_page`. */
    public function index(Request $request)
    {
        $request->validate([
            'status' => ['nullable', Rule::in([ReturnRequest::PENDING, ReturnRequest::APPROVED, ReturnRequest::REJECTED, ReturnRequest::CANCELLED])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $user = $request->user();

        return ReturnRequest::with(['sale.cashier:id,name', 'requester:id,name', 'reviewer:id,name', 'saleReturn:id,number,total,refund_method'])
            ->where('branch_id', $this->branch($request)->id)
            ->when(! $user->can('sales:return-approve'), fn ($q) => $q->where('requested_by', $user->id))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->status))
            ->orderByDesc('id')
            ->paginate($request->integer('per_page', 25))
            ->through(fn (ReturnRequest $r) => $this->row($r));
    }

    public function show(Request $request, ReturnRequest $returnRequest): array
    {
        $this->own($request, $returnRequest);

        return $this->row($returnRequest);
    }

    /** `{ note? }` — makes the return. */
    public function approve(Request $request, ReturnRequest $returnRequest): array
    {
        $this->own($request, $returnRequest);
        $note = $request->validate(['note' => ['nullable', 'string', 'max:255']])['note'] ?? null;

        return $this->row($this->requests->approve($returnRequest, $request->user(), $note)->refresh());
    }

    /** `{ note? }` */
    public function reject(Request $request, ReturnRequest $returnRequest): array
    {
        $this->own($request, $returnRequest);
        $note = $request->validate(['note' => ['nullable', 'string', 'max:255']])['note'] ?? null;

        return $this->row($this->requests->reject($returnRequest, $request->user(), $note)->refresh());
    }

    /** The person who asked (or an approver) withdraws it. */
    public function cancel(Request $request, ReturnRequest $returnRequest): array
    {
        $this->own($request, $returnRequest);
        abort_unless($returnRequest->requested_by === $request->user()->id || $request->user()->can('sales:return-approve'), 403);

        return $this->row($this->requests->cancel($returnRequest)->refresh());
    }

    private function own(Request $request, ReturnRequest $r): void
    {
        abort_if($r->branch_id !== $this->branch($request)->id, 404);
        abort_if(! $request->user()->can('sales:return-approve') && $r->requested_by !== $request->user()->id, 404);
    }

    private function branch(Request $request): Branch
    {
        return $request->attributes->get('branch');
    }

    private function row(ReturnRequest $r): array
    {
        $r->loadMissing(['sale.cashier:id,name', 'requester:id,name', 'reviewer:id,name', 'saleReturn:id,number,total,refund_method']);
        $lines = SaleItem::with(['product', 'unit'])->whereIn('id', array_column($r->items, 'sale_item_id'))->get()->keyBy('id');
        $method = $r->saleReturn?->refund_method ?? $r->refund_method ?? ($r->sale->credit_amount > 0 && $r->sale->customer_id ? 'credit' : 'cash');

        return [
            'id' => $r->id,
            'status' => $r->status,
            'reason' => $r->reason,
            'amount' => $r->amount,
            'refund_method' => $method,
            'refund_label' => PaymentMethods::label($method),
            'items' => collect($r->items)->map(function ($i) use ($lines) {
                $l = $lines[$i['sale_item_id']] ?? null;
                $mult = max(1, (int) ($l?->unit?->multiplier ?? 1));

                return [
                    'sale_item_id' => $i['sale_item_id'], 'base_qty' => $i['base_qty'],
                    'product' => $l?->product?->displayName(), 'unit' => $l?->unit?->name,
                    'quantity' => $i['base_qty'] % $mult === 0 ? intdiv($i['base_qty'], $mult) : round($i['base_qty'] / $mult, 2),
                ];
            })->values(),
            'sale' => ['id' => $r->sale->id, 'number' => $r->sale->number, 'total' => $r->sale->total, 'cashier' => $r->sale->cashier?->name, 'created_at' => $r->sale->created_at],
            'return' => $r->saleReturn ? ['id' => $r->saleReturn->id, 'number' => $r->saleReturn->number, 'total' => $r->saleReturn->total] : null,
            'requested_by' => $r->requester->name,
            'reviewed_by' => $r->reviewer?->name,
            'review_note' => $r->review_note,
            'created_at' => $r->created_at,
            'reviewed_at' => $r->reviewed_at,
        ];
    }
}
