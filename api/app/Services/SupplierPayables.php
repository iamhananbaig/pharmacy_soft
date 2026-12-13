<?php

namespace App\Services;

use App\Exceptions\BusinessRuleException;
use App\Models\Branch;
use App\Models\Grn;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\SupplierAdvance;
use App\Models\SupplierAdvanceAdjustment;
use App\Models\SupplierInvoice;
use App\Models\SupplierPayment;
use App\Models\SupplierPaymentInvoice;
use App\Models\WithholdingDeduction;
use App\Models\WithholdingDeposit;
use App\Models\WithholdingTax;
use App\Support\Activity;
use App\Support\PaymentAccounts;
use App\Support\Sequence;
use App\Support\SupplierLedger;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The accountant's side of buying: supplier invoices (one per GRN, matched against it), advances
 * (generally or against a purchase order), payments against invoices that use up advances and
 * withhold tax, and deposits of the withheld tax with FBR.
 *
 * Income tax is withheld on what is paid now (not on the part an advance covers — that was taxed when
 * the advance was paid); sales tax withheld on the invoices' sales tax, in proportion to what is paid
 * of each. Rates come from the date of the payment (filer or non-filer per the supplier).
 */
class SupplierPayables
{
    public const ENTITY_LABELS = ['aop' => 'AOP', 'sole_proprietor' => 'sole proprietor', 'company' => 'company'];

    public function __construct(private readonly Bookkeeper $books) {}

    // ── Invoices ───────────────────────────────────────────────────────────────────────

    /**
     * `{ grn_id, invoice_no, invoice_date, amount, sales_tax?, advance_tax?, difference_reason?, notes? }`: the
     * supplier's invoice for one posted GRN. It must equal the GRN total + advance tax, or carry a reason; the
     * advance tax (Dr Advance income tax) and any difference go to the supplier's balance and the books.
     */
    public function postInvoice(Branch $branch, array $data): SupplierInvoice
    {
        return DB::transaction(function () use ($branch, $data) {
            $grn = Grn::whereKey($data['grn_id'])->lockForUpdate()->first();
            if (! $grn || $grn->branch_id !== $branch->id) {
                throw new BusinessRuleException('That GRN isn’t at this branch.');
            }
            if ($grn->status !== 'posted') {
                throw new BusinessRuleException("{$grn->number} isn’t posted".($grn->status === 'reversed' ? ' (it was reversed)' : '').' — only a posted GRN can be invoiced.');
            }
            if ($existing = SupplierInvoice::where('grn_id', $grn->id)->whereNull('voided_at')->first()) {
                throw new BusinessRuleException("{$grn->number} already has invoice {$existing->invoice_no}.");
            }
            $no = trim($data['invoice_no']);
            if (SupplierInvoice::where('supplier_id', $grn->supplier_id)->where('invoice_no', $no)->whereNull('voided_at')->exists()) {
                throw new BusinessRuleException("Invoice {$no} from this supplier is already posted.", ['invoice_no' => ['Already posted.']]);
            }
            $advanceTax = (int) ($data['advance_tax'] ?? 0);
            $expected = (int) $grn->total + $advanceTax;
            $difference = (int) $data['amount'] - $expected;
            $reason = trim((string) ($data['difference_reason'] ?? ''));
            if ($difference !== 0 && mb_strlen($reason) < 3) {
                throw new BusinessRuleException('The invoice is Rs '.number_format(abs($difference) / 100, 2).' '.($difference > 0 ? 'more' : 'less').' than '.$grn->number
                    .' (Rs '.number_format($grn->total / 100, 2).($advanceTax ? ' + advance tax Rs '.number_format($advanceTax / 100, 2) : '')
                    .'). Check the GRN, or give the reason to post it with the difference.', ['difference_reason' => ['Why do they differ?']]);
            }
            if ((int) ($data['sales_tax'] ?? 0) + $advanceTax > (int) $data['amount']) {
                throw new BusinessRuleException('The taxes can’t be more than the invoice amount.', ['sales_tax' => ['Too much.']]);
            }

            $invoice = SupplierInvoice::create([
                'branch_id' => $branch->id, 'supplier_id' => $grn->supplier_id, 'grn_id' => $grn->id, 'invoice_no' => $no,
                'invoice_date' => $data['invoice_date'], 'amount' => (int) $data['amount'], 'sales_tax' => (int) ($data['sales_tax'] ?? 0), 'advance_tax' => $advanceTax,
                'difference' => $difference, 'difference_reason' => $difference ? $reason : null, 'notes' => $data['notes'] ?? null, 'created_by' => auth()->id(),
            ]);
            $date = $invoice->invoice_date->toDateString();
            if ($advanceTax) {
                SupplierLedger::post($branch, $grn->supplier_id, 'invoice-advance-tax', $advanceTax, "Advance tax on invoice {$no} ({$grn->number})", $invoice, $date);
            }
            if ($difference) {
                SupplierLedger::post($branch, $grn->supplier_id, 'invoice-difference', $difference, "Invoice {$no} vs {$grn->number}: {$reason}", $invoice, $date);
            }
            if ($advanceTax || $difference) {
                $this->books->supplierInvoice($invoice);
            }
            Activity::log('supplier.invoice', "Posted invoice {$no} for {$grn->number} (Rs ".number_format($invoice->amount / 100, 2).')'
                .($advanceTax ? ', advance tax Rs '.number_format($advanceTax / 100, 2) : '')
                .($difference ? ', difference Rs '.number_format($difference / 100, 2).": {$reason}" : ''), $invoice);

            return $invoice;
        });
    }

