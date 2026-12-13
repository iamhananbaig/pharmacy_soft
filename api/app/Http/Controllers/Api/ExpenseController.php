<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\Branch;
use App\Models\ExpenseBill;
use App\Models\ExpensePayment;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Models\WithholdingTaxRate;
use App\Services\ExpensePayables;
use App\Support\Activity;
use App\Support\ChartOfAccounts;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Expenses recorded first, then paid in a batch with a live voucher preview; and the payees they are owed to. */
class ExpenseController extends Controller
{
    public function __construct(private readonly ExpensePayables $expenses) {}

    // ── Payees ─────────────────────────────────────────────────────────────────────────

    /** Everyone expenses can be owed to: all suppliers (one list of parties) — `?all=1` with inactive ones. */
    public function payees(Request $request): array
    {
        return Supplier::query()->when(! $request->boolean('all'), fn ($q) => $q->where('is_active', true))->orderBy('name')
            ->with('payableAccount:id,code,name')
            ->get(['id', 'name', 'phone', 'ntn', 'strn', 'cnic', 'entity_type', 'notes', 'is_active', 'for_goods', 'payable_account_id'])->all();
    }

    /** A party for expenses only (landlord, utility, staff…): a supplier kept out of goods lists. */
    public function storePayee(Request $request): JsonResponse
    {
        $payee = Supplier::create([...$this->validatePayee($request), 'for_goods' => false]);
        Activity::log('supplier.created', "Added {$payee->name} (expenses)", $payee);

        return response()->json($payee->load('payableAccount:id,code,name'), 201);
    }

    public function updatePayee(Request $request, Supplier $payee): Supplier
    {
        $data = $this->validatePayee($request, $payee);
        $before = $payee->only(array_keys($data));
        $payee->update($data);
        if ($changes = Activity::diff($before, $payee->only(array_keys($data)))) {
            Activity::log('supplier.updated', "Updated {$payee->name}", $payee, $changes);
        }

        return $payee->load('payableAccount:id,code,name');
    }

    private function validatePayee(Request $request, ?Supplier $payee = null): array
    {
        $req = $payee ? 'sometimes' : 'required';

        return $request->validate([
            'name' => [$req, 'string', 'min:2', 'max:150', Rule::unique('suppliers', 'name')->ignore($payee?->id)],
            'phone' => ['sometimes', 'nullable', 'string', 'max:30'],
            'ntn' => ['sometimes', 'nullable', 'string', 'max:30'],
            'strn' => ['sometimes', 'nullable', 'string', 'max:30'],
            'cnic' => ['sometimes', 'nullable', 'string', 'max:20'],
            'entity_type' => ['sometimes', 'nullable', Rule::in(WithholdingTaxRate::ENTITIES)],
            'notes' => ['sometimes', 'nullable', 'string', 'max:500'],
            'is_active' => ['sometimes', 'boolean'],
            'payable_account_id' => ['sometimes', 'nullable', 'integer', function ($attr, $id, $fail) {
                $a = Account::find($id);
                // A liability ledger posted to by hand or Expenses payable — not one of the other control accounts.
                if (! $a || $a->type !== 'liability' || $a->is_group || ! $a->is_active
                    || ($a->system_key && $a->system_key !== 'expenses_payable' && in_array($a->system_key, ChartOfAccounts::CONTROL, true))) {
                    $fail('Pick an active liability ledger (e.g. a payable account for this party).');
                }
            }],
        ]);
    }

    // ── Bills (branch) ─────────────────────────────────────────────────────────────────

    /**
     * `?payee_id&status=open|paid|voided&from&to&search` → paginated
     * `[{ id, number, bill_no, bill_date, payee, account, amount, paid, due, tax, notes, voided_at }]`, oldest open first when `status=open`.
     */
    public function bills(Request $request)
    {
        $request->validate(['payee_id' => ['nullable', 'integer'], 'status' => ['nullable', Rule::in(['open', 'paid', 'voided'])],
            'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d'], 'search' => ['nullable', 'string', 'max:60']]);
        $branch = $this->branch($request);
        $owed = '(expense_bills.amount + expense_bills.advance_tax)';
        $paidSql = '(SELECT COALESCE(SUM(epb.amount), 0) FROM expense_payment_bills epb JOIN expense_payments ep ON ep.id = epb.expense_payment_id WHERE epb.expense_bill_id = expense_bills.id AND ep.voided_at IS NULL)';

