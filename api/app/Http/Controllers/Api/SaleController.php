<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\DiscountRequest;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SaleReturn;
use App\Models\Setting;
use App\Models\VoidRequest;
use App\Services\ReturnRequestService;
use App\Services\SaleReturnService;
use App\Services\SaleService;
use App\Services\VoidService;
use App\Support\Activity;
use App\Support\PaymentMethods;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Sales of the active branch 🏬. Without `sales:view` a user sees only their own sales.
 * Money in paisa.
 */
class SaleController extends Controller
{
    /** Days before today counter staff (no `sales:view`) still see in their own sales. */
    private const COUNTER_DAYS = 2;

    public function __construct(private readonly SaleService $sales) {}

    /** Paginated, newest first. `?search` (invoice no., patient) `&date=Y-m-d&user_id&customer_id&status=voided|returned`. */
    public function index(Request $request)
    {
        $request->validate([
            'search' => ['nullable', 'string', 'max:50'],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'user_id' => ['nullable', 'integer'],
            'customer_id' => ['nullable', 'integer'],
            'status' => ['nullable', 'in:voided,returned,credit'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);
        $user = $request->user();
        $search = trim((string) $request->input('search'));

        return Sale::with(['cashier:id,name', 'customer:id,code,name', 'payments'])->withCount(['items', 'returns'])
            ->where('branch_id', $this->branch($request)->id)
            ->when(! $user->can('sales:view'), fn ($q) => $q->where('user_id', $user->id)->where('created_at', '>=', $this->oldestVisible($request)))
            ->when($request->filled('user_id'), fn ($q) => $q->where('user_id', $request->user_id))
            ->when($request->filled('customer_id'), fn ($q) => $q->where('customer_id', $request->customer_id))
            ->when($request->filled('date'), fn ($q) => $q->whereDate('created_at', $request->date))
            ->when($request->filled('from'), fn ($q) => $q->where('created_at', '>=', $request->from))
            ->when($request->filled('to'), fn ($q) => $q->where('created_at', '<', date('Y-m-d', strtotime($request->to.' +1 day'))))
            ->when($request->status === 'voided', fn ($q) => $q->whereNotNull('voided_at'))
            ->when($request->status === 'returned', fn ($q) => $q->has('returns'))
            ->when($request->status === 'credit', fn ($q) => $q->where('credit_amount', '>', 0))
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->where('number', 'like', "%{$search}%")->orWhere('patient_name', 'like', "%{$search}%")))
            ->orderByDesc('id')
            ->paginate($request->integer('per_page', 25))
            ->through(fn (Sale $s) => $this->summary($s));
    }