    /** Takes an invoice back (nothing paid against it): its difference comes off the balance again. */
    public function voidInvoice(SupplierInvoice $invoice, string $reason): SupplierInvoice
    {
        return DB::transaction(function () use ($invoice, $reason) {
            $invoice = SupplierInvoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            if ($invoice->voided_at) {
                throw new BusinessRuleException('This invoice is already voided.');
            }
            if ($this->paidOn([$invoice->id])[$invoice->id] ?? 0) {
                throw new BusinessRuleException('Payments were made against this invoice — void them first.');
            }
            $invoice->update(['voided_at' => now(), 'voided_by' => auth()->id(), 'void_reason' => $reason]);
            $branch = Branch::findOrFail($invoice->branch_id);
            if ($invoice->advance_tax) {
                SupplierLedger::post($branch, $invoice->supplier_id, 'invoice-advance-tax-void', -$invoice->advance_tax, "Invoice {$invoice->invoice_no} voided: {$reason}", $invoice);
            }
            if ($invoice->difference) {
                SupplierLedger::post($branch, $invoice->supplier_id, 'invoice-difference-void', -$invoice->difference, "Invoice {$invoice->invoice_no} voided: {$reason}", $invoice);
            }
            if ($invoice->advance_tax || $invoice->difference) {
                $this->books->supplierInvoiceVoid($invoice);
            }
            Activity::log('supplier.invoice-voided', "Voided invoice {$invoice->invoice_no}: {$reason}", $invoice);

            return $invoice;
        });
    }

    /** Paid so far on each invoice, by payments not voided: `[invoice id => paisa]`. */
    public function paidOn(array $invoiceIds): array
    {
        return SupplierPaymentInvoice::whereIn('supplier_invoice_id', $invoiceIds)
            ->whereHas('payment', fn ($q) => $q->whereNull('voided_at'))
            ->groupBy('supplier_invoice_id')->selectRaw('supplier_invoice_id, SUM(amount) as paid')
            ->pluck('paid', 'supplier_invoice_id')->map(fn ($v) => (int) $v)->all();
    }

    /** Used so far of each advance, by payments not voided: `[advance id => paisa]`. */
    public function usedOf(array $advanceIds): array
    {
        return SupplierAdvanceAdjustment::whereIn('supplier_advance_id', $advanceIds)
            ->whereHas('payment', fn ($q) => $q->whereNull('voided_at'))
            ->groupBy('supplier_advance_id')->selectRaw('supplier_advance_id, SUM(amount) as used')
            ->pluck('used', 'supplier_advance_id')->map(fn ($v) => (int) $v)->all();
    }

