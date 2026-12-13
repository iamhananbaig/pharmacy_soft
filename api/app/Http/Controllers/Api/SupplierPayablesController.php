<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\Branch;
use App\Models\ExpenseBill;
use App\Models\ExpensePayment;
use App\Models\Grn;
use App\Models\Payee;
use App\Models\Supplier;
use App\Models\SupplierAdvance;
use App\Models\SupplierInvoice;
use App\Models\SupplierPayment;
use App\Models\WithholdingDeduction;
use App\Models\WithholdingDeposit;
use App\Models\WithholdingTax;
use App\Models\WithholdingTaxRate;
use App\Services\PaymentAdjustments;
use App\Services\SupplierPayables;
use App\Support\AccountsAccess;
use App\Support\Activity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Supplier invoices (one per GRN), advances, payments against invoices with tax withheld, and the
 * withholding taxes (rates, deposits, report). The accountant's side — see SupplierPayables.
 */
class SupplierPayablesController extends Controller
{
    public function __construct(private readonly SupplierPayables $payables) {}

    // ── Invoices (branch) ──────────────────────────────────────────────────────────────

    /** `?supplier_id&status=open|paid|voided&search` → paginated `[{ id, invoice_no, invoice_date, supplier, grn, amount, grn_total, difference, sales_tax, paid, due, voided_at }]` */
    public function invoices(Request $request)
    {
        $request->validate(['supplier_id' => ['nullable', 'integer'], 'status' => ['nullable', Rule::in(['open', 'paid', 'voided'])], 'search' => ['nullable', 'string', 'max:60']]);
        $branch = $this->branch($request);
        $paidSql = '(SELECT COALESCE(SUM(spi.amount), 0) FROM supplier_payment_invoices spi JOIN supplier_payments sp ON sp.id = spi.supplier_payment_id WHERE spi.supplier_invoice_id = supplier_invoices.id AND sp.voided_at IS NULL)';
        $page = SupplierInvoice::with(['supplier:id,name', 'grn:id,number,total,posted_at'])
            ->where('branch_id', $branch->id)
            ->select('supplier_invoices.*')->selectRaw("{$paidSql} as paid")
            ->when($request->filled('supplier_id'), fn ($q) => $q->where('supplier_id', $request->supplier_id))
            ->when($request->status === 'voided', fn ($q) => $q->whereNotNull('voided_at'), fn ($q) => $q->whereNull('voided_at'))
            ->when($request->status === 'open', fn ($q) => $q->whereRaw("amount <> {$paidSql}"))
            ->when($request->status === 'paid', fn ($q) => $q->whereRaw("amount = {$paidSql}"))
            ->when($request->filled('search'), fn ($q) => $q->where(fn ($w) => $w->where('invoice_no', 'like', "%{$request->search}%")
                ->orWhereHas('grn', fn ($g) => $g->where('number', 'like', "%{$request->search}%"))))
            ->orderByDesc('invoice_date')->orderByDesc('id')
            ->paginate(30);

        return $page->through(fn (SupplierInvoice $i) => $this->invoice($i, (int) $i->paid));
    }

    /** Posted GRNs with no invoice yet (`?supplier_id`), oldest first: `[{ id, number, supplier, total, date (the GRN's) }]`. */
    public function uninvoiced(Request $request): array
    {
        $branch = $this->branch($request);

        return Grn::with('supplier:id,name')->where('branch_id', $branch->id)->where('status', 'posted')
            ->when($request->filled('supplier_id'), fn ($q) => $q->where('supplier_id', $request->integer('supplier_id')))
            ->whereNotExists(fn ($q) => $q->from('supplier_invoices')->whereColumn('supplier_invoices.grn_id', 'grns.id')->whereNull('supplier_invoices.voided_at'))
            ->orderBy('posted_at')->limit(500)->get()
            ->map(fn (Grn $g) => ['id' => $g->id, 'number' => $g->number, 'supplier' => ['id' => $g->supplier_id, 'name' => $g->supplier?->name],
                'total' => (int) $g->total, 'date' => ($g->grn_date ?? $g->posted_at)?->toDateString()])->all();
    }