        return ExpenseBill::with(['payee:id,name', 'account:id,code,name'])
            ->where('branch_id', $branch->id)->select('expense_bills.*')->selectRaw("{$paidSql} as paid")
            ->when($request->filled('payee_id'), fn ($q) => $q->where('payee_id', $request->integer('payee_id')))
            ->when($request->status === 'voided', fn ($q) => $q->whereNotNull('voided_at'), fn ($q) => $q->whereNull('voided_at'))
            ->when($request->status === 'open', fn ($q) => $q->whereRaw("{$owed} > {$paidSql}"))
            ->when($request->status === 'paid', fn ($q) => $q->whereRaw("{$owed} <= {$paidSql}"))
            ->when($request->filled('from'), fn ($q) => $q->where('bill_date', '>=', $request->from))
            ->when($request->filled('to'), fn ($q) => $q->where('bill_date', '<=', $request->to))
            ->when($request->filled('search'), fn ($q) => $q->where(fn ($w) => $w->where('number', 'like', "%{$request->search}%")
                ->orWhere('bill_no', 'like', "%{$request->search}%")->orWhere('notes', 'like', "%{$request->search}%")))
            ->when($request->status === 'open', fn ($q) => $q->orderBy('bill_date')->orderBy('id'), fn ($q) => $q->orderByDesc('bill_date')->orderByDesc('id'))
            ->paginate(100)
            ->through(fn (ExpenseBill $b) => $this->bill($b, (int) $b->paid));
    }

    /** `{ payee_id, account_id, bill_date, amount, advance_tax?, bill_no?, notes? }` → 201 */
    public function storeBill(Request $request): JsonResponse
    {
        $data = $request->validate([
            'payee_id' => ['required', 'integer', 'exists:suppliers,id'],
            'account_id' => ['required', 'integer', 'exists:accounts,id'],
            'bill_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'amount' => ['required', 'integer', 'min:1'],
            'advance_tax' => ['nullable', 'integer', 'min:0'],
            'bill_no' => ['nullable', 'string', 'max:60'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);
        $bill = $this->expenses->createBill($this->branch($request), $data);

        return response()->json($this->bill($bill->load(['payee:id,name', 'account:id,code,name']), 0), 201);
    }

    public function voidBill(Request $request, ExpenseBill $bill): array
    {
        abort_if($bill->branch_id !== $this->branch($request)->id, 404);
        $reason = trim($request->validate(['reason' => ['required', 'string', 'min:3', 'max:255']])['reason']);

        return $this->bill($this->expenses->voidBill($bill, $reason)->load(['payee:id,name', 'account:id,code,name']), 0);
    }

    private function bill(ExpenseBill $b, int $paid): array
    {
        return [
            'id' => $b->id, 'number' => $b->number, 'bill_no' => $b->bill_no, 'bill_date' => $b->bill_date->toDateString(),
            'payee' => ['id' => $b->payee_id, 'name' => $b->payee?->name], 'account' => ['id' => $b->account_id, 'code' => $b->account?->code, 'name' => $b->account?->name],
            'owed_in' => $b->payableAccount ? ['id' => $b->payableAccount->id, 'code' => $b->payableAccount->code, 'name' => $b->payableAccount->name] : null,
            'amount' => $b->amount, 'advance_tax' => $b->advance_tax, 'total' => $b->amount + $b->advance_tax, 'paid' => $paid,
            'due' => $b->voided_at ? 0 : $b->amount + $b->advance_tax - $paid,
            'notes' => $b->notes, 'voided_at' => $b->voided_at, 'void_reason' => $b->void_reason,
        ];
    }

    // ── Payments (branch) ──────────────────────────────────────────────────────────────

    private function paymentRules(): array
    {
        return [
            'payee_id' => ['required', 'integer', 'exists:suppliers,id'],
            'payment_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'method' => ['required', Rule::in(SupplierPayment::METHODS)],
            'account_id' => ['nullable', 'integer'],
            'drawer_user_id' => ['nullable', 'integer'],
            'reference' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:500'],
            'bills' => ['required', 'array', 'min:1', 'max:200'],
            'bills.*.id' => ['required', 'integer'],
            'bills.*.amount' => ['required', 'integer', 'min:0'],
            ...SupplierPayablesController::adjustmentRules(),
        ];
    }

    /** The voucher the payment would post — for the live preview (nothing saved). */
    public function preview(Request $request): array
    {
        return $this->expenses->preview($this->branch($request), $request->validate($this->paymentRules()));
    }

    public function pay(Request $request): JsonResponse
    {
        $p = $this->expenses->pay($this->branch($request), $request->validate($this->paymentRules()));

        return response()->json(['id' => $p->id, 'number' => $p->number, 'settled' => $p->settled, 'tax_withheld' => $p->tax_withheld, 'amount' => $p->amount], 201);
    }

    /** `?payee_id` → newest first `[{ id, number, payment_date, payee, settled, tax_withheld, amount, method, reference, bills: [{ number, bill_no, amount }], voided_at }]` */
    public function payments(Request $request): array
    {
        return ExpensePayment::with(['payee:id,name', 'bills.bill:id,number,bill_no'])->where('branch_id', $this->branch($request)->id)
            ->when($request->filled('payee_id'), fn ($q) => $q->where('payee_id', $request->integer('payee_id')))
            ->orderByDesc('payment_date')->orderByDesc('id')->limit(300)->get()
            ->map(fn (ExpensePayment $p) => ['id' => $p->id, 'number' => $p->number, 'payment_date' => $p->payment_date->toDateString(),
                'payee' => ['id' => $p->payee_id, 'name' => $p->payee?->name], 'settled' => $p->settled, 'tax_withheld' => $p->tax_withheld, 'amount' => $p->amount,
                'method' => $p->method, 'reference' => $p->reference,
                'bills' => $p->bills->map(fn ($b) => ['number' => $b->bill?->number, 'bill_no' => $b->bill?->bill_no, 'amount' => $b->amount])->values(),
                'voided_at' => $p->voided_at, 'void_reason' => $p->void_reason])->all();
    }

    public function voidPayment(Request $request, ExpensePayment $payment): array
    {
        abort_if($payment->branch_id !== $this->branch($request)->id, 404);
        $reason = trim($request->validate(['reason' => ['required', 'string', 'min:3', 'max:255']])['reason']);
        $p = $this->expenses->voidPayment($payment, $reason);

        return ['id' => $p->id, 'voided_at' => $p->voided_at];
    }

    private function branch(Request $request): Branch
    {
        return $request->attributes->get('branch');
    }
}