    /**
     * What a supplier can be paid at a branch: invoices with something left to pay, advances with
     * something left, GRNs not invoiced yet, and the rest of the balance (earlier balances, returns…).
     */
    public function openItems(Branch $branch, Supplier $supplier): array
    {
        $invoices = SupplierInvoice::with('grn:id,number,purchase_order_id,total')->where('branch_id', $branch->id)->where('supplier_id', $supplier->id)
            ->whereNull('voided_at')->orderBy('invoice_date')->orderBy('id')->get();
        $paid = $this->paidOn($invoices->pluck('id')->all());
        $open = $invoices->map(fn (SupplierInvoice $i) => [
            'id' => $i->id, 'invoice_no' => $i->invoice_no, 'invoice_date' => $i->invoice_date->toDateString(), 'amount' => $i->amount,
            'sales_tax' => $i->sales_tax, 'paid' => $paid[$i->id] ?? 0, 'due' => $i->amount - ($paid[$i->id] ?? 0),
            'grn' => ['id' => $i->grn->id, 'number' => $i->grn->number, 'purchase_order_id' => $i->grn->purchase_order_id],
        ])->filter(fn ($i) => $i['due'] !== 0)->values();

        $advances = SupplierAdvance::with('purchaseOrder:id,number')->where('branch_id', $branch->id)->where('supplier_id', $supplier->id)
            ->whereNull('voided_at')->orderBy('advance_date')->orderBy('id')->get();
        $used = $this->usedOf($advances->pluck('id')->all());
        $left = $advances->map(fn (SupplierAdvance $a) => [
            'id' => $a->id, 'number' => $a->number, 'advance_date' => $a->advance_date->toDateString(), 'amount' => $a->amount,
            'left' => $a->amount - ($used[$a->id] ?? 0), 'purchase_order' => $a->purchaseOrder ? ['id' => $a->purchaseOrder->id, 'number' => $a->purchaseOrder->number] : null,
        ])->filter(fn ($a) => $a['left'] > 0)->values();

        $uninvoiced = Grn::where('branch_id', $branch->id)->where('supplier_id', $supplier->id)->where('status', 'posted')
            ->whereNotExists(fn ($q) => $q->from('supplier_invoices')->whereColumn('supplier_invoices.grn_id', 'grns.id')->whereNull('supplier_invoices.voided_at'))
            ->orderBy('posted_at')->get(['id', 'number', 'total', 'posted_at', 'purchase_order_id']);
        $balance = SupplierLedger::balance($branch, $supplier->id);

        return [
            'balance' => $balance,
            'invoices' => $open,
            'advances' => $left,
            'not_invoiced' => $uninvoiced->map(fn ($g) => ['id' => $g->id, 'number' => $g->number, 'total' => (int) $g->total, 'date' => $g->posted_at?->toDateString(),
                'purchase_order_id' => $g->purchase_order_id])->values(),
            // Owed but on no open invoice: GRNs not invoiced yet, earlier balances, returns and adjustments.
            'other' => $balance - (int) $open->sum('due'),
            'supplier' => $this->supplierTaxInfo($supplier),
        ];
    }

    // ── Withholding ────────────────────────────────────────────────────────────────────