    /** `{ grn_id, invoice_no, invoice_date, amount, sales_tax?, difference_reason?, notes? }` → 201 */
    public function storeInvoice(Request $request): JsonResponse
    {
        $data = $request->validate([
            'grn_id' => ['required', 'integer'],
            'invoice_no' => ['required', 'string', 'max:50'],
            'invoice_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'amount' => ['required', 'integer', 'min:1'],
            'sales_tax' => ['nullable', 'integer', 'min:0'],
            'advance_tax' => ['nullable', 'integer', 'min:0'],
            'difference_reason' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);
        $invoice = $this->payables->postInvoice($this->branch($request), $data);

        return response()->json($this->invoice($invoice->load(['supplier:id,name', 'grn:id,number,total,posted_at']), 0), 201);
    }

    /** `{ reason }` */
    public function voidInvoice(Request $request, SupplierInvoice $invoice): array
    {
        abort_if($invoice->branch_id !== $this->branch($request)->id, 404);
        $reason = trim($request->validate(['reason' => ['required', 'string', 'min:3', 'max:255']])['reason']);

        return $this->invoice($this->payables->voidInvoice($invoice, $reason)->load(['supplier:id,name', 'grn:id,number,total,posted_at']), 0);
    }

    private function invoice(SupplierInvoice $i, int $paid): array
    {
        return [
            'id' => $i->id, 'invoice_no' => $i->invoice_no, 'invoice_date' => $i->invoice_date->toDateString(),
            'supplier' => ['id' => $i->supplier_id, 'name' => $i->supplier?->name],
            'grn' => ['id' => $i->grn_id, 'number' => $i->grn?->number, 'date' => $i->grn?->posted_at?->toDateString()],
            'amount' => $i->amount, 'advance_tax' => $i->advance_tax, 'grn_total' => (int) $i->grn?->total, 'difference' => $i->difference, 'difference_reason' => $i->difference_reason,
            'sales_tax' => $i->sales_tax, 'paid' => $paid, 'due' => $i->voided_at ? 0 : $i->amount - $paid, 'notes' => $i->notes,
            'voided_at' => $i->voided_at, 'void_reason' => $i->void_reason,
        ];
    }

    // ── Paying (branch) ────────────────────────────────────────────────────────────────

    /** What can be paid to a supplier here: open invoices, advances left, GRNs not invoiced, other balance, tax status. */
    public function payables(Request $request, Supplier $supplier): array
    {
        return $this->payables->openItems($this->branch($request), $supplier);
    }

    /** Payment against invoices (see SupplierPayables::pay) → 201 `{ id, number, settled, advance_adjusted, tax_withheld, amount }` */
    public function pay(Request $request): JsonResponse
    {
        $data = $request->validate([
            'supplier_id' => ['required', 'integer', 'exists:suppliers,id'],
            'payment_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'method' => ['required', Rule::in(SupplierPayment::METHODS)],
            'account_id' => ['nullable', 'integer'],
            'drawer_user_id' => ['nullable', 'integer'],
            'reference' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:500'],
            'invoices' => ['nullable', 'array', 'max:200'],
            'invoices.*.id' => ['required', 'integer'],
            'invoices.*.amount' => ['required', 'integer', 'min:0'],
            'on_account' => ['nullable', 'integer', 'min:0'],
            'advances' => ['nullable', 'array', 'max:50'],
            'advances.*.id' => ['required', 'integer'],
            'advances.*.amount' => ['required', 'integer', 'min:0'],
            ...self::adjustmentRules(),
        ]);
        $p = $this->payables->pay($this->branch($request), $data);

        return response()->json(['id' => $p->id, 'number' => $p->number, 'settled' => $p->settled, 'advance_adjusted' => $p->advance_adjusted,
            'tax_withheld' => $p->tax_withheld, 'amount' => $p->amount], 201);
    }

    // ── Advances (branch) ──────────────────────────────────────────────────────────────

    /** `?supplier_id` → `[{ id, number, advance_date, supplier, purchase_order, amount, paid, tax_withheld, used, left, method, reference, voided_at }]`, newest first. */
    public function advances(Request $request): array
    {
        $branch = $this->branch($request);
        $rows = SupplierAdvance::with(['supplier:id,name', 'purchaseOrder:id,number'])->where('branch_id', $branch->id)
            ->when($request->filled('supplier_id'), fn ($q) => $q->where('supplier_id', $request->integer('supplier_id')))
            ->orderByDesc('advance_date')->orderByDesc('id')->limit(300)->get();
        $used = $this->payables->usedOf($rows->pluck('id')->all());

        return $rows->map(fn (SupplierAdvance $a) => [
            'id' => $a->id, 'number' => $a->number, 'advance_date' => $a->advance_date->toDateString(),
            'supplier' => ['id' => $a->supplier_id, 'name' => $a->supplier?->name],
            'purchase_order' => $a->purchaseOrder ? ['id' => $a->purchaseOrder->id, 'number' => $a->purchaseOrder->number] : null,
            'amount' => $a->amount, 'paid' => $a->paid, 'tax_withheld' => $a->tax_withheld, 'used' => $used[$a->id] ?? 0,
            'left' => $a->voided_at ? 0 : $a->amount - ($used[$a->id] ?? 0), 'method' => $a->method, 'reference' => $a->reference,
            'voided_at' => $a->voided_at, 'void_reason' => $a->void_reason,
        ])->all();
    }

    /** `{ supplier_id, purchase_order_id?, advance_date, amount (gross), method, account_id?, reference?, notes?, adjustments? (withholding rows only) }` → 201 */
    public function storeAdvance(Request $request): JsonResponse
    {
        $data = $request->validate([
            'supplier_id' => ['required', 'integer', 'exists:suppliers,id'],
            'purchase_order_id' => ['nullable', 'integer'],
            'advance_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'amount' => ['required', 'integer', 'min:1'],
            'method' => ['required', Rule::in(SupplierPayment::METHODS)],
            'account_id' => ['nullable', 'integer'],
            'reference' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:500'],
            ...self::adjustmentRules(),
        ]);
        $a = $this->payables->createAdvance($this->branch($request), $data);

        return response()->json(['id' => $a->id, 'number' => $a->number, 'amount' => $a->amount, 'paid' => $a->paid, 'tax_withheld' => $a->tax_withheld], 201);
    }

    public function voidAdvance(Request $request, SupplierAdvance $advance): array
    {
        abort_if($advance->branch_id !== $this->branch($request)->id, 404);
        $reason = trim($request->validate(['reason' => ['required', 'string', 'min:3', 'max:255']])['reason']);
        $a = $this->payables->voidAdvance($advance, $reason);

        return ['id' => $a->id, 'voided_at' => $a->voided_at];
    }

    /** Validation of the adjustment rows (PaymentAdjustments). */
    public static function adjustmentRules(): array
    {
        return [
            'adjustments' => ['nullable', 'array', 'max:30'],
            'adjustments.*.type' => ['required', Rule::in(PaymentAdjustments::TYPES)],
            'adjustments.*.rate_id' => ['nullable', 'integer'],
            'adjustments.*.applies_to' => ['nullable', 'array'],
            'adjustments.*.applies_to.*' => ['string', 'max:20'],
            'adjustments.*.mode' => ['nullable', Rule::in(['percent', 'amount'])],
            'adjustments.*.percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'adjustments.*.amount' => ['nullable', 'integer', 'min:0'],
            'adjustments.*.account_id' => ['nullable', 'integer'],
            'adjustments.*.direction' => ['nullable', Rule::in(['reduce', 'add'])],
            'adjustments.*.reason' => ['nullable', 'string', 'max:255'],
        ];
    }

    /** An advance's tax withheld as it would be: `{ supplier_id, advance_date, amount, adjustments }` → `{ adjustments, withheld, paid }`. */
    public function previewAdvance(Request $request): array
    {
        $data = $request->validate(['supplier_id' => ['required', 'integer', 'exists:suppliers,id'], 'advance_date' => ['required', 'date_format:Y-m-d'],
            'amount' => ['required', 'integer', 'min:0'], ...self::adjustmentRules()]);
        $supplier = Supplier::findOrFail($data['supplier_id']);
        $adj = PaymentAdjustments::build(['advance' => ['label' => 'advance', 'paid' => (int) $data['amount'], 'sales_tax' => 0]], $data['adjustments'] ?? [],
            ['entity_type' => $supplier->entity_type, 'income_tax_filer' => $supplier->income_tax_filer, 'sales_tax_filer' => $supplier->sales_tax_filer], $data['advance_date']);

        return ['adjustments' => PaymentAdjustments::record($adj['rows']), 'withheld' => $adj['withheld'], 'paid' => (int) $data['amount'] - $adj['withheld']];
    }

    /** The voucher a payment against invoices would post (live preview; nothing saved). Same body as `pay`. */
    public function previewPayment(Request $request): array
    {
        return $this->payables->preview($this->branch($request), $request->validate([
            'supplier_id' => ['required', 'integer', 'exists:suppliers,id'],
            'payment_date' => ['required', 'date_format:Y-m-d'],
            'method' => ['required', Rule::in(SupplierPayment::METHODS)],
            'account_id' => ['nullable', 'integer'],
            'reference' => ['nullable', 'string', 'max:100'],
            'invoices' => ['nullable', 'array', 'max:200'],
            'invoices.*.id' => ['required', 'integer'],
            'invoices.*.amount' => ['required', 'integer', 'min:0'],
            'on_account' => ['nullable', 'integer', 'min:0'],
            'advances' => ['nullable', 'array', 'max:50'],
            'advances.*.id' => ['required', 'integer'],
            'advances.*.amount' => ['required', 'integer', 'min:0'],
            ...self::adjustmentRules(),
        ]));
    }

    /**
     * Rates to pick from (switched on; `?date` is the payment's): `{ rates: [{ id, tax_id, tax, kind, section, tax_code, description, entities, filer_rate, non_filer_rate }],
     * suggested: [rate ids] }` — suggested: for `supplier_id` each tax not exempt at the rate for its entity type; for `bill_ids` (comma list) the bills' taxes.
     */
    public function rates(Request $request): array
    {
        $request->validate(['date' => ['nullable', 'date_format:Y-m-d'], 'supplier_id' => ['nullable', 'integer'], 'payee_id' => ['nullable', 'integer'], 'bill_ids' => ['nullable', 'string']]);
        $date = $request->date ?? today()->toDateString();
        $rates = WithholdingTaxRate::with('withholdingTax')->where('is_active', true)
            ->whereHas('withholdingTax', fn ($q) => $q->where('is_active', true))->orderByDesc('id')->get();
        $suggested = [];
        if ($request->filled('supplier_id')) {
            $supplier = Supplier::findOrFail($request->integer('supplier_id'));
            $exempt = $supplier->taxExemptions()->pluck('withholding_taxes.id')->all();
            foreach (WithholdingTax::where('is_active', true)->whereNotIn('id', $exempt)->get() as $tax) {
                if ($r = $tax->rateOn($date, $supplier->entity_type)) {
                    $suggested[] = $r->id;
                }
            }
        }
        if ($request->filled('payee_id') && $request->filled('bill_ids')) {
            $payee = Payee::findOrFail($request->integer('payee_id'));
            $taxIds = ExpenseBill::whereIn('id', explode(',', $request->bill_ids))->whereNotNull('withholding_tax_id')->pluck('withholding_tax_id')->unique();
            foreach (WithholdingTax::whereIn('id', $taxIds)->where('is_active', true)->get() as $tax) {
                if ($r = $tax->rateOn($date, $payee->entity_type)) {
                    $suggested[] = $r->id;
                }
            }
        }

        return [
            'rates' => $rates->map(fn (WithholdingTaxRate $r) => ['id' => $r->id, 'tax_id' => $r->withholding_tax_id, 'tax' => $r->withholdingTax->name, 'kind' => $r->withholdingTax->kind,
                'section' => $r->section, 'tax_code' => $r->tax_code, 'description' => $r->description, 'entities' => $r->entities ?? [],
                'filer_rate' => $r->filer_rate, 'non_filer_rate' => $r->non_filer_rate])->values()->all(),
            'suggested' => $suggested,
        ];
    }

    /** `{ is_active }` — a rate switched off is no longer offered nor used. */
    public function toggleRate(Request $request, WithholdingTax $tax, WithholdingTaxRate $rate): array
    {
        abort_if($rate->withholding_tax_id !== $tax->id, 404);
        $rate->update(['is_active' => $request->validate(['is_active' => ['required', 'boolean']])['is_active']]);
        Activity::log('withholding.rate-'.($rate->is_active ? 'on' : 'off'), "{$tax->name} {$rate->section} ({$rate->filer_rate}% / {$rate->non_filer_rate}%) switched ".($rate->is_active ? 'on' : 'off'), $tax);

        return ['id' => $rate->id, 'is_active' => $rate->is_active];
    }

    // ── Withholding taxes (across branches) ────────────────────────────────────────────

    /** `[{ id, name, kind, account: { id, label }, is_active, rates: [{ id, section, tax_code, description, entities, filer_rate, non_filer_rate, is_active }] }]` (newest first) */
    public function taxes(): array
    {
        return WithholdingTax::with(['rates', 'account'])->orderBy('kind')->orderBy('name')->get()->map(fn (WithholdingTax $t) => $this->tax($t))->all();
    }

    /** `{ name, kind, account_id, is_active? }` (`accounts:manage`) → 201 */
    public function storeTax(Request $request): JsonResponse
    {
        $data = $this->validateTax($request, true);
        $tax = WithholdingTax::create($data);
        Activity::log('withholding.tax-created', "Added withholding tax {$tax->name}", $tax);

        return response()->json($this->tax($tax->load(['rates', 'account'])), 201);
    }

    public function updateTax(Request $request, WithholdingTax $tax): array
    {
        $data = $this->validateTax($request, false);
        if (isset($data['kind']) && $data['kind'] !== $tax->kind && WithholdingDeduction::where('withholding_tax_id', $tax->id)->exists()) {
            throw new BusinessRuleException('Tax has been withheld under it — its kind can’t change. Add a new tax instead.');
        }
        $before = $tax->only(array_keys($data));
        $tax->update($data);
        if ($changes = Activity::diff($before, $tax->only(array_keys($data)))) {
            Activity::log('withholding.tax-updated', "Changed withholding tax {$tax->name}", $tax, $changes);
        }

        return $this->tax($tax->load(['rates', 'account']));
    }

    /**
     * `{ section, tax_code, description?, entities?: [aop|sole_proprietor|company] (none = all), filer_rate, non_filer_rate }` (%).
     * The newest rate switched on for an entity type is the one suggested; switch the old one off when a rate changes.
     */
    public function storeRate(Request $request, WithholdingTax $tax): JsonResponse
    {
        $data = $request->validate([
            // Income tax rates are under a section with a code; sales tax withheld has neither.
            'section' => [$tax->kind === 'income' ? 'required' : 'nullable', 'string', 'max:40'],
            'tax_code' => [$tax->kind === 'income' ? 'required' : 'nullable', 'string', 'max:30'],
            'description' => ['nullable', 'string', 'max:255'],
            'entities' => ['nullable', 'array'],
            'entities.*' => [Rule::in(WithholdingTaxRate::ENTITIES)],
            'filer_rate' => ['required', 'numeric', 'min:0', 'max:100'],
            'non_filer_rate' => ['required', 'numeric', 'min:0', 'max:100'],
        ]);
        $entities = array_values(array_unique($data['entities'] ?? []));
        $entities = count($entities) === count(WithholdingTaxRate::ENTITIES) ? [] : $entities; // all three = all
        $rate = $tax->rates()->create([...$data, 'section' => trim((string) ($data['section'] ?? '')) ?: null, 'tax_code' => trim((string) ($data['tax_code'] ?? '')) ?: null,
            'entities' => $entities ?: null, 'created_by' => auth()->id()]);
        Activity::log('withholding.rate', "{$tax->name}".($rate->section ? " {$rate->section}" : '').($rate->tax_code ? " ({$rate->tax_code})" : '').': '
            ."{$data['filer_rate']}% filer / {$data['non_filer_rate']}% non-filer".($entities ? ' for '.implode(', ', $entities) : ''), $tax);

        return response()->json(['id' => $rate->id], 201);
    }

    /** Only a rate no tax was withheld at (else switch it off). */
    public function destroyRate(WithholdingTax $tax, WithholdingTaxRate $rate): array
    {
        abort_if($rate->withholding_tax_id !== $tax->id, 404);
        if (WithholdingDeduction::where('withholding_tax_rate_id', $rate->id)->exists()) {
            throw new BusinessRuleException('Tax was withheld at this rate — it stays on record. Switch it off instead.');
        }
        $rate->delete();
        Activity::log('withholding.rate-deleted', "{$tax->name}: removed the rate {$rate->section} ({$rate->filer_rate}% / {$rate->non_filer_rate}%)", $tax);

        return ['deleted' => true];
    }

    private function validateTax(Request $request, bool $create): array
    {
        $req = $create ? 'required' : 'sometimes';
        $data = $request->validate([
            'name' => [$req, 'string', 'min:2', 'max:80'],
            'kind' => [$req, Rule::in(WithholdingTax::KINDS)],
            'account_id' => [$req, 'integer'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
        if (isset($data['account_id'])) {
            $a = Account::find($data['account_id']);
            if (! $a || $a->type !== 'liability' || $a->is_group || ! $a->is_active || in_array($a->system_key, ['payables', 'sales_tax'], true)) {
                throw new BusinessRuleException('Pick an active liability account for the tax owed to FBR (such as “Income tax withheld”).', ['account_id' => ['Not usable.']]);
            }
        }

        return $data;
    }

    private function tax(WithholdingTax $t): array
    {
        return ['id' => $t->id, 'name' => $t->name, 'kind' => $t->kind, 'is_active' => $t->is_active,
            'account' => ['id' => $t->account_id, 'label' => $t->account?->label()],
            'rates' => $t->rates->map(fn ($r) => ['id' => $r->id, 'section' => $r->section, 'tax_code' => $r->tax_code,
                'description' => $r->description, 'entities' => $r->entities ?? [], 'filer_rate' => $r->filer_rate, 'non_filer_rate' => $r->non_filer_rate, 'is_active' => $r->is_active])->values()];
    }

    // ── Deductions, deposits, report ───────────────────────────────────────────────────

    /**
     * Tax withheld: `?from&to&withholding_tax_id&supplier_id&branch_id&deposited=0|1` →
     * `{ rows: [{ id, date, branch, supplier: { id, name, ntn, strn }, tax, filer, rate, base, amount, reason, source: { type, id, number }, deposit }], total }`.
     */
    public function deductions(Request $request): array
    {
        $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d'],
            'withholding_tax_id' => ['nullable', 'integer'], 'supplier_id' => ['nullable', 'integer'], 'deposited' => ['nullable', 'boolean'],
        ]);
        $ids = AccountsAccess::branchIds($request);
        $rows = WithholdingDeduction::with(['tax:id,name,kind', 'supplier:id,name,ntn,strn,entity_type', 'payee:id,name,ntn,entity_type', 'deposit:id,number,cpr_no,deposit_date'])
            ->whereNull('voided_at')->when($ids !== null, fn ($q) => $q->whereIn('branch_id', $ids))
            ->when($request->filled('from'), fn ($q) => $q->where('deduction_date', '>=', $request->from))
            ->when($request->filled('to'), fn ($q) => $q->where('deduction_date', '<=', $request->to))
            ->when($request->filled('withholding_tax_id'), fn ($q) => $q->where('withholding_tax_id', $request->integer('withholding_tax_id')))
            ->when($request->filled('supplier_id'), fn ($q) => $q->where('supplier_id', $request->integer('supplier_id')))
            ->when($request->has('deposited'), fn ($q) => $request->boolean('deposited') ? $q->whereNotNull('withholding_deposit_id') : $q->whereNull('withholding_deposit_id'))
            ->orderBy('deduction_date')->orderBy('id')->limit(5000)->get();
        $numbers = [
            'SupplierPayment' => SupplierPayment::whereIn('id', $rows->where('source_type', 'SupplierPayment')->pluck('source_id'))->pluck('number', 'id'),
            'SupplierAdvance' => SupplierAdvance::whereIn('id', $rows->where('source_type', 'SupplierAdvance')->pluck('source_id'))->pluck('number', 'id'),
            'ExpensePayment' => ExpensePayment::whereIn('id', $rows->where('source_type', 'ExpensePayment')->pluck('source_id'))->pluck('number', 'id'),
        ];
        $branches = Branch::whereIn('id', $rows->pluck('branch_id')->unique())->pluck('code', 'id');

        return [
            'rows' => $rows->map(fn (WithholdingDeduction $d) => [
                'id' => $d->id, 'date' => $d->deduction_date->toDateString(), 'branch' => $branches[$d->branch_id] ?? null,
                // The party: a supplier, or a payee of an expense.
                'supplier' => $d->supplier_id
                    ? ['id' => $d->supplier_id, 'name' => $d->supplier?->name, 'ntn' => $d->supplier?->ntn, 'strn' => $d->supplier?->strn, 'entity_type' => $d->supplier?->entity_type]
                    : ['id' => null, 'payee_id' => $d->payee_id, 'name' => $d->payee?->name, 'ntn' => $d->payee?->ntn, 'strn' => null, 'entity_type' => $d->payee?->entity_type],
                'tax' => ['id' => $d->withholding_tax_id, 'name' => $d->tax?->name, 'kind' => $d->tax?->kind], 'filer' => $d->filer, 'rate' => $d->rate,
                'section' => $d->section, 'tax_code' => $d->tax_code,
                'base' => $d->base, 'amount' => $d->amount, 'reason' => $d->reason,
                'source' => ['type' => $d->source_type, 'id' => $d->source_id, 'number' => $numbers[$d->source_type][$d->source_id] ?? null],
                'deposit' => $d->deposit ? ['id' => $d->deposit->id, 'number' => $d->deposit->number, 'cpr_no' => $d->deposit->cpr_no, 'date' => $d->deposit->deposit_date->toDateString()] : null,
            ])->values()->all(),
            'total' => (int) $rows->sum('amount'),
        ];
    }

    /**
     * Advance income tax (236H) paid to suppliers, party-wise: `?from&to&supplier_id&branch_id` →
     * `{ rows: [{ date, branch, supplier: { id, name, ntn, strn }, invoice_no, grn: { id, number }, amount, advance_tax }],
     * suppliers: [{ id, name, ntn, count, advance_tax }], total }` — from supplier invoices.
     */
    public function advanceTax(Request $request): array
    {
        $request->validate(['from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d'], 'supplier_id' => ['nullable', 'integer']]);
        $ids = AccountsAccess::branchIds($request);
        $scope = fn ($q, string $col) => $q->when($ids !== null, fn ($w) => $w->whereIn('branch_id', $ids))
            ->when($request->filled('from'), fn ($w) => $w->whereDate($col, '>=', $request->from))
            ->when($request->filled('to'), fn ($w) => $w->whereDate($col, '<=', $request->to))
            ->when($request->filled('supplier_id'), fn ($w) => $w->where('supplier_id', $request->integer('supplier_id')));
        $invoices = $scope(SupplierInvoice::with(['supplier:id,name,ntn,strn', 'grn:id,number'])->whereNull('voided_at')->where('advance_tax', '>', 0), 'invoice_date')->get();
        $branches = Branch::pluck('code', 'id');
        $rows = collect([
            ...$invoices->map(fn (SupplierInvoice $i) => ['date' => $i->invoice_date->toDateString(), 'branch' => $branches[$i->branch_id] ?? null,
                'supplier' => $i->supplier->only(['id', 'name', 'ntn', 'strn']), 'invoice_no' => $i->invoice_no, 'grn' => ['id' => $i->grn_id, 'number' => $i->grn?->number],
                'amount' => $i->amount, 'advance_tax' => $i->advance_tax]),
        ])->sortBy('date')->values();

        return [
            'rows' => $rows->all(),
            'suppliers' => $rows->groupBy('supplier.id')->map(fn ($g) => [...$g->first()['supplier'], 'count' => $g->count(), 'advance_tax' => (int) $g->sum('advance_tax')])
                ->sortByDesc('advance_tax')->values()->all(),
            'total' => (int) $rows->sum('advance_tax'),
        ];
    }

    /** `[{ id, number, tax, deposit_date, cpr_no, amount, account, count, voided_at }]`, newest first. */
    public function deposits(): array
    {
        return WithholdingDeposit::with('tax:id,name')->withCount('deductions')->orderByDesc('deposit_date')->orderByDesc('id')->limit(300)->get()
            ->map(fn (WithholdingDeposit $d) => ['id' => $d->id, 'number' => $d->number, 'tax' => $d->tax?->name, 'deposit_date' => $d->deposit_date->toDateString(),
                'cpr_no' => $d->cpr_no, 'amount' => $d->amount, 'account' => Account::find($d->account_id)?->label(), 'count' => $d->deductions_count,
                'voided_at' => $d->voided_at, 'void_reason' => $d->void_reason])->all();
    }

    /** `{ withholding_tax_id, deposit_date, cpr_no, account_id, deduction_ids: [..], notes? }` → 201 */
    public function storeDeposit(Request $request): JsonResponse
    {
        $data = $request->validate([
            'withholding_tax_id' => ['required', 'integer', 'exists:withholding_taxes,id'],
            'deposit_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'cpr_no' => ['required', 'string', 'min:3', 'max:60'],
            'account_id' => ['required', 'integer'],
            'deduction_ids' => ['required', 'array', 'min:1', 'max:5000'],
            'deduction_ids.*' => ['integer'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);
        $d = $this->payables->deposit($data);

        return response()->json(['id' => $d->id, 'number' => $d->number, 'amount' => $d->amount], 201);
    }

    public function voidDeposit(Request $request, WithholdingDeposit $deposit): array
    {
        $reason = trim($request->validate(['reason' => ['required', 'string', 'min:3', 'max:255']])['reason']);
        $d = $this->payables->voidDeposit($deposit, $reason);

        return ['id' => $d->id, 'voided_at' => $d->voided_at];
    }

    private function branch(Request $request): Branch
    {
        return $request->attributes->get('branch');
    }
}
