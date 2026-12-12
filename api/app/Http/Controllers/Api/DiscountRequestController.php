<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\DiscountRequest;
use App\Services\SaleService;
use App\Support\Activity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * A bill's discount over the branch limit, sent to a manager (`sales:discount-override`) of the
 * active branch 🏬. The till waits (polls `show`) or holds the bill; once approved it sells
 * with `discount_request_id`. Approvers see every request of the branch; cashiers their own.
 */
class DiscountRequestController extends Controller
{
    public function __construct(private readonly SaleService $sales) {}

    /** `?status=pending|approved|rejected|used|cancelled` → newest first, 50. */
    public function index(Request $request): array
    {
        $request->validate(['status' => ['nullable', Rule::in([DiscountRequest::PENDING, DiscountRequest::APPROVED, DiscountRequest::REJECTED, DiscountRequest::USED, DiscountRequest::CANCELLED])]]);
        $user = $request->user();

        return DiscountRequest::with(['requester:id,name', 'reviewer:id,name', 'customer:id,name', 'sale:id,number'])
            ->where('branch_id', $this->branch($request)->id)
            ->when(! $user->can('sales:discount-override'), fn ($q) => $q->where('requested_by', $user->id))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->status))
            ->when(! $request->filled('status'), fn ($q) => $q->where('created_at', '>=', now()->subDays(7)))
            ->orderByDesc('id')->limit(50)->get()
            ->map(fn (DiscountRequest $r) => $this->row($r))->all();
    }

    /**
     * `{ client_ref, items (as for a sale), bill_discount?, customer_id?, note? }` → 201 pending. The bill is
     * priced as the till sees it; a newer request for the same bill replaces a pending one.
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'client_ref' => ['required', 'uuid'],
            'customer_id' => ['nullable', 'integer'],
            'note' => ['nullable', 'string', 'max:255'],
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.product_unit_id' => ['required', 'integer'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            'items.*.discount_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'bill_discount' => ['nullable', 'array'],
            'bill_discount.type' => ['required_with:bill_discount', Rule::in(['percent', 'amount'])],
            'bill_discount.value' => ['required_with:bill_discount', 'numeric', 'min:0', 'max:100000000'],
            'deals' => ['nullable', 'array'],
            'deals.apply' => ['nullable', 'array', 'max:50'],
            'deals.apply.*' => ['integer'],
            'deals.skip' => ['nullable', 'array', 'max:50'],
            'deals.skip.*' => ['integer'],
        ]);
        $branch = $this->branch($request);
        $user = $request->user();
        $customer = ! empty($data['customer_id']) ? Customer::with('priceList')->find($data['customer_id']) : null;
        $items = array_map(fn ($i) => ['product_unit_id' => (int) $i['product_unit_id'], 'quantity' => (int) $i['quantity'], 'discount_percent' => round((float) ($i['discount_percent'] ?? 0), 2)], $data['items']);
        $billDiscount = $data['bill_discount'] ?? null;
        $quote = $this->sales->quote($branch, $user, $items, $customer, billDiscount: $billDiscount, dealChoice: $data['deals'] ?? null);
        // What the manager approves per line: its own % plus its share of the bill discount.
        foreach ($quote['lines'] as $i => $l) {
            $items[$i]['effective_percent'] = $l['effective_percent'];
        }
        if (! $quote['needs_approval']) {
            throw new BusinessRuleException('This bill’s discount is within your limit — no approval needed.');
        }

        DiscountRequest::where('branch_id', $branch->id)->where('client_ref', $data['client_ref'])->where('status', DiscountRequest::PENDING)
            ->update(['status' => DiscountRequest::CANCELLED]);
        $r = DiscountRequest::create([
            'branch_id' => $branch->id,
            'requested_by' => $user->id,
            'client_ref' => $data['client_ref'],
            'customer_id' => $customer?->id,
            'items' => $items,
            'bill_discount' => $billDiscount,
            'lines' => collect($quote['lines'])->map(fn ($l) => [
                'name' => $l['name'], 'unit' => $l['unit'], 'quantity' => $l['quantity'], 'unit_price' => $l['unit_price'],
                'discount_percent' => $l['discount_percent'], 'bill_discount' => $l['bill_discount'], 'effective_percent' => $l['effective_percent'],
                'discount_amount' => $l['discount_amount'], 'total' => $l['total'],
                'over_limit' => $l['needs_approval'],
            ])->all(),
            'gross' => $quote['subtotal'],
            'discount' => $quote['discount_total'],
            'limit_percent' => $quote['discount_limit'] ?? 0,
            'note' => $data['note'] ?? null,
        ]);
        Activity::log('discount-request.requested', 'Asked for a discount of Rs '.number_format($r->discount / 100, 2).' on a Rs '.number_format($r->gross / 100, 2).' bill'
            .($r->note ? " — {$r->note}" : ''), $r);

        return response()->json($this->row($r->load('requester:id,name')), 201);
    }

    /** One request (the till polls this while it waits). */
    public function show(Request $request, DiscountRequest $discountRequest): array
    {
        $this->own($request, $discountRequest);

        return $this->row($discountRequest->load(['requester:id,name', 'reviewer:id,name', 'customer:id,name', 'sale:id,number']));
    }

    /** `{ note? }` */
    public function approve(Request $request, DiscountRequest $discountRequest): array
    {
        return $this->review($request, $discountRequest, DiscountRequest::APPROVED);
    }

    /** `{ note? }` */
    public function reject(Request $request, DiscountRequest $discountRequest): array
    {
        return $this->review($request, $discountRequest, DiscountRequest::REJECTED);
    }

    /** The cashier withdraws a pending request (the customer left, the bill changed). */
    public function cancel(Request $request, DiscountRequest $discountRequest): array
    {
        $this->own($request, $discountRequest);
        if ($discountRequest->requested_by !== $request->user()->id && ! $request->user()->can('sales:discount-override')) {
            abort(403);
        }
        if (in_array($discountRequest->status, [DiscountRequest::PENDING, DiscountRequest::APPROVED], true)) {
            $was = $discountRequest->status;
            $discountRequest->update(['status' => DiscountRequest::CANCELLED]);
            Activity::log('discount-request.cancelled', "Cancelled a {$was} discount of Rs ".number_format($discountRequest->discount / 100, 2), $discountRequest);
        }

        return $this->row($discountRequest->refresh());
    }

    private function review(Request $request, DiscountRequest $r, string $status): array
    {
        $this->own($request, $r);
        $note = $request->validate(['note' => ['nullable', 'string', 'max:255']])['note'] ?? null;
        if ($r->status !== DiscountRequest::PENDING) {
            throw new BusinessRuleException("This request is already {$r->status}.");
        }
        $r->update(['status' => $status, 'reviewed_by' => $request->user()->id, 'review_note' => $note, 'reviewed_at' => now()]);
        $r->load('requester:id,name');
        Activity::log("discount-request.{$status}", ucfirst($status).' discount of Rs '.number_format($r->discount / 100, 2)
            .' on a Rs '.number_format($r->gross / 100, 2)." bill asked by {$r->requester->name}".($note ? " — {$note}" : ''), $r);

        return $this->row($r->load(['reviewer:id,name', 'customer:id,name', 'sale:id,number']));
    }

    private function row(DiscountRequest $r): array
    {
        return [
            'id' => $r->id,
            'status' => $r->status,
            'client_ref' => $r->client_ref,
            'requested_by' => $r->requester?->name,
            'customer' => $r->customer?->name,
            'lines' => $r->lines,
            'bill_discount' => $r->bill_discount,
            'gross' => $r->gross,
            'discount' => $r->discount,
            'discount_percent' => $r->gross > 0 ? round($r->discount * 100 / $r->gross, 1) : 0,
            'limit_percent' => $r->limit_percent,
            'note' => $r->note,
            'reviewed_by' => $r->reviewer?->name,
            'review_note' => $r->review_note,
            'reviewed_at' => $r->reviewed_at,
            'sale' => $r->sale ? ['id' => $r->sale->id, 'number' => $r->sale->number] : null,
            'created_at' => $r->created_at,
        ];
    }

    private function own(Request $request, DiscountRequest $r): void
    {
        abort_if($r->branch_id !== $this->branch($request)->id, 404);
        $user = $request->user();
        abort_if($r->requested_by !== $user->id && ! $user->can('sales:discount-override'), 404);
    }

    private function branch(Request $request): Branch
    {
        return $request->attributes->get('branch');
    }
}