    /**
     * The taxes to withhold from a supplier on `$date`: `$incomeBase` for income tax, `$salesBase` for
     * sales tax. `$overrides`: `[{ withholding_tax_id, amount, reason? }]` — a different amount needs a reason.
     *
     * @return list<array{tax: WithholdingTax, filer: bool, rate: float, base: int, computed: int, amount: int, reason: ?string}>
     */
    public function withholding(Supplier $supplier, string $date, int $incomeBase, int $salesBase, array $overrides = []): array
    {
        $exempt = $supplier->taxExemptions()->pluck('withholding_taxes.id')->all();
        $over = collect($overrides)->keyBy('withholding_tax_id');
        $lines = [];
        foreach (WithholdingTax::where('is_active', true)->orderBy('id')->get() as $tax) {
            if (in_array($tax->id, $exempt, true)) {
                continue;
            }
            $base = $tax->kind === 'income' ? $incomeBase : $salesBase;
            if ($base <= 0) {
                continue;
            }
            $rate = $tax->rateOn($date, $supplier->entity_type);
            if (! $rate && ! $tax->rates()->exists()) {
                continue; // not set up: nothing withheld under it
            }
            if (! $rate) {
                throw new BusinessRuleException("{$tax->name}: no rate on ".date('d-M-y', strtotime($date)).' for '
                    .($supplier->entity_type ? self::ENTITY_LABELS[$supplier->entity_type].' suppliers' : 'a supplier without an entity type — set it on the supplier (AOP, sole proprietor or company)')
                    .', or add the rate in Accounts → Withholding tax.');
            }
            $filer = $tax->kind === 'income' ? $supplier->income_tax_filer : $supplier->sales_tax_filer;
            $pct = $filer ? $rate->filer_rate : $rate->non_filer_rate;
            $computed = (int) round($base * $pct / 100);
            $amount = $computed;
            $reason = null;
            if ($o = $over->get($tax->id)) {
                $amount = (int) $o['amount'];
                $reason = trim((string) ($o['reason'] ?? '')) ?: null;
                if ($amount < 0 || $amount > $base) {
                    throw new BusinessRuleException("{$tax->name}: the amount must be between 0 and the amount it is worked out on.");
                }
                if ($amount !== $computed && ! $reason) {
                    throw new BusinessRuleException("{$tax->name}: Rs ".number_format($amount / 100, 2).' instead of Rs '.number_format($computed / 100, 2).' — give the reason.', ['taxes' => ['Reason needed.']]);
                }
            }
            if ($amount === 0 && $computed === 0) {
                continue;
            }
            $lines[] = ['tax' => $tax, 'filer' => $filer, 'rate' => $pct, 'section' => $rate->section, 'tax_code' => $rate->tax_code, 'description' => $rate->description, 'base' => $base, 'computed' => $computed, 'amount' => $amount, 'reason' => $amount !== $computed ? $reason : null];
        }

        return $lines;
    }

    private function saveDeductions(array $lines, Branch $branch, int $supplierId, string $sourceType, int $sourceId, string $date): void
    {
        foreach ($lines as $l) {
            if ($l['amount'] > 0) {
                WithholdingDeduction::create([
                    'branch_id' => $branch->id, 'supplier_id' => $supplierId, 'withholding_tax_id' => $l['tax']->id, 'source_type' => $sourceType, 'source_id' => $sourceId,
                    'deduction_date' => $date, 'filer' => $l['filer'], 'rate' => $l['rate'], 'section' => $l['section'], 'tax_code' => $l['tax_code'], 'base' => $l['base'], 'amount' => $l['amount'], 'reason' => $l['reason'],
                ]);
            }
        }
    }

    /** Before a payment or advance is voided: its tax mustn't be deposited yet. Marks its deductions voided. */
    private function voidDeductions(string $sourceType, int $sourceId): void
    {
        $rows = WithholdingDeduction::where('source_type', $sourceType)->where('source_id', $sourceId)->lockForUpdate()->get();
        if ($rows->whereNotNull('withholding_deposit_id')->isNotEmpty()) {
            throw new BusinessRuleException('Tax withheld from it has been deposited with FBR — void that deposit first.');
        }
        WithholdingDeduction::whereIn('id', $rows->pluck('id'))->update(['voided_at' => now()]);
    }

    public function supplierTaxInfo(Supplier $supplier): array
    {
        return ['id' => $supplier->id, 'name' => $supplier->name, 'ntn' => $supplier->ntn, 'strn' => $supplier->strn, 'entity_type' => $supplier->entity_type,
            'income_tax_filer' => $supplier->income_tax_filer, 'sales_tax_filer' => $supplier->sales_tax_filer,
            'exempt_tax_ids' => $supplier->taxExemptions()->pluck('withholding_taxes.id')->all()];
    }

    // ── Advances ───────────────────────────────────────────────────────────────────────

