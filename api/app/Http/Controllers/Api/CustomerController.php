<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\CustomerContact;
use App\Models\CustomerLedgerEntry;
use App\Models\CustomerPayment;
use App\Services\Bookkeeper;
use App\Support\Activity;
use App\Support\CustomerLedger;
use App\Support\PaymentAccounts;
use App\Support\PaymentMethods;
use App\Support\Sequence;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Credit and corporate customers (global — one account across branches). Balances are in
 * paisa, + = the customer owes. Payments and adjustments are recorded at the active branch 🏬.
 */
class CustomerController extends Controller
{
    /** Paginated by name with `balance` and `overdue`. `?search` (name, code, phone, CNIC) `&type&status=active|inactive|all&only_due=1`. */
    public function index(Request $request)
    {
        $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'type' => ['nullable', Rule::in(Customer::TYPES)],
            'status' => ['nullable', Rule::in(['active', 'inactive', 'all'])],
            'only_due' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);
        $search = trim((string) $request->input('search'));
        $status = $request->input('status', 'active');
        $balances = DB::table('customer_ledger_entries')->groupBy('customer_id')->selectRaw('customer_id, SUM(amount) as balance');

        $page = Customer::query()
            ->leftJoinSub($balances, 'l', 'l.customer_id', '=', 'customers.id')
            ->select('customers.*')->selectRaw('COALESCE(l.balance, 0) as balance')
            ->when($status !== 'all', fn ($q) => $q->where('is_active', $status === 'active'))
            ->when($request->filled('type'), fn ($q) => $q->where('type', $request->type))
            ->when($request->boolean('only_due'), fn ($q) => $q->where('l.balance', '!=', 0))
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->where('name', 'like', "%{$search}%")->orWhere('code', $search)
                ->orWhere('phone', 'like', "%{$search}%")->orWhere('cnic', $search)))
            ->orderBy('name')
            ->paginate($request->integer('per_page', 25));
        $ageing = CustomerLedger::ageing($page->getCollection()->pluck('id')->all());

        return $page->through(fn (Customer $c) => [...$this->row($c), 'balance' => (int) $c->balance, 'overdue' => $ageing[$c->id]['overdue'] ?? 0]);
    }

    /** With contacts, balance and its ageing (`current, d31_60, d61_90, d90_plus, overdue`). */
    public function show(Customer $customer): array
    {
        return $this->detail($customer);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->rules());
        $customer = DB::transaction(fn () => Customer::create([
            ...$data,
            'name' => trim($data['name']),
            'code' => 'C'.str_pad((string) Sequence::next('customer_code'), 5, '0', STR_PAD_LEFT),
        ]));
        Activity::log('customer.created', "Added customer {$customer->name} ({$customer->code})", $customer);

        return response()->json($this->detail($customer), 201);
    }

    public function update(Request $request, Customer $customer): array
    {
        $data = $request->validate($this->rules(true));
        $before = $customer->only(array_keys($data));
        $customer->update($data);
        if ($changes = Activity::diff($before, $customer->only(array_keys($data)))) {
            Activity::log('customer.updated', "Updated customer {$customer->name}", $customer, $changes);
        }

        return $this->detail($customer);
    }

    /** `{ name, employee_no?, phone?, monthly_limit?, is_active? }` → 201 */
    public function storeContact(Request $request, Customer $customer): JsonResponse
    {
        $contact = $customer->contacts()->create($request->validate($this->contactRules()));
        Activity::log('customer.contact-added', "Added {$contact->name} to {$customer->name}", $customer);

        return response()->json($this->detail($customer), 201);
    }

    public function updateContact(Request $request, Customer $customer, CustomerContact $contact): array
    {
        abort_if($contact->customer_id !== $customer->id, 404);
        $data = $request->validate($this->contactRules(true));
        $before = $contact->only(array_keys($data));
        $contact->update($data);
        $after = $contact->only(array_keys($data));
        if ($before != $after) {
            Activity::log('customer.contact-updated', "Changed {$contact->name} on {$customer->name}'s account", $customer, ['before' => $before, 'after' => $after]);
        }

        return $this->detail($customer);
    }

    /**
     * Statement: `?from&to` (Y-m-d) → `{ customer, opening_balance (before from), entries (oldest first,
     * with balance_after; at most 2000), closing_balance }`. Entries carry the branch and the person.
     */
    public function ledger(Request $request, Customer $customer): array
    {
        $data = $request->validate(['from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d']]);
        $opening = ! empty($data['from']) ? (int) CustomerLedgerEntry::where('customer_id', $customer->id)->where('entry_date', '<', $data['from'])->sum('amount') : 0;
        $entries = CustomerLedgerEntry::with(['branch:id,code', 'contact:id,name', 'creator:id,name'])->where('customer_id', $customer->id)
            ->when(! empty($data['from']), fn ($q) => $q->where('entry_date', '>=', $data['from']))
            ->when(! empty($data['to']), fn ($q) => $q->where('entry_date', '<=', $data['to']))
            ->orderBy('entry_date')->orderBy('id')->limit(2000)->get();
        $voided = CustomerPayment::where('customer_id', $customer->id)->whereNotNull('voided_at')->pluck('id')->all();
        $running = $opening;

        return [
            'customer' => $this->row($customer),
            'opening_balance' => $opening,
            'entries' => $entries->map(function (CustomerLedgerEntry $e) use (&$running, $voided) {
                $running += $e->amount;

                return [
                    'id' => $e->id, 'entry_date' => $e->entry_date->toDateString(), 'type' => $e->type, 'amount' => $e->amount, 'balance_after' => $running,
                    'description' => $e->description, 'branch' => $e->branch->code, 'contact' => $e->contact?->name,
                    'reference_type' => $e->reference_type, 'reference_id' => $e->reference_id,
                    'voided' => $e->reference_type === 'CustomerPayment' && $e->type === 'payment' && in_array($e->reference_id, $voided, true),
                    'created_by' => $e->creator?->name,
                ];
            })->values(),
            'closing_balance' => $running,
        ];
    }

    /** Receivables: every customer who owes (or is owed), with ageing. `?search`. → `{ items, totals }` */
    public function receivables(Request $request): array
    {
        $search = trim((string) ($request->validate(['search' => ['nullable', 'string', 'max:100']])['search'] ?? ''));
        $ids = DB::table('customer_ledger_entries')->groupBy('customer_id')->havingRaw('SUM(amount) != 0')->pluck('customer_id')->all();
        $customers = Customer::whereIn('id', $ids)->when($search !== '', fn ($q) => $q->where('name', 'like', "%{$search}%"))->orderBy('name')->get();
        $ageing = CustomerLedger::ageing($customers->pluck('id')->all());
        $items = $customers->map(fn (Customer $c) => [...$this->row($c), ...$ageing[$c->id]]);

        return [
            'items' => $items->values(),
            'totals' => collect(['balance', 'current', 'd31_60', 'd61_90', 'd90_plus', 'overdue'])->mapWithKeys(fn ($k) => [$k => $items->sum($k)]),
        ];
    }

    /** At the active branch: `{ customer_id, amount, method, account_id? (bank / wallet it went into; else the method's account), payment_date?, reference?, notes? }` → 201 */
    public function storePayment(Request $request): JsonResponse
    {
        $data = $request->validate([
            'customer_id' => ['required', 'integer', 'exists:customers,id'],
            'amount' => ['required', 'integer', 'min:1'],
            'method' => ['required', Rule::in(CustomerPayment::METHODS)],
            'account_id' => ['nullable', 'integer'],
            'payment_date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'reference' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);
        $branch = $this->branch($request);
        $data['account_id'] = PaymentAccounts::account($data['account_id'] ?? null, $data['method'], $data['payment_date'] ?? today()->toDateString(), false);
        $payment = DB::transaction(function () use ($data, $branch) {
            $customer = Customer::findOrFail($data['customer_id']);
            $payment = CustomerPayment::create([
                ...$data,
                'branch_id' => $branch->id,
                'number' => Sequence::document('RCP', $branch),
                'payment_date' => $data['payment_date'] ?? today()->toDateString(),
                'created_by' => auth()->id(),
            ]);
            CustomerLedger::post($customer, $branch, 'payment', -$payment->amount,
                "{$payment->number} ".PaymentMethods::label($payment->method).($payment->reference ? " {$payment->reference}" : ''), $payment, null, $payment->payment_date->toDateString());
            app(Bookkeeper::class)->customerPayment($payment);
            Activity::log('customer.payment', 'Received Rs '.number_format($payment->amount / 100, 2)." from {$customer->name} ({$payment->number})", $payment);

            return $payment;
        });

        return response()->json([...$this->payment($payment), 'balance' => CustomerLedger::balance($payment->customer_id)], 201);
    }

    /** `{ reason }` — stays on record; the amount is owed again. Only at the branch that took it. */
    public function voidPayment(Request $request, CustomerPayment $payment): array
    {
        $branch = $this->branch($request);
        abort_if($payment->branch_id !== $branch->id, 404);
        $reason = trim($request->validate(['reason' => ['required', 'string', 'min:3', 'max:255']])['reason']);
        DB::transaction(function () use ($payment, $branch, $reason) {
            $payment = CustomerPayment::whereKey($payment->id)->lockForUpdate()->firstOrFail();
            if ($payment->voided_at) {
                throw new BusinessRuleException('This payment is already voided.');
            }
            $payment->update(['voided_at' => now(), 'voided_by' => auth()->id(), 'void_reason' => $reason]);
            CustomerLedger::post($payment->customer, $branch, 'payment-void', $payment->amount, "{$payment->number} voided: {$reason}", $payment);
            app(Bookkeeper::class)->customerPaymentVoid($payment);
            Activity::log('customer.payment-voided', "Voided {$payment->number}: {$reason}", $payment);
        });

        return $this->payment($payment->refresh());
    }

    /** `{ customer_id, type: opening|adjustment, amount (signed; + = owes more), entry_date?, description }` → 201. One opening balance per customer. */
    public function storeEntry(Request $request): JsonResponse
    {
        $data = $request->validate([
            'customer_id' => ['required', 'integer', 'exists:customers,id'],
            'type' => ['required', Rule::in(['opening', 'adjustment'])],
            'amount' => ['required', 'integer', 'not_in:0'],
            'entry_date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'description' => ['required', 'string', 'min:3', 'max:200'],
        ]);
        if ($data['type'] === 'opening' && CustomerLedgerEntry::where('customer_id', $data['customer_id'])->where('type', 'opening')->exists()) {
            throw new BusinessRuleException('This customer already has an opening balance. Use an adjustment to correct it.');
        }
        $customer = Customer::findOrFail($data['customer_id']);
        $branch = $this->branch($request);
        $entry = DB::transaction(function () use ($customer, $branch, $data) {
            $entry = CustomerLedger::post($customer, $branch, $data['type'], $data['amount'], trim($data['description']), null, null, $data['entry_date'] ?? null);
            app(Bookkeeper::class)->customerEntry($entry);
            Activity::log('customer.ledger-'.$data['type'], ucfirst($data['type'])." for {$customer->name}: Rs ".number_format($data['amount'] / 100, 2), $entry);

            return $entry;
        });

        return response()->json(['id' => $entry->id, 'balance' => CustomerLedger::balance($customer->id)], 201);
    }

    private function rules(bool $update = false): array
    {
        $s = $update ? 'sometimes' : 'required';

        return [
            'type' => ['sometimes', Rule::in(Customer::TYPES)], // default credit
            'name' => [$s, 'string', 'min:2', 'max:150'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:30'],
            'cnic' => ['sometimes', 'nullable', 'string', 'max:20'],
            'ntn' => ['sometimes', 'nullable', 'string', 'max:30'],
            'address' => ['sometimes', 'nullable', 'string', 'max:255'],
            'credit_limit' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'payment_terms_days' => ['sometimes', 'integer', 'min:0', 'max:365'],
            'price_list_id' => ['sometimes', 'nullable', 'integer', Rule::exists('price_lists', 'id')->where('is_main', false)],
            'is_on_hold' => ['sometimes', 'boolean'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:500'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    private function contactRules(bool $update = false): array
    {
        return [
            'name' => [$update ? 'sometimes' : 'required', 'string', 'min:2', 'max:100'],
            'employee_no' => ['sometimes', 'nullable', 'string', 'max:50'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:30'],
            'monthly_limit' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    private function row(Customer $c): array
    {
        return [
            'id' => $c->id, 'code' => $c->code, 'type' => $c->type, 'name' => $c->name, 'phone' => $c->phone, 'cnic' => $c->cnic, 'ntn' => $c->ntn,
            'address' => $c->address, 'credit_limit' => $c->credit_limit, 'payment_terms_days' => $c->payment_terms_days,
            'price_list_id' => $c->price_list_id, 'is_on_hold' => $c->is_on_hold, 'notes' => $c->notes, 'is_active' => $c->is_active,
        ];
    }

    private function detail(Customer $c): array
    {
        $c->load(['contacts', 'priceList:id,name,discount_percent']);

        return [
            ...$this->row($c),
            'price_list' => $c->priceList ? ['id' => $c->priceList->id, 'name' => $c->priceList->name, 'discount_percent' => $c->priceList->discount_percent !== null ? (float) $c->priceList->discount_percent : null] : null,
            'contacts' => $c->contacts->map(fn ($p) => ['id' => $p->id, 'name' => $p->name, 'employee_no' => $p->employee_no, 'phone' => $p->phone, 'monthly_limit' => $p->monthly_limit, 'is_active' => $p->is_active])->values(),
            'ageing' => CustomerLedger::ageing([$c->id])[$c->id],
        ];
    }

    private function payment(CustomerPayment $p): array
    {
        return [
            'id' => $p->id, 'number' => $p->number, 'customer_id' => $p->customer_id, 'payment_date' => $p->payment_date->toDateString(), 'amount' => $p->amount,
            'method' => $p->method, 'reference' => $p->reference, 'notes' => $p->notes, 'voided_at' => $p->voided_at, 'void_reason' => $p->void_reason,
        ];
    }

    private function branch(Request $request): Branch
    {
        return $request->attributes->get('branch');
    }
}