    /**
     * A day's sales at the branch as separate rows: every bill made that day (+), every bill voided
     * that day (−) and every return taken that day (−, under its bill's number) — newest first.
     * Cashiers without `sales:view` see their own. `?date` (default today) → `{ date, rows: [{ type:
     * sale|void|return, sale_id, number, return_number?, at, items, amount, payments: { method: paisa },
     * customer, cashier }], totals: { sales, sales_count, voids, voids_count, returns, returns_count,
     * net, payments: { method: paisa } } }`; payments are net of voids and refunds.
     */
    public function day(Request $request): array
    {
        $date = $request->validate(['date' => ['nullable', 'date_format:Y-m-d']])['date'] ?? today()->toDateString();
        $user = $request->user();
        $own = ! $user->can('sales:view');
        if ($own && $date < $this->oldestVisible($request)) {
            throw new BusinessRuleException('You can see sales of today and the two days before. For an older bill, type or scan its receipt number.');
        }
        $branch = $this->branch($request);
        $base = fn () => Sale::with(['cashier:id,name', 'customer:id,name', 'payments', 'voider:id,name'])->withCount('items')->where('branch_id', $branch->id);
        $pays = fn (Sale $s, int $sign) => $s->payments->groupBy('method')->map(fn ($p) => $sign * (int) $p->sum('amount'))->all();
        $who = fn (Sale $s) => $s->customer?->name ?? $s->patient_name;

        $rows = collect();
        foreach ($base()->whereDate('created_at', $date)->when($own, fn ($q) => $q->where('user_id', $user->id))->get() as $s) {
            $rows->push(['type' => 'sale', 'sale_id' => $s->id, 'number' => $s->number, 'return_number' => null, 'at' => $s->created_at, 'items' => $s->items_count,
                'amount' => $s->total, 'payments' => $pays($s, 1), 'customer' => $who($s), 'cashier' => $s->cashier?->name]);
        }
        foreach ($base()->whereNotNull('voided_at')->whereDate('voided_at', $date)->when($own, fn ($q) => $q->where('user_id', $user->id))->get() as $s) {
            $rows->push(['type' => 'void', 'sale_id' => $s->id, 'number' => $s->number, 'return_number' => null, 'at' => $s->voided_at, 'items' => $s->items_count,
                'amount' => -$s->total, 'payments' => $pays($s, -1), 'customer' => $who($s), 'cashier' => $s->voider?->name ?? $s->cashier?->name]);
        }
        $returns = SaleReturn::with(['sale.customer:id,name', 'user:id,name'])->withCount('items')->where('branch_id', $branch->id)->whereDate('created_at', $date)
            ->when($own, fn ($q) => $q->where('user_id', $user->id))->get();
        foreach ($returns as $r) {
            $rows->push(['type' => 'return', 'sale_id' => $r->sale_id, 'number' => $r->sale->number, 'return_number' => $r->number, 'at' => $r->created_at, 'items' => $r->items_count,
                'amount' => -$r->total, 'payments' => [$r->refund_method => -$r->total], 'customer' => $who($r->sale), 'cashier' => $r->user?->name]);
        }
        $rows = $rows->sortByDesc(fn ($r) => $r['at']->format('YmdHis').['sale' => 0, 'void' => 1, 'return' => 2][$r['type']])->values();

        $byMethod = [];
        foreach ($rows as $r) {
            foreach ($r['payments'] as $m => $a) {
                $byMethod[$m] = ($byMethod[$m] ?? 0) + $a;
            }
        }
        $order = array_keys(PaymentMethods::LABELS);
        $rank = fn ($m) => ($i = array_search($m, $order, true)) === false ? 99 : $i;
        uksort($byMethod, fn ($a, $b) => $rank($a) <=> $rank($b));
        $sum = fn (string $t) => (int) $rows->where('type', $t)->sum('amount');

        return [
            'date' => $date,
            'rows' => $rows->map(fn ($r) => [...$r, 'payments' => (object) $r['payments']])->all(),
            'totals' => [
                'sales' => $sum('sale'), 'sales_count' => $rows->where('type', 'sale')->count(),
                'voids' => $sum('void'), 'voids_count' => $rows->where('type', 'void')->count(),
                'returns' => $sum('return'), 'returns_count' => $rows->where('type', 'return')->count(),
                'net' => (int) $rows->sum('amount'),
                'payments' => (object) $byMethod,
                'methods' => collect(array_keys($byMethod))->map(fn ($m) => ['method' => $m, 'label' => PaymentMethods::label($m)])->all(),
            ],
        ];
    }

    /** `POST /sales/{sale}/reprint`: the till printed a duplicate receipt — noted in the activity log. → 204 */
    public function reprinted(Request $request, Sale $sale): JsonResponse
    {
        $this->own($request, $sale);
        Activity::log('sale.reprinted', "Reprinted the receipt of {$sale->number} (Rs ".number_format($sale->total / 100, 2).($sale->voided_at ? ', voided bill' : '').')', $sale);

        return response()->json(null, 204);
    }

    /** Price the cart without selling (the till calls this as lines change): same `items`, `customer_id?`. */
    public function quote(Request $request): array
    {
        $data = $request->validate([
            'customer_id' => ['nullable', 'integer'],
            'discount_request_id' => ['nullable', 'integer'],
            ...$this->itemRules(),
        ]);
        $customer = ! empty($data['customer_id']) ? Customer::with('priceList')->find($data['customer_id']) : null;
        // An approved discount for this bill lifts the limit on its lines.
        $approval = ! empty($data['discount_request_id'])
            ? DiscountRequest::where('branch_id', $this->branch($request)->id)->where('requested_by', $request->user()->id)
                ->where('status', DiscountRequest::APPROVED)->find($data['discount_request_id'])
            : null;

        return $this->sales->quote($this->branch($request), $request->user(), $data['items'], $customer, $approval, $data['bill_discount'] ?? null, $data['deals'] ?? null);
    }