    /** `{ supplier_id, purchase_order_id?, advance_date, amount (gross), method, account_id?, reference?, notes?, taxes? }` */
    public function createAdvance(Branch $branch, array $data): SupplierAdvance
    {
        $supplier = Supplier::findOrFail($data['supplier_id']);
        $date = $data['advance_date'];
        if (! empty($data['purchase_order_id'])) {
            $po = PurchaseOrder::find($data['purchase_order_id']);
            if (! $po || $po->branch_id !== $branch->id || $po->supplier_id !== $supplier->id) {
                throw new BusinessRuleException('That purchase order isn’t this supplier’s at this branch.');
            }
            if (in_array($po->status, ['cancelled', 'received'], true)) {
                throw new BusinessRuleException("{$po->number} is {$po->status}.");
            }
        }
        $accountId = PaymentAccounts::account($data['account_id'] ?? null, $data['method'], $date, true);
        $taxes = $this->withholding($supplier, $date, (int) $data['amount'], 0, $data['taxes'] ?? []);
        $tax = array_sum(array_column($taxes, 'amount'));

        return DB::transaction(function () use ($branch, $data, $supplier, $date, $accountId, $taxes, $tax) {
            $advance = SupplierAdvance::create([
                'branch_id' => $branch->id, 'supplier_id' => $supplier->id, 'purchase_order_id' => $data['purchase_order_id'] ?? null,
                'number' => Sequence::document('ADV', $branch), 'advance_date' => $date, 'amount' => (int) $data['amount'],
                'paid' => (int) $data['amount'] - $tax, 'tax_withheld' => $tax, 'method' => $data['method'], 'account_id' => $accountId,
                'reference' => $data['reference'] ?? null, 'notes' => $data['notes'] ?? null, 'created_by' => auth()->id(),
            ]);
            $this->saveDeductions($taxes, $branch, $supplier->id, 'SupplierAdvance', $advance->id, $date);
            $this->books->supplierAdvance($advance);
            Activity::log('supplier.advance', "Advance {$advance->number} to {$supplier->name}: Rs ".number_format($advance->amount / 100, 2)
                .($tax ? ' (tax withheld Rs '.number_format($tax / 100, 2).')' : ''), $advance);

            return $advance;
        });
    }

    public function voidAdvance(SupplierAdvance $advance, string $reason): SupplierAdvance
    {
        return DB::transaction(function () use ($advance, $reason) {
            $advance = SupplierAdvance::whereKey($advance->id)->lockForUpdate()->firstOrFail();
            if ($advance->voided_at) {
                throw new BusinessRuleException('This advance is already voided.');
            }
            if ($this->usedOf([$advance->id])[$advance->id] ?? 0) {
                throw new BusinessRuleException('Part of this advance was used in a payment — void that payment first.');
            }
            $this->voidDeductions('SupplierAdvance', $advance->id);
            $advance->update(['voided_at' => now(), 'voided_by' => auth()->id(), 'void_reason' => $reason]);
            $this->books->supplierAdvanceVoid($advance);
            Activity::log('supplier.advance-voided', "Voided advance {$advance->number}: {$reason}", $advance);

            return $advance;
        });
    }

    // ── Payments against invoices ──────────────────────────────────────────────────────

