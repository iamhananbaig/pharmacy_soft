<?php

namespace App\Services;

use App\Exceptions\BusinessRuleException;
use App\Models\Account;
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
use App\Support\ChartOfAccounts;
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
        foreach ($data['adjustments'] ?? [] as $r) {
            if (($r['type'] ?? null) !== 'withholding') {
                throw new BusinessRuleException('An advance takes tax withheld only.');
            }
        }
        $adj = PaymentAdjustments::build(['advance' => ['label' => 'advance', 'paid' => (int) $data['amount'], 'sales_tax' => 0]], $data['adjustments'] ?? [], [
            'entity_type' => $supplier->entity_type, 'income_tax_filer' => $supplier->income_tax_filer, 'sales_tax_filer' => $supplier->sales_tax_filer,
        ], $date);
        $tax = $adj['withheld'];

        return DB::transaction(function () use ($branch, $data, $supplier, $date, $accountId, $adj, $tax) {
            $advance = SupplierAdvance::create([
                'branch_id' => $branch->id, 'supplier_id' => $supplier->id, 'purchase_order_id' => $data['purchase_order_id'] ?? null,
                'number' => Sequence::document('ADV', $branch), 'advance_date' => $date, 'amount' => (int) $data['amount'],
                'paid' => (int) $data['amount'] - $tax, 'tax_withheld' => $tax, 'method' => $data['method'], 'account_id' => $accountId,
                'reference' => $data['reference'] ?? null, 'notes' => $data['notes'] ?? null, 'created_by' => auth()->id(),
            ]);
            foreach ($adj['deductions'] as $d) {
                WithholdingDeduction::create([...$d, 'branch_id' => $branch->id, 'supplier_id' => $supplier->id, 'source_type' => 'SupplierAdvance',
                    'source_id' => $advance->id, 'deduction_date' => $date]);
            }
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
     * The payment as it would post, nothing saved: `{ supplier, date, settled, advance_adjusted, adjustments (PaymentAdjustments),
     * amount (paid out), invoices, advances, lines }`. `$data`: `{ supplier_id, payment_date, method, account_id?, reference?,
     * invoices: [{ id, amount }], on_account?, advances?: [{ id, amount }], adjustments?: [rows] }`.
     */
    public function build(Branch $branch, array $data, bool $lock = false): array
    {
        $supplier = Supplier::findOrFail($data['supplier_id']);
        $date = $data['payment_date'];
        $invoiceRows = collect($data['invoices'] ?? [])->filter(fn ($r) => (int) $r['amount'] !== 0)->values();
        $q = SupplierInvoice::with('grn:id,number')->whereIn('id', $invoiceRows->pluck('id'));
        $invoices = ($lock ? $q->lockForUpdate() : $q)->get()->keyBy('id');
        $paid = $this->paidOn($invoices->keys()->all());
        $items = [];
        $picked = [];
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
            $picked[] = ['invoice' => $inv, 'amount' => $amount];
            $items[(string) $inv->id] = ['label' => "invoice {$inv->invoice_no}", 'paid' => $amount,
                'sales_tax' => $inv->amount ? (int) round($inv->sales_tax * $amount / $inv->amount) : 0];
        }
        $onAccount = (int) ($data['on_account'] ?? 0);
        if ($onAccount > 0) {
            $items['account'] = ['label' => 'on account', 'paid' => $onAccount, 'sales_tax' => 0];
        }
        $settled = array_sum(array_column($items, 'paid'));
        if ($settled <= 0) {
            throw new BusinessRuleException('Pick the invoices to pay (or an amount on account).');
        }

        $advanceRows = collect($data['advances'] ?? [])->filter(fn ($r) => (int) $r['amount'] > 0)->values();
        $q = SupplierAdvance::whereIn('id', $advanceRows->pluck('id'));
        $advances = ($lock ? $q->lockForUpdate() : $q)->get()->keyBy('id');
        $used = $this->usedOf($advances->keys()->all());
        $usedRows = [];
        foreach ($advanceRows as $r) {
            $adv = $advances->get($r['id']);
            if (! $adv || $adv->branch_id !== $branch->id || $adv->supplier_id !== $supplier->id || $adv->voided_at) {
                throw new BusinessRuleException('An advance isn’t this supplier’s at this branch, or it was voided.');
            }
            $left = $adv->amount - ($used[$adv->id] ?? 0);
            if ((int) $r['amount'] > $left) {
                throw new BusinessRuleException("Advance {$adv->number}: only Rs ".number_format($left / 100, 2).' is left.');
            }
            $usedRows[] = ['advance' => $adv, 'amount' => (int) $r['amount']];
        }
        $adjusted = array_sum(array_column($usedRows, 'amount'));
        if ($adjusted > $settled) {
            throw new BusinessRuleException('More advance than the amount being settled.');
        }

        $adj = PaymentAdjustments::build($items, $data['adjustments'] ?? [], [
            'entity_type' => $supplier->entity_type, 'income_tax_filer' => $supplier->income_tax_filer, 'sales_tax_filer' => $supplier->sales_tax_filer,
        ], $date);
        $cash = $settled - $adjusted - $adj['reduce'] + $adj['add'];

        $payables = ChartOfAccounts::system('payables');
        $lines = [];
        foreach ($picked as $p) {
            $lines[] = ['account' => $payables, 'debit' => $p['amount'], 'credit' => 0, 'memo' => "Invoice {$p['invoice']->invoice_no} ({$p['invoice']->grn->number})"];
        }
        if ($onAccount > 0) {
            $lines[] = ['account' => $payables, 'debit' => $onAccount, 'credit' => 0, 'memo' => 'On account'];
        }
        foreach ($usedRows as $u) {
            $lines[] = ['account' => ChartOfAccounts::system('supplier_advances'), 'debit' => 0, 'credit' => $u['amount'], 'memo' => "Advance {$u['advance']->number}"];
        }
        array_push($lines, ...$adj['lines']);
        if ($cash > 0) {
            $from = $data['method'] === 'cash' ? ChartOfAccounts::cashFor($branch) : (! empty($data['account_id']) ? Account::find($data['account_id']) : null);
            $lines[] = ['account' => $from, 'debit' => 0, 'credit' => $cash, 'memo' => $data['reference'] ?? null];
        }

        return ['supplier' => $supplier, 'date' => $date, 'settled' => $settled, 'advance_adjusted' => $adjusted, 'adjustments' => $adj, 'amount' => $cash,
            'invoices' => $picked, 'on_account' => $onAccount, 'advances' => $usedRows, 'lines' => $lines];
    }

    /** The preview as JSON (live voucher in the Pay window). */
    public function preview(Branch $branch, array $data): array
    {
        $v = $this->build($branch, $data);

        return [
            'settled' => $v['settled'], 'advance_adjusted' => $v['advance_adjusted'], 'tax_withheld' => $v['adjustments']['withheld'],
            'reduce' => $v['adjustments']['reduce'], 'add' => $v['adjustments']['add'], 'amount' => $v['amount'],
            'adjustments' => PaymentAdjustments::record($v['adjustments']['rows']),
            'lines' => self::linesJson($v['lines']),
        ];
    }

    public static function linesJson(array $lines): array
    {
        return array_map(fn ($l) => ['account_id' => $l['account']?->id, 'account' => $l['account']?->label() ?? 'Pick the account it is paid from',
            'memo' => $l['memo'] ?? null, 'debit' => $l['debit'], 'credit' => $l['credit']], $lines);
    }

    /** Saves and posts exactly what `build()` shows. */
    public function pay(Branch $branch, array $data): SupplierPayment
    {
        return DB::transaction(function () use ($branch, $data) {
            $v = $this->build($branch, $data, true);
            if ($v['amount'] < 0) {
                throw new BusinessRuleException('The advances and adjustments come to more than is being paid.');
            }
            $date = $v['date'];
            $supplier = $v['supplier'];
            $accountId = $v['amount'] > 0 ? PaymentAccounts::account($data['account_id'] ?? null, $data['method'], $date, true) : null;
            $drawerId = $v['amount'] > 0 ? PaymentAccounts::drawer($data['drawer_user_id'] ?? null, $data['method'], $branch) : null;

            $payment = SupplierPayment::create([
                'branch_id' => $branch->id, 'supplier_id' => $supplier->id, 'number' => Sequence::document('PAY', $branch), 'payment_date' => $date,
                'amount' => $v['amount'], 'settled' => $v['settled'], 'advance_adjusted' => $v['advance_adjusted'], 'tax_withheld' => $v['adjustments']['withheld'],
                'adjustments' => PaymentAdjustments::record($v['adjustments']['rows']),
                'method' => $data['method'], 'account_id' => $accountId, 'drawer_user_id' => $drawerId, 'reference' => $data['reference'] ?? null, 'notes' => $data['notes'] ?? null, 'created_by' => auth()->id(),
            ]);
            foreach ($v['invoices'] as $p) {
                $payment->invoices()->create(['supplier_invoice_id' => $p['invoice']->id, 'amount' => $p['amount']]);
            }
            foreach ($v['advances'] as $u) {
                $payment->adjustments()->create(['supplier_advance_id' => $u['advance']->id, 'amount' => $u['amount']]);
            }
            foreach ($v['adjustments']['deductions'] as $d) {
                WithholdingDeduction::create([...$d, 'branch_id' => $branch->id, 'supplier_id' => $supplier->id, 'source_type' => 'SupplierPayment',
                    'source_id' => $payment->id, 'deduction_date' => $date]);
            }

            $refs = self::invoiceRefs($payment);
            SupplierLedger::post($branch, $supplier->id, 'payment', -$v['settled'], $payment->number.($refs ? " — {$refs}" : ' on account'), $payment, $date);
            if (JournalService::books($date)) {
                $from = $accountId ? Account::findOrFail($accountId) : ChartOfAccounts::cashFor($branch);
                app(JournalService::class)->post([
                    'branch' => $branch, 'date' => $date, 'type' => 'supplier-payment', 'memo' => "Paid {$payment->number}".($refs ? " — {$refs}" : ''),
                    'payee' => $supplier->name, 'reference' => $payment->reference, 'source' => $payment, 'drawer_user_id' => $drawerId,
                ], array_map(fn ($l) => $l['account'] ? $l : [...$l, 'account' => $from], $v['lines']));
            }
            Activity::log('supplier.payment', "Paid {$supplier->name} {$payment->number}: settled Rs ".number_format($v['settled'] / 100, 2)
                .($v['advance_adjusted'] ? ', advance Rs '.number_format($v['advance_adjusted'] / 100, 2) : '')
                .($v['adjustments']['reduce'] ? ', adjustments −Rs '.number_format($v['adjustments']['reduce'] / 100, 2) : '')
                .($v['adjustments']['add'] ? ', +Rs '.number_format($v['adjustments']['add'] / 100, 2) : '')
                .', paid Rs '.number_format($v['amount'] / 100, 2), $payment);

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