    /**
     * Sell. `{ client_ref (uuid), items: [{ product_unit_id, quantity, discount_percent?, batch_id?, scanned_batch_id? }],
     * customer_id?, customer_contact_id?, patient_name?, doctor_name?, reference?, notes?,
     * payments?: [{ method, amount, reference? }] (default: all cash), amount_received?, credit_override?,
     * discount_request_id? (a manager's approval of this bill's discount), bill_discount?: { type: percent|amount, value (% or paisa) } }`
     * → 201 the sale (200 with the original if `client_ref` was already used).
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'client_ref' => ['required', 'uuid'],
            ...$this->itemRules(),
            'customer_id' => ['nullable', 'integer'],
            'customer_contact_id' => ['nullable', 'integer'],
            'patient_name' => ['nullable', 'string', 'max:100'],
            'doctor_name' => ['nullable', 'string', 'max:100'],
            'reference' => ['nullable', 'string', 'max:50'],
            'notes' => ['nullable', 'string', 'max:255'],
            'payments' => ['nullable', 'array', 'max:6'],
            'payments.*.method' => ['required', 'string', 'max:20'],
            'payments.*.amount' => ['required', 'integer', 'min:1'],
            'payments.*.reference' => ['nullable', 'string', 'max:100'],
            'amount_received' => ['nullable', 'integer', 'min:0'],
            'credit_override' => ['nullable', 'boolean'],
            'discount_request_id' => ['nullable', 'integer'],
        ]);
        ['sale' => $sale, 'replayed' => $replayed] = $this->sales->create($this->branch($request), $request->user(), $data);

        return response()->json([...$this->detail($sale, $request), 'replayed' => $replayed], $replayed ? 200 : 201);
    }

    public function show(Request $request, Sale $sale): array
    {
        $this->own($request, $sale);

        return $this->detail($sale, $request);
    }

    /**
     * By invoice number (typed or scanned from the receipt): `?number=` → the sale. Any bill of the
     * branch, of any day and any cashier — this is how counter staff reach an older bill to ask
     * for a return (their sales list only goes back two days).
     */
    public function find(Request $request): array
    {
        $number = trim((string) $request->validate(['number' => ['required', 'string', 'max:30']])['number']);
        $sale = Sale::where('branch_id', $this->branch($request)->id)->where('number', $number)->first()
            ?? abort(response()->json(['message' => "No sale {$number} at this branch."], 404));

        return $this->detail($sale, $request);
    }

    /** Everything the printed receipt needs, ready to print (web and Android print the same). */
    public function receipt(Request $request, Sale $sale): array
    {
        $this->own($request, $sale);
        $sale->load(['items.product', 'items.unit', 'items.batches.batch', 'payments', 'deals', 'cashier:id,name', 'customer', 'contact', 'branch']);
        $general = Setting::get('general');

        return [
            'pharmacy_name' => $general['pharmacy_name'],
            'branch' => ['name' => $sale->branch->name, 'address' => $sale->branch->address ?: $general['address'], 'phone' => $sale->branch->phone ?: $general['phone'], 'licence_no' => $sale->branch->licence_no],
            'number' => $sale->number,
            'date' => $sale->created_at->format('d-M-Y'),
            'time' => $sale->created_at->format('h:i A'),
            'cashier' => $sale->cashier->name,
            'customer' => $sale->customer ? "{$sale->customer->name} ({$sale->customer->code})".($sale->contact ? " · {$sale->contact->name}" : '') : null,
            'patient_name' => $sale->patient_name,
            'doctor_name' => $sale->doctor_name,
            'items' => $sale->items->map(fn (SaleItem $i) => [
                'name' => $i->product->displayName(),
                'quantity' => $i->quantity,
                'unit' => $i->unit->name,
                'rate' => $i->unit_price,
                'discount_percent' => (float) $i->discount_percent,
                'amount' => $i->total,
                'batch' => $i->batches->map(fn ($b) => trim(($b->batch->batch_no ?: '').($b->batch->expiry_date ? ' exp '.$b->batch->expiry_date->format('m/y') : '')))->filter()->unique()->implode(', ') ?: null,
            ])->values(),
            'subtotal' => $sale->subtotal,
            'discount_total' => $sale->discount_total,
            // Deals inside discount_total, listed under it.
            'deals' => $sale->deals->map(fn ($d) => ['name' => $d->name, 'discount' => $d->discount])->values(),
            // The discount given on the whole bill (inside discount_total): "Bill discount 10%".
            'bill_discount' => $sale->bill_discount_type ? [
                'label' => 'Bill discount'.($sale->bill_discount_type === 'percent' ? ' '.rtrim(rtrim(number_format((float) $sale->bill_discount_value, 2), '0'), '.').'%' : ''),
                'amount' => (int) $sale->items->sum('bill_discount'),
            ] : null,
            'tax_total' => $sale->tax_total,
            'rounding' => $sale->rounding,
            'total' => $sale->total,
            'payments' => $sale->payments->map(fn ($p) => ['label' => PaymentMethods::label($p->method), 'amount' => $p->amount, 'reference' => $p->reference])->values(),
            'amount_received' => $sale->amount_received,
            'change' => $sale->change,
            'voided' => $sale->voided_at !== null,
            'fiscal_invoice_no' => $sale->fiscal_invoice_no,
            'settings' => Setting::get('receipt'),
        ];
    }