    /**
     * `{ supplier_id, payment_date, method, account_id?, reference?, notes?, invoices: [{ id, amount }],
     * on_account?, advances?: [{ id, amount }], taxes?: [{ withholding_tax_id, amount, reason? }] }`.
     * Settles the invoices (and on-account part); the advances and tax withheld cover part, the rest is paid out.
     */
    public function pay(Branch $branch, array $data): SupplierPayment
    {
        $supplier = Supplier::findOrFail($data['supplier_id']);
        $date = $data['payment_date'];

        return DB::transaction(function () use ($branch, $data, $supplier, $date) {
            $invoiceRows = collect($data['invoices'] ?? [])->filter(fn ($r) => (int) $r['amount'] !== 0);
            $invoices = SupplierInvoice::with('grn:id,number')->whereIn('id', $invoiceRows->pluck('id'))->lockForUpdate()->get()->keyBy('id');
            $paid = $this->paidOn($invoices->keys()->all());
            $salesBase = 0;
            $settled = 0;
            foreach ($invoiceRows as $r) {
                $inv = $invoices->get($r['id']);
                if (! $inv || $inv->branch_id !== $branch->id || $inv->supplier_id !== $supplier->id || $inv->voided_at) {
                    throw new BusinessRuleException('An invoice isn’t this supplier’s at this branch, or it was voided.');
                }
                $due = $inv->amount - ($paid[$inv->id] ?? 0);
                $amount = (int) $r['amount'];
                if ($amount < 0 || $amount > $due) {
                    throw new BusinessRuleException("Invoice {$inv->invoice_no}: pay up to Rs ".number_format($due / 100, 2).'.');
                }
                $settled += $amount;
                $salesBase += $inv->amount ? (int) round($inv->sales_tax * $amount / $inv->amount) : 0;
            }
            $onAccount = (int) ($data['on_account'] ?? 0);
            $settled += $onAccount;
            if ($settled <= 0) {
                throw new BusinessRuleException('Pick the invoices to pay (or an amount on account).');
            }

            $advanceRows = collect($data['advances'] ?? [])->filter(fn ($r) => (int) $r['amount'] > 0);
            $advances = SupplierAdvance::whereIn('id', $advanceRows->pluck('id'))->lockForUpdate()->get()->keyBy('id');
            $used = $this->usedOf($advances->keys()->all());
            $adjusted = 0;
            foreach ($advanceRows as $r) {
                $adv = $advances->get($r['id']);
                if (! $adv || $adv->branch_id !== $branch->id || $adv->supplier_id !== $supplier->id || $adv->voided_at) {
                    throw new BusinessRuleException('An advance isn’t this supplier’s at this branch, or it was voided.');
                }
                $left = $adv->amount - ($used[$adv->id] ?? 0);
                if ((int) $r['amount'] > $left) {
                    throw new BusinessRuleException("Advance {$adv->number}: only Rs ".number_format($left / 100, 2).' is left.');
                }
                $adjusted += (int) $r['amount'];
            }
            if ($adjusted > $settled) {
                throw new BusinessRuleException('More advance than the amount being settled.');
            }

            // Income tax on what is paid now; the advance part was taxed when the advance was paid.
            $taxes = $this->withholding($supplier, $date, $settled - $adjusted, $salesBase, $data['taxes'] ?? []);
            $tax = array_sum(array_column($taxes, 'amount'));
            $cash = $settled - $adjusted - $tax;
            if ($cash < 0) {
                throw new BusinessRuleException('The advance and tax withheld come to more than the amount being settled.');
            }
            $accountId = $cash > 0 ? PaymentAccounts::account($data['account_id'] ?? null, $data['method'], $date, true) : null;
            $drawerId = $cash > 0 ? PaymentAccounts::drawer($data['drawer_user_id'] ?? null, $data['method'], $branch) : null;

            $payment = SupplierPayment::create([
                'branch_id' => $branch->id, 'supplier_id' => $supplier->id, 'number' => Sequence::document('PAY', $branch), 'payment_date' => $date,
                'amount' => $cash, 'settled' => $settled, 'advance_adjusted' => $adjusted, 'tax_withheld' => $tax,
                'method' => $data['method'], 'account_id' => $accountId, 'drawer_user_id' => $drawerId, 'reference' => $data['reference'] ?? null, 'notes' => $data['notes'] ?? null, 'created_by' => auth()->id(),
            ]);
            foreach ($invoiceRows as $r) {
                $payment->invoices()->create(['supplier_invoice_id' => $r['id'], 'amount' => (int) $r['amount']]);
            }
            foreach ($advanceRows as $r) {
                $payment->adjustments()->create(['supplier_advance_id' => $r['id'], 'amount' => (int) $r['amount']]);
            }
            $this->saveDeductions($taxes, $branch, $supplier->id, 'SupplierPayment', $payment->id, $date);

            $refs = self::invoiceRefs($payment);
            SupplierLedger::post($branch, $supplier->id, 'payment', -$settled, $payment->number.($refs ? " — {$refs}" : ' on account'), $payment, $date);
            $this->books->supplierPayment($payment);
            Activity::log('supplier.payment', "Paid {$supplier->name} {$payment->number}: settled Rs ".number_format($settled / 100, 2)
                .($adjusted ? ', advance Rs '.number_format($adjusted / 100, 2) : '').($tax ? ', tax withheld Rs '.number_format($tax / 100, 2) : '')
                .', paid Rs '.number_format($cash / 100, 2), $payment);

            return $payment;
        });
    }