    /** Return items: `{ client_ref?, reason?, refund_method?, items: [{ sale_item_id, base_qty }] }` (`sales:return`) → 201 */
    public function storeReturn(Request $request, Sale $sale, SaleReturnService $returns): JsonResponse
    {
        abort_if($sale->branch_id !== $this->branch($request)->id, 404);
        $data = $request->validate([
            'client_ref' => ['nullable', 'uuid'],
            'reason' => ['nullable', 'string', 'max:255'],
            'refund_method' => ['nullable', 'string', 'max:20'],
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.sale_item_id' => ['required', 'integer'],
            'items.*.base_qty' => ['required', 'integer', 'min:1'],
        ]);
        ['return' => $return, 'replayed' => $replayed] = $returns->create($sale, $this->branch($request), $request->user(), $data);

        return response()->json([
            'id' => $return->id, 'number' => $return->number, 'total' => $return->total, 'refund_method' => $return->refund_method,
            'sale' => $this->detail($sale->refresh(), $request),
        ], $replayed ? 200 : 201);
    }

    /**
     * Ask to take items back: `{ reason, refund_method?, client_ref?, items: [{ sale_item_id, base_qty }] }`
     * → 201 the request. Nothing moves until a manager (`sales:return-approve`) approves it.
     */
    public function requestReturn(Request $request, Sale $sale, ReturnRequestService $requests): JsonResponse
    {
        abort_if($sale->branch_id !== $this->branch($request)->id, 404);
        $data = $request->validate([
            'client_ref' => ['nullable', 'uuid'],
            'reason' => ['required', 'string', 'min:3', 'max:255'],
            'refund_method' => ['nullable', 'string', 'max:20'],
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.sale_item_id' => ['required', 'integer'],
            'items.*.base_qty' => ['required', 'integer', 'min:1'],
        ]);
        $r = $requests->request($sale, $this->branch($request), $request->user(), $data);

        return response()->json(['id' => $r->id, 'status' => $r->status, 'amount' => $r->amount], 201);
    }

    /** Ask for the sale to be voided: `{ reason }` → 201 the request (approved at once for `sales:void-approve`). */
    public function requestVoid(Request $request, Sale $sale, VoidService $voids): JsonResponse
    {
        $this->own($request, $sale);
        $reason = trim($request->validate(['reason' => ['required', 'string', 'min:3', 'max:255']])['reason']);
        $void = $voids->request($sale, $request->user(), $reason);

        return response()->json(['id' => $void->id, 'status' => $void->status, 'sale' => $this->detail($sale->refresh(), $request)], 201);
    }

    private function itemRules(): array
    {
        return [
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.product_unit_id' => ['required', 'integer'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            'items.*.discount_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'items.*.batch_id' => ['nullable', 'integer'],
            // A batch sticker scanned while the system had none of that batch left.
            'items.*.scanned_batch_id' => ['nullable', 'integer'],
            // A discount on the whole bill, spread over its discountable lines.
            'bill_discount' => ['nullable', 'array'],
            'bill_discount.type' => ['required_with:bill_discount', Rule::in(['percent', 'amount'])],
            'bill_discount.value' => ['required_with:bill_discount', 'numeric', 'min:0', 'max:100000000'],
            // Deals picked for this bill (packages) and automatic ones taken off it.
            'deals' => ['nullable', 'array'],
            'deals.apply' => ['nullable', 'array', 'max:50'],
            'deals.apply.*' => ['integer'],
            'deals.skip' => ['nullable', 'array', 'max:50'],
            'deals.skip.*' => ['integer'],
        ];
    }

    private function summary(Sale $s): array
    {
        return [
            'id' => $s->id,
            'number' => $s->number,
            'created_at' => $s->created_at,
            'cashier' => $s->cashier?->name,
            'customer' => $s->customer ? ['id' => $s->customer->id, 'code' => $s->customer->code, 'name' => $s->customer->name] : null,
            'patient_name' => $s->patient_name,
            'items' => $s->items_count ?? $s->items->count(),
            'total' => $s->total,
            'credit_amount' => $s->credit_amount,
            'payment' => $s->payments->map(fn ($p) => PaymentMethods::label($p->method))->implode(' + ') ?: '—',
            'voided_at' => $s->voided_at,
            'has_returns' => ($s->returns_count ?? $s->returns()->count()) > 0,
        ];
    }