    /** Called when a payment is voided: its tax mustn't be deposited; deductions are marked voided. */
    public function beforeVoidPayment(SupplierPayment $payment): void
    {
        $this->voidDeductions('SupplierPayment', $payment->id);
    }

    /** "invoice 5521 (GRN-BR1-2612-7), invoice 5530 (GRN-…)" — what a payment settled. */
    public static function invoiceRefs(SupplierPayment $payment): string
    {
        return $payment->invoices()->with('invoice.grn:id,number')->get()
            ->map(fn (SupplierPaymentInvoice $pi) => "invoice {$pi->invoice->invoice_no} ({$pi->invoice->grn->number})")->implode(', ');
    }

    // ── Deposits ───────────────────────────────────────────────────────────────────────

    /** `{ withholding_tax_id, deposit_date, cpr_no, account_id, deduction_ids: [..], notes? }` — the deductions it pays. */
    public function deposit(array $data): WithholdingDeposit
    {
        return DB::transaction(function () use ($data) {
            $tax = WithholdingTax::findOrFail($data['withholding_tax_id']);
            $rows = WithholdingDeduction::whereIn('id', $data['deduction_ids'])->lockForUpdate()->get();
            if ($rows->count() !== count(array_unique($data['deduction_ids']))) {
                throw new BusinessRuleException('Some deductions weren’t found — refresh the list.');
            }
            foreach ($rows as $d) {
                if ($d->withholding_tax_id !== $tax->id || $d->withholding_deposit_id || $d->voided_at) {
                    throw new BusinessRuleException('Only deductions of this tax that aren’t deposited (or voided) can go in a deposit.');
                }
            }
            $accountId = PaymentAccounts::account($data['account_id'], 'bank', $data['deposit_date'], true);
            $deposit = WithholdingDeposit::create([
                'withholding_tax_id' => $tax->id, 'number' => Sequence::monthly('WHD'), 'deposit_date' => $data['deposit_date'], 'cpr_no' => trim($data['cpr_no']),
                'amount' => (int) $rows->sum('amount'), 'account_id' => $accountId, 'notes' => $data['notes'] ?? null, 'created_by' => auth()->id(),
            ]);
            WithholdingDeduction::whereIn('id', $rows->pluck('id'))->update(['withholding_deposit_id' => $deposit->id]);
            $this->books->withholdingDeposit($deposit);
            Activity::log('withholding.deposit', "Deposited {$tax->name} Rs ".number_format($deposit->amount / 100, 2)." (CPR {$deposit->cpr_no})", $deposit);

            return $deposit;
        });
    }

    public function voidDeposit(WithholdingDeposit $deposit, string $reason): WithholdingDeposit
    {
        return DB::transaction(function () use ($deposit, $reason) {
            $deposit = WithholdingDeposit::whereKey($deposit->id)->lockForUpdate()->firstOrFail();
            if ($deposit->voided_at) {
                throw new BusinessRuleException('This deposit is already voided.');
            }
            $deposit->update(['voided_at' => now(), 'voided_by' => auth()->id(), 'void_reason' => $reason]);
            $this->books->withholdingDepositVoid($deposit);
            WithholdingDeduction::where('withholding_deposit_id', $deposit->id)->update(['withholding_deposit_id' => null]);
            Activity::log('withholding.deposit-voided', "Voided deposit {$deposit->number} (CPR {$deposit->cpr_no}): {$reason}", $deposit);

            return $deposit;
        });
    }

    /** Deposit's deductions grouped by branch (for the voucher lines). @return Collection<int, int> branch id => amount */
    public static function depositByBranch(WithholdingDeposit $deposit): Collection
    {
        return WithholdingDeduction::where('withholding_deposit_id', $deposit->id)
            ->groupBy('branch_id')->selectRaw('branch_id, SUM(amount) as amount')->pluck('amount', 'branch_id')->map(fn ($v) => (int) $v);
    }
}