    private function detail(Sale $s, Request $request): array
    {
        $canCost = $request->user()->can('stock:view-cost');
        $s->load(['cashier:id,name', 'customer', 'contact', 'payments', 'items.product.units', 'items.unit', 'items.batches.batch', 'returns.user:id,name', 'voidRequests.requester:id,name', 'voidRequests.reviewer:id,name', 'deals']);
        $pending = $s->voidRequests->firstWhere('status', VoidRequest::PENDING);

        return [
            ...$this->summary($s),
            'customer' => $s->customer ? ['id' => $s->customer->id, 'code' => $s->customer->code, 'name' => $s->customer->name] : null,
            'contact' => $s->contact ? ['id' => $s->contact->id, 'name' => $s->contact->name] : null,
            'doctor_name' => $s->doctor_name,
            'reference' => $s->reference,
            'notes' => $s->notes,
            'subtotal' => $s->subtotal,
            'discount_total' => $s->discount_total,
            'deals' => $s->deals->map(fn ($d) => ['id' => $d->deal_id, 'name' => $d->name, 'discount' => $d->discount])->values(),
            'bill_discount' => $s->bill_discount_type ? ['type' => $s->bill_discount_type, 'value' => (float) $s->bill_discount_value, 'amount' => (int) $s->items->sum('bill_discount')] : null,
            'tax_total' => $s->tax_total,
            'rounding' => $s->rounding,
            'amount_received' => $s->amount_received,
            'change' => $s->change,
            'payments' => $s->payments->map(fn ($p) => ['method' => $p->method, 'label' => PaymentMethods::label($p->method), 'amount' => $p->amount, 'reference' => $p->reference])->values(),
            'fiscal_status' => $s->fiscal_status,
            'fiscal_invoice_no' => $s->fiscal_invoice_no,
            'lines' => $s->items->map(fn (SaleItem $i) => [
                'id' => $i->id,
                'product' => ['id' => $i->product->id, 'code' => $i->product->code, 'name' => $i->product->displayName()],
                'unit' => ['id' => $i->unit->id, 'name' => $i->unit->name, 'multiplier' => $i->unit->multiplier],
                // The smallest unit ("Tablet"), for returning part of a pack.
                'base_unit' => $i->product->units->firstWhere('multiplier', 1)?->name ?? 'loose',
                'quantity' => $i->quantity,
                'base_qty' => $i->base_qty,
                'returned_qty' => $i->returned_qty,
                'unit_price' => $i->unit_price,
                'price_source' => $i->price_source,
                'discount_percent' => (float) $i->discount_percent,
                'discount_amount' => $i->discount_amount,
                'deal_discount' => $i->deal_discount,
                'bill_discount' => $i->bill_discount,
                'tax_amount' => $i->tax_amount,
                'total' => $i->total,
                'cost' => $canCost ? $i->cost : null,
                'above_mrp' => $i->above_mrp,
                'batches' => $i->batches->map(fn ($b) => ['batch_no' => $b->batch->batch_no, 'expiry_date' => $b->batch->expiry_date?->toDateString(), 'qty' => $b->qty, 'returned_qty' => $b->returned_qty])->values(),
            ])->values(),
            'returns' => $s->returns->map(fn ($r) => ['id' => $r->id, 'number' => $r->number, 'total' => $r->total, 'refund_method' => $r->refund_method, 'reason' => $r->reason, 'user' => $r->user->name, 'created_at' => $r->created_at])->values(),
            'void_request' => $pending ? ['id' => $pending->id, 'reason' => $pending->reason, 'requested_by' => $pending->requester->name, 'created_at' => $pending->created_at] : null,
            'voided_by' => $s->voided_at ? $s->voidRequests->firstWhere('status', VoidRequest::APPROVED)?->reviewer?->name : null,
        ];
    }

    /** Another branch's sale → 404; someone else's sale without `sales:view` → 403. */
    /**
     * Counter staff (no `sales:view`, no `sales:return`) open only their own bills of today and the
     * two days before; older bills are reached by receipt number (`find`).
     */
    private function own(Request $request, Sale $sale): void
    {
        abort_if($sale->branch_id !== $this->branch($request)->id, 404);
        $user = $request->user();
        if ($user->can('sales:view') || $user->can('sales:return')) {
            return;
        }
        abort_if($sale->user_id !== $user->id, 403);
        abort_if($sale->created_at->toDateString() < $this->oldestVisible($request),
            response()->json(['message' => 'This bill is older than two days. Type or scan its receipt number to open it.'], 403));
    }

    /** The first day counter staff (no `sales:view`) see in their sales: today and the two days before. */
    private function oldestVisible(Request $request): string
    {
        return today()->subDays(self::COUNTER_DAYS)->toDateString();
    }

    private function branch(Request $request): Branch
    {
        return $request->attributes->get('branch');
    }
}
