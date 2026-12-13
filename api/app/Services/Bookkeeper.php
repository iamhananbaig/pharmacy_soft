<?php

namespace App\Services;

use App\Exceptions\BusinessRuleException;
use App\Models\Account;
use App\Models\Branch;
use App\Models\CashClosing;
use App\Models\CustomerLedgerEntry;
use App\Models\CustomerPayment;
use App\Models\ExpenseBill;
use App\Models\Grn;
use App\Models\JournalEntry;
use App\Models\PurchaseOrder;
use App\Models\PurchaseReturn;
use App\Models\Sale;
use App\Models\SaleReturn;
use App\Models\StockAdjustment;
use App\Models\StockImport;
use App\Models\StockMovement;
use App\Models\SupplierAdvance;
use App\Models\SupplierInvoice;
use App\Models\SupplierLedgerEntry;
use App\Models\SupplierPayment;
use App\Models\WithholdingDeduction;
use App\Models\WithholdingDeposit;
use App\Models\WithholdingTax;
use App\Support\AccountsConfig;
use App\Support\Activity;
use App\Support\ChartOfAccounts;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Posts the automatic entries. Sales, voids and refunds post one summary voucher each per day for the
 * whole business, every line tagged with its branch (`postDay`, nightly and on demand); every other document (payment, GRN, stock change, cash
 * closing) becomes one journal entry, written inside the document's own transaction. Nothing is
 * posted for a document dated before the books start.
 *
 * An undo (void, GRN reversal, payment void) posts the opposite of what the document posts —
 * built from the document, not from its entry — so a document from before the books started
 * (already in the opening entry) is undone correctly too.
 */
class Bookkeeper
{
    public function __construct(private readonly JournalService $journal) {}

    // ── Sales: one voucher per branch per day each for sales, voids and refunds ──────────

    /**
     * Posts a day for the whole business: its bills not yet posted (Sales), the bills voided that day (Voids)
     * and the returns of that day (Refunds) — three summary vouchers at most, each line tagged with its branch
     * (like a cost centre). Each document keeps the voucher that holds it, so running this again posts only
     * what came in since.
     *
     * @return list<JournalEntry>
     */
    public function postDay(string $date): array
    {
        if (! JournalService::books($date)) {
            return [];
        }

        return array_values(array_filter(array_map(fn ($kind) => $this->postDayKind($date, $kind), self::DAY_KINDS)));
    }

    /** The three summary vouchers of a day, in posting order. */
    public const DAY_KINDS = ['sales-day', 'voids-day', 'returns-day'];

    /** Posts one of a day's vouchers (what came in since the last one) and marks its documents. */
    private function postDayKind(string $date, string $kind, ?string $note = null): ?JournalEntry
    {
        return DB::transaction(function () use ($date, $kind, $note) {
            [$docs, $v, $table, $column] = $this->dayVoucher($date, $kind, true);
            if ($docs->isEmpty() || ! $v['lines']) {
                return null;
            }
            $entry = $this->journal->post([
                'branch' => Branch::findOrFail($docs->min('branch_id')), 'date' => $date, 'type' => $kind,
                'memo' => $v['memo'].($note ? ' — '.$note : ''), 'source' => null,
            ], $v['lines']);
            $this->mark($table, $column, $docs->pluck('id')->all(), $entry);

            return $entry;
        });
    }

    /**
     * A day voucher as it stands, for the whole business: the bills / voids / returns not yet in the books and
     * the voucher they make, one line per account and branch. `after` = the Sales days that must go in first
     * (bills voided or returned that are not in the books yet).
     *
     * @return array{0: Collection, 1: array, 2: string, 3: string}
     */
    private function dayVoucher(string $date, string $kind, bool $lock = false): array
    {
        $label = Carbon::parse($date)->format('d-M-y');
        $codes = Branch::pluck('code', 'id');
        $lockIt = fn ($q) => $lock ? $q->lockForUpdate() : $q;
        $daysOf = fn ($sales) => $sales->filter(fn ($s) => $s->journal_entry_id === null)
            ->map(fn ($s) => 'sales-day:'.$s->created_at->toDateString())->unique()->values()->all();
        $split = fn ($docs, string $one) => $docs->count().' '.$one.($docs->count() === 1 ? '' : 's').' ('
            .$docs->groupBy('branch_id')->map(fn ($g, $b) => ($codes[$b] ?? $b).' '.$g->count())->implode(', ').')';
        // Each document's lines carry its branch.
        $tag = fn ($docs, callable $lines) => $docs->flatMap(fn ($d) => array_map(fn ($l) => $l ? [...$l, $d->branch_id] : null, $lines($d)))->all();

        if ($kind === 'sales-day') {
            $docs = $lockIt(Sale::with(['items', 'payments'])->whereDate('created_at', $date)->whereNull('journal_entry_id')->orderBy('id'))->get();

            return [$docs, ['memo' => "Sales {$label}: ".$split($docs, 'bill'), 'number' => "Sales {$label}",
                'lines' => self::mergeByBranch($tag($docs, fn (Sale $s) => $this->saleLines($s))), 'after' => []], 'sales', 'journal_entry_id'];
        }
        if ($kind === 'voids-day') {
            $docs = $lockIt(Sale::with(['items', 'payments'])->whereNotNull('voided_at')->whereDate('voided_at', $date)->whereNull('void_journal_entry_id')->orderBy('id'))->get();

            return [$docs, ['memo' => "Voids {$label}: ".$split($docs, 'bill'), 'number' => "Voids {$label}",
                'lines' => self::mergeByBranch(self::swap($tag($docs, fn (Sale $s) => $this->saleLines($s)))), 'after' => $daysOf($docs)], 'sales', 'void_journal_entry_id'];
        }
        $docs = $lockIt(SaleReturn::with(['items.saleItem', 'sale'])->whereDate('created_at', $date)->whereNull('journal_entry_id')->orderBy('id'))->get();
        $branches = Branch::whereIn('id', $docs->pluck('branch_id')->unique())->get()->keyBy('id');

        return [$docs, ['memo' => "Refunds {$label}: ".$split($docs, 'return'), 'number' => "Refunds {$label}",
            'lines' => self::mergeByBranch($tag($docs, fn (SaleReturn $r) => $this->returnLines($r, $branches[$r->branch_id]))), 'after' => $daysOf($docs->pluck('sale')->filter())],
            'sale_returns', 'journal_entry_id'];
    }

    /**
     * One line per account and branch; debits and credits netted; zero lines dropped.
     *
     * @param  list<array{0: Account, 1: int, 2: int, 3: int}|null>  $lines  [account, debit, credit, branch id] (a swapped line keeps its branch)
     * @return list<array{account: Account, branch_id: int, debit: int, credit: int}>
     */
    private static function mergeByBranch(array $lines): array
    {
        $net = [];
        foreach (array_filter($lines) as $l) {
            [$account, $dr, $cr] = $l;
            $branch = $l[3];
            $k = "{$account->id}|{$branch}";
            $net[$k] ??= ['account' => $account, 'branch_id' => (int) $branch, 'amount' => 0];
            $net[$k]['amount'] += (int) $dr - (int) $cr;
        }

        return array_values(array_map(fn ($n) => ['account' => $n['account'], 'branch_id' => $n['branch_id'], 'debit' => max($n['amount'], 0), 'credit' => max(-$n['amount'], 0)],
            array_filter($net, fn ($n) => $n['amount'] !== 0)));
    }

    /**
     * Posts every day not yet posted, up to `$until` (default yesterday) — the whole business.
     *
     * @return list<JournalEntry>
     */
    public function postPending(?string $until = null): array
    {
        $until ??= today()->subDay()->toDateString();
        $posted = [];
        foreach (array_unique(array_column(self::pending(null, $until), 'date')) as $date) {
            $posted = [...$posted, ...$this->postDay($date)];
        }

        return $posted;
    }

    /**
     * Branch-days with bills, voids or returns not yet in the books (from the start date, up to `$until`):
     * `[{ branch_id, date, sales, voids, returns }]`, oldest first.
     *
     * @param  int[]|null  $branchIds
     */
    public static function pending(?array $branchIds = null, ?string $until = null): array
    {
        $start = AccountsConfig::startDate();
        if (! $start) {
            return [];
        }
        $until ??= today()->toDateString();
        $count = fn ($q, string $col, string $key) => $q
            ->when($branchIds !== null, fn ($w) => $w->whereIn('branch_id', $branchIds))
            ->whereDate($col, '>=', $start)->whereDate($col, '<=', $until)
            ->groupBy('branch_id', DB::raw("DATE({$col})"))->selectRaw("branch_id, DATE({$col}) as d, COUNT(*) as n, '{$key}' as k")->get();
        $rows = collect([
            ...$count(DB::table('sales')->whereNull('journal_entry_id'), 'created_at', 'sales'),
            ...$count(DB::table('sales')->whereNotNull('voided_at')->whereNull('void_journal_entry_id'), 'voided_at', 'voids'),
            ...$count(DB::table('sale_returns')->whereNull('journal_entry_id'), 'created_at', 'returns'),
        ]);
        $out = [];
        foreach ($rows as $r) {
            $k = "{$r->branch_id}|{$r->d}";
            $out[$k] ??= ['branch_id' => (int) $r->branch_id, 'date' => (string) $r->d, 'sales' => 0, 'voids' => 0, 'returns' => 0];
            $out[$k][$r->k] = (int) $r->n;
        }

        return collect($out)->sortBy([['date', 'asc'], ['branch_id', 'asc']])->values()->all();
    }

    /** Records which voucher holds these documents. */
    private function mark(string $table, string $column, array $ids, ?JournalEntry $entry): void
    {
        if ($entry && $ids) {
            DB::table($table)->whereIn('id', $ids)->update([$column => $entry->id]);
        }
    }

    /** A return: refund out by its method, sales returns and their tax back; the goods back into stock at cost. */
    private function returnLines(SaleReturn $return, Branch $branch): array
    {
        $tax = 0;
        $gross = 0;
        foreach ($return->items as $item) {
            $gross += $item->amount;
            $line = $item->saleItem;
            $tax += $line->total > 0 ? (int) round($item->amount * $line->tax_amount / $line->total) : 0;
        }
        $cost = $this->movementValue('SaleReturn', $return->id);

        return [
            [ChartOfAccounts::system('sales_returns'), $gross - $tax, 0],
            [ChartOfAccounts::system('sales_tax'), $tax, 0],
            $this->rounding(-$return->rounding),
            [$this->methodAccount($return->refund_method, $branch), 0, $return->total],
            [ChartOfAccounts::system('inventory'), $cost, 0],
            [ChartOfAccounts::system('cogs'), 0, $cost],
        ];
    }

    private function saleLines(Sale $sale): array
    {
        $sale->loadMissing(['items', 'payments']);
        $branch = Branch::findOrFail($sale->branch_id);
        $lines = [];
        foreach ($sale->payments as $p) {
            // The bank keeps its fee: what it owes is the payment less the fee.
            $lines[] = [$this->methodAccount($p->method, $branch), $p->amount - $p->fee, 0];
            $lines[] = $p->fee > 0 ? [ChartOfAccounts::system('bank_charges'), $p->fee, 0] : null;
        }
        $net = (int) $sale->items->sum('total');
        $cost = (int) $sale->items->sum('cost');
        $lines[] = [ChartOfAccounts::system('sales'), 0, $net - $sale->tax_total];
        $lines[] = [ChartOfAccounts::system('sales_tax'), 0, $sale->tax_total];
        $lines[] = $this->rounding($sale->rounding);
        $lines[] = [ChartOfAccounts::system('cogs'), $cost, 0];
        $lines[] = [ChartOfAccounts::system('inventory'), 0, $cost];

        return $lines;
    }

    // ── Customers ──────────────────────────────────────────────────────────────────────

    public function customerPayment(CustomerPayment $p): ?JournalEntry
    {
        return $this->post($p->branch_id, $p->payment_date->toDateString(), 'customer-payment', "Received {$p->number}", $p, $this->customerPaymentLines($p));
    }

    public function customerPaymentVoid(CustomerPayment $p): ?JournalEntry
    {
        return $this->post($p->branch_id, today()->toDateString(), 'customer-payment-void', "{$p->number} voided", $p, self::swap($this->customerPaymentLines($p)));
    }

    private function customerPaymentLines(CustomerPayment $p): array
    {
        $into = $p->account_id ? Account::findOrFail($p->account_id) : $this->methodAccount($p->method, Branch::findOrFail($p->branch_id));

        return [[$into, $p->amount, 0], [ChartOfAccounts::system('receivables'), 0, $p->amount]];
    }

    /** Opening balance (against Opening balances) or adjustment (against Balance adjustments) on a customer's account; + = owes more. */
    public function customerEntry(CustomerLedgerEntry $e): ?JournalEntry
    {
        $other = ChartOfAccounts::system($e->type === 'opening' ? 'opening_balances' : 'balance_adjustments');
        $lines = self::signed(ChartOfAccounts::system('receivables'), $other, $e->amount);

        return $this->post($e->branch_id, $e->entry_date->toDateString(), 'customer-'.$e->type, "Customer {$e->type}: {$e->description}", $e, $lines);
    }

    // ── Suppliers & purchasing ─────────────────────────────────────────────────────────

    /** Dated the GRN's date. */
    public function grn(Grn $grn): ?JournalEntry
    {
        return $this->postOrHold($this->grnVoucher($grn));
    }

    public function grnReversal(Grn $grn): ?JournalEntry
    {
        $v = $this->grnReversalVoucher($grn);
        // Its GRN still waiting for the accountant: the reversal waits too (it can't go in first).
        if (! self::reviewed() && $this->isHeld($this->grnVoucher($grn))) {
            $this->assertCanHold($v['date']);

            return null;
        }

        return $this->postOrHold($v);
    }

    private function grnVoucher(Grn $grn): array
    {
        return $this->voucher($grn->branch_id, ($grn->grn_date ?? $grn->posted_at ?? today())->toDateString(), 'grn',
            "Goods received {$grn->number}", $grn, $this->grnLines($grn), $grn->posted_at);
    }

    private function grnReversalVoucher(Grn $grn): array
    {
        return $this->voucher($grn->branch_id, ($grn->reversed_at ?? now())->toDateString(), 'grn-reversal', "{$grn->number} reversed", $grn,
            self::swap($this->grnLines($grn)), $grn->reversed_at, 'grn');
    }

    /** Stock in (after discounts); owed to the supplier. Fixed-asset GRNs: each category's cost account. */
    private function grnLines(Grn $grn): array
    {
        if ($grn->kind === 'asset') {
            return FixedAssets::grnLines($grn);
        }

        return self::signed(ChartOfAccounts::system('inventory'), ChartOfAccounts::system('payables'), (int) $grn->total);
    }

    /** Owed less by the credit; stock out at cost; the difference between credit and cost to its own account. */
    public function purchaseReturn(PurchaseReturn $return): ?JournalEntry
    {
        return $this->postOrHold($this->purchaseReturnVoucher($return));
    }

    private function purchaseReturnVoucher(PurchaseReturn $return): array
    {
        $cost = -$this->movementValue('PurchaseReturn', $return->id);
        $diff = $return->total - $cost;

        return $this->voucher($return->branch_id, $return->created_at->toDateString(), 'purchase-return', "Returned {$return->number} to the supplier", $return, [
            [ChartOfAccounts::system('payables'), $return->total, 0],
            [ChartOfAccounts::system('inventory'), 0, $cost],
            [ChartOfAccounts::system('purchase_return_diff'), max(-$diff, 0), max($diff, 0)],
        ], $return->created_at);
    }

    public function supplierPayment(SupplierPayment $p): ?JournalEntry
    {
        $refs = SupplierPayables::invoiceRefs($p);

        return $this->post($p->branch_id, $p->payment_date->toDateString(), 'supplier-payment', "Paid {$p->number}".($refs ? " — {$refs}" : ''), $p, $this->supplierPaymentLines($p), $p->drawer_user_id);
    }

    /** Voiding a payment reverses the voucher it posted (whatever it held: invoices, advances, adjustments). */
    public function supplierPaymentVoid(SupplierPayment $p): ?JournalEntry
    {
        $entry = JournalEntry::where('source_type', 'SupplierPayment')->where('source_id', $p->id)->where('type', 'supplier-payment')->first();

        return $entry ? $this->journal->reverse($entry, max(today()->toDateString(), $entry->entry_date->toDateString()), "{$p->number} voided", false) : null;
    }

    /** What it settled off the payable; paid out of the bank / cash, the advances it used and the tax withheld. */
    private function supplierPaymentLines(SupplierPayment $p): array
    {
        $from = $p->account_id ? Account::findOrFail($p->account_id) : ChartOfAccounts::cashFor(Branch::findOrFail($p->branch_id));
        $settled = $p->settled ?: $p->amount; // payments from before advances and tax settle what they paid

        return [
            [ChartOfAccounts::system('payables'), $settled, 0],
            [$from, 0, $p->amount],
            [ChartOfAccounts::system('supplier_advances'), 0, $p->advance_adjusted],
            ...$this->taxLines('SupplierPayment', $p->id),
        ];
    }

    /** Credit lines for the tax withheld from a payment or advance, one per tax account. */
    private function taxLines(string $type, int $id): array
    {
        return WithholdingDeduction::with('tax.account')->where('source_type', $type)->where('source_id', $id)->get()
            ->map(fn (WithholdingDeduction $d) => [$d->tax->account, 0, $d->amount])->all();
    }

    /** Paid ahead of the bills (net, no tax): Advances to suppliers against the bank / cash. */
    public function supplierAdvance(SupplierAdvance $a): ?JournalEntry
    {
        return $this->post($a->branch_id, $a->advance_date->toDateString(), 'supplier-advance', "Advance {$a->number}".($a->purchase_order_id ? ' against '.PurchaseOrder::whereKey($a->purchase_order_id)->value('number') : ''),
            $a, $this->supplierAdvanceLines($a));
    }

    public function supplierAdvanceVoid(SupplierAdvance $a): ?JournalEntry
    {
        return $this->post($a->branch_id, today()->toDateString(), 'supplier-advance-void', "{$a->number} voided", $a, self::swap($this->supplierAdvanceLines($a)));
    }

    private function supplierAdvanceLines(SupplierAdvance $a): array
    {
        $from = $a->account_id ? Account::findOrFail($a->account_id) : ChartOfAccounts::cashFor(Branch::findOrFail($a->branch_id));

        return self::signed(ChartOfAccounts::system('supplier_advances'), $from, $a->amount);
    }

    /**
     * A supplier invoice's own entry: its advance income tax (236H) and any difference from its GRN, both
     * added to what is owed to the supplier.
     */
    public function supplierInvoice(SupplierInvoice $i): ?JournalEntry
    {
        return $this->post($i->branch_id, $i->invoice_date->toDateString(), 'supplier-invoice', "Invoice {$i->invoice_no}".($i->advance_tax ? ' — advance tax' : '').($i->difference ? " — {$i->difference_reason}" : ''),
            $i, $this->supplierInvoiceLines($i));
    }

    public function supplierInvoiceVoid(SupplierInvoice $i): ?JournalEntry
    {
        return $this->post($i->branch_id, today()->toDateString(), 'supplier-invoice-void', "Invoice {$i->invoice_no} voided", $i, self::swap($this->supplierInvoiceLines($i)));
    }

    private function supplierInvoiceLines(SupplierInvoice $i): array
    {
        return [
            [ChartOfAccounts::system('advance_tax'), $i->advance_tax, 0],
            ...self::signed(ChartOfAccounts::system('invoice_differences'), ChartOfAccounts::system('payables'), $i->difference),
            [ChartOfAccounts::system('payables'), 0, $i->advance_tax],
        ];
    }

    /** An expense recorded before it is paid: the expense against Expenses payable, dated the bill. */
    public function expenseBill(ExpenseBill $b): ?JournalEntry
    {
        $b->loadMissing(['payee:id,name', 'account']);

        return $this->post($b->branch_id, $b->bill_date->toDateString(), 'expense-bill', "{$b->account->name} — {$b->payee->name}".($b->bill_no ? " (bill {$b->bill_no})" : '')." {$b->number}", $b,
            $this->expenseBillLines($b));
    }

    public function expenseBillVoid(ExpenseBill $b): ?JournalEntry
    {
        $b->loadMissing(['payee:id,name', 'account']);

        return $this->post($b->branch_id, today()->toDateString(), 'expense-bill-void', "{$b->number} voided", $b, self::swap($this->expenseBillLines($b)));
    }

    /** The expense (or capital work) and any advance tax on the bill, owed in the party's ledger (else Expenses payable). */
    private function expenseBillLines(ExpenseBill $b): array
    {
        return [
            [$b->account, $b->amount, 0],
            [ChartOfAccounts::system('advance_tax'), (int) $b->advance_tax, 0],
            [$b->payableAccount ?? ChartOfAccounts::system('expenses_payable'), 0, $b->amount + (int) $b->advance_tax],
        ];
    }

    /** Withheld tax paid to FBR: the tax account (each branch its share) against the bank. */
    public function withholdingDeposit(WithholdingDeposit $d, bool $undo = false): ?JournalEntry
    {
        $date = $undo ? today()->toDateString() : $d->deposit_date->toDateString();
        if (! JournalService::books($date)) {
            return null;
        }
        $tax = WithholdingTax::with('account')->findOrFail($d->withholding_tax_id);
        $byBranch = SupplierPayables::depositByBranch($d);
        $lines = $byBranch->map(fn ($amount, $branchId) => ['account' => $tax->account, 'branch_id' => $branchId, 'debit' => $undo ? 0 : $amount, 'credit' => $undo ? $amount : 0])->values()->all();
        $lines[] = ['account' => Account::findOrFail($d->account_id), 'debit' => $undo ? $d->amount : 0, 'credit' => $undo ? 0 : $d->amount];

        return $this->journal->post([
            'branch' => Branch::findOrFail($byBranch->keys()->first()), 'date' => $date, 'type' => $undo ? 'withholding-deposit-void' : 'withholding-deposit',
            'memo' => ($undo ? 'Voided: ' : '')."{$tax->name} deposited — CPR {$d->cpr_no}", 'reference' => $d->cpr_no, 'source' => $d,
        ], $lines);
    }

    public function withholdingDepositVoid(WithholdingDeposit $d): ?JournalEntry
    {
        return $this->withholdingDeposit($d, true);
    }

    /** Opening balance or adjustment on what a branch owes a supplier; + = owed more. */
    public function supplierEntry(SupplierLedgerEntry $e): ?JournalEntry
    {
        $other = ChartOfAccounts::system($e->type === 'opening' ? 'opening_balances' : 'balance_adjustments');

        return $this->post($e->branch_id, $e->entry_date->toDateString(), 'supplier-'.$e->type, "Supplier {$e->type}: {$e->description}", $e, self::signed($other, ChartOfAccounts::system('payables'), $e->amount));
    }

    // ── Stock ──────────────────────────────────────────────────────────────────────────

    /** Adjustments, counts and write-offs at cost: losses to Stock loss (expired stock to its own account), gains back. */
    public function stockAdjustment(StockAdjustment $a): ?JournalEntry
    {
        return $this->postOrHold($this->stockAdjustmentVoucher($a));
    }

    private function stockAdjustmentVoucher(StockAdjustment $a): array
    {
        $other = ChartOfAccounts::system($a->reason === 'expired' ? 'expired_stock' : 'stock_loss');
        $label = $a->reason === 'expired' ? 'Expired stock written off' : ($a->reason === 'count' ? 'Shelf count differences' : "Stock adjustment ({$a->reason})");

        return $this->voucher($a->branch_id, $a->created_at->toDateString(), 'stock-adjustment', "{$label} #{$a->id}", $a,
            self::signed(ChartOfAccounts::system('inventory'), $other, $a->value), $a->created_at);
    }

    /** Opening stock entered after the books started: stock against Opening balances. */
    public function stockImport(StockImport $import): ?JournalEntry
    {
        return $this->postOrHold($this->stockImportVoucher($import));
    }

    public function stockImportReversal(StockImport $import): ?JournalEntry
    {
        $v = $this->stockImportReversalVoucher($import);
        if (! self::reviewed() && $this->isHeld($this->stockImportVoucher($import))) {
            $this->assertCanHold($v['date']);

            return null;
        }

        return $this->postOrHold($v);
    }

    private function stockImportVoucher(StockImport $import): array
    {
        return $this->voucher($import->branch_id, ($import->posted_at ?? now())->toDateString(), 'stock-opening', "Opening stock “{$import->name}”", $import,
            $this->stockImportLines($import), $import->posted_at);
    }

    private function stockImportReversalVoucher(StockImport $import): array
    {
        // The stock has just been taken back out: value the import by what went in.
        return $this->voucher($import->branch_id, ($import->reversed_at ?? now())->toDateString(), 'stock-opening-reversal', "Opening stock “{$import->name}” reversed", $import,
            self::swap($this->stockImportLines($import, true)), $import->reversed_at, 'stock-opening');
    }

    private function stockImportLines(StockImport $import, bool $inOnly = false): array
    {
        $value = (int) round((float) StockMovement::where('reference_type', 'StockImport')->where('reference_id', $import->id)
            ->when($inOnly, fn ($q) => $q->where('qty', '>', 0))->sum(DB::raw('qty * unit_cost')));

        return self::signed(ChartOfAccounts::system('inventory'), ChartOfAccounts::system('opening_balances'), $value);
    }

    // ── Vouchers waiting for the accountant ──────────────────────────────────────────

    /**
     * Whether stock documents (GRNs, purchase returns, adjustments, opening stock) wait for the
     * accountant instead of posting themselves (Accounts settings `stock_vouchers`).
     */
    public static function reviewed(): bool
    {
        return AccountsConfig::get()['stock_vouchers'] === 'review';
    }

    /**
     * Vouchers waiting to be posted, oldest first (`$branchIds` null = all; `$until` = dated up to):
     * `[{ key, type, label, number, date, branch_id, memo, total, lines: [{ account_id, account, debit, credit }], after, document: { type, id } }]`.
     * `after` = keys of the vouchers that must go in first (a reversal's own document; the Sales days of bills voided
     * or returned), still waiting. Daily sales / voids / refunds are listed when the accountant posts (`reviewed()`).
     *
     * @param  int[]|null  $branchIds
     */
    public function held(?array $branchIds = null, ?string $until = null): array
    {
        if (! AccountsConfig::startDate()) {
            return [];
        }
        // Stock documents: nothing has been held unless holding was switched on (it records when).
        $since = AccountsConfig::get()['stock_vouchers_since'] ?: '9999-12-31';
        // Documents of these types without their voucher, done since holding began.
        $without = function (string $model, string $type, string $at) use ($branchIds, $since) {
            $table = (new $model)->getTable();

            return $model::query()
                ->when($branchIds !== null, fn ($q) => $q->whereIn('branch_id', $branchIds))
                ->whereNotNull($at)
                ->where($at, '>=', $since)
                ->whereNotExists(fn ($q) => $q->from('journal_entries')->whereColumn('journal_entries.source_id', "{$table}.id")
                    ->where('journal_entries.source_type', class_basename($model))->where('journal_entries.type', $type))
                ->orderBy('id')->get();
        };
        $vouchers = [
            ...$without(Grn::class, 'grn', 'posted_at')->map(fn ($d) => $this->grnVoucher($d)),
            ...$without(Grn::class, 'grn-reversal', 'reversed_at')->map(fn ($d) => $this->grnReversalVoucher($d)),
            ...$without(PurchaseReturn::class, 'purchase-return', 'created_at')->map(fn ($d) => $this->purchaseReturnVoucher($d)),
            ...$without(StockAdjustment::class, 'stock-adjustment', 'created_at')->map(fn ($d) => $this->stockAdjustmentVoucher($d)),
            ...$without(StockImport::class, 'stock-opening', 'posted_at')->map(fn ($d) => $this->stockImportVoucher($d)),
            ...$without(StockImport::class, 'stock-opening-reversal', 'reversed_at')->map(fn ($d) => $this->stockImportReversalVoucher($d)),
        ];
        $vouchers = array_values(array_filter($vouchers, fn ($v) => JournalService::books($v['date']) && $v['lines'] && ($until === null || $v['date'] <= $until)));
        // Daily sales, voids and refunds: one voucher each per day for the whole business, lines by branch.
        foreach (self::reviewed() ? array_unique(array_column(self::pending($branchIds, $until), 'date')) : [] as $date) {
            foreach (self::DAY_KINDS as $kind) {
                [, $v] = $this->dayVoucher($date, $kind);
                if ($v['lines']) {
                    $vouchers[] = [...$v, 'key' => "{$kind}:{$date}", 'type' => $kind, 'date' => $date, 'branch_id' => null,
                        'source' => null, 'document' => ['type' => 'Day', 'id' => 0]];
                }
            }
        }
        $keys = array_flip(array_column($vouchers, 'key'));
        $order = fn ($v) => [$v['date'], $v['after'] ? 1 : 0, array_search($v['type'], self::DAY_KINDS, true) === false ? 9 : array_search($v['type'], self::DAY_KINDS, true), $v['key']];
        usort($vouchers, fn ($a, $b) => $order($a) <=> $order($b));

        return array_map(fn ($v) => [
            'key' => $v['key'], 'type' => $v['type'], 'label' => self::HELD_LABELS[$v['type']], 'number' => $v['number'], 'date' => $v['date'],
            'branch_id' => $v['branch_id'], 'memo' => $v['memo'], 'total' => array_sum(array_column($v['lines'], 'debit')),
            'lines' => array_map(fn ($l) => ['account_id' => $l['account']->id, 'account' => $l['account']->label(), 'branch_id' => $l['branch_id'] ?? null,
                'debit' => $l['debit'], 'credit' => $l['credit']], $v['lines']),
            // An undo waits for its own document's voucher only while that one is still waiting.
            'after' => array_values(array_filter($v['after'], fn ($k) => isset($keys[$k]))),
            'document' => $v['document'] ?? ['type' => class_basename($v['source']), 'id' => $v['source']->getKey()],
        ], $vouchers);
    }

    /**
     * Posts the chosen waiting vouchers (by `key`), oldest first, each in its own transaction.
     * `$note` is added to each voucher's memo.
     *
     * @param  string[]  $keys
     * @return list<JournalEntry>
     */
    public function postHeld(array $keys, ?array $branchIds = null, ?string $note = null): array
    {
        $chosen = array_flip($keys);
        $posted = [];
        foreach ($this->held($branchIds) as $row) {
            if (! isset($chosen[$row['key']])) {
                continue;
            }
            foreach ($row['after'] as $first) {
                if (! isset($chosen[$first])) {
                    throw new BusinessRuleException("{$row['number']}: post {$this->keyNumber($first)} first — it can’t go into the books before the bills / document it undoes.");
                }
            }
            if (in_array($row['type'], self::DAY_KINDS, true)) {
                [$kind, $date] = explode(':', $row['key']);
                $posted[] = $this->postDayKind($date, $kind, $note);

                continue;
            }
            $posted[] = DB::transaction(function () use ($row, $note) {
                [$type, $id] = explode(':', $row['key']);
                $model = 'App\\Models\\'.$row['document']['type'];
                $doc = $model::whereKey($id)->lockForUpdate()->firstOrFail();
                if (JournalEntry::where('source_type', $row['document']['type'])->where('source_id', $id)->where('type', $type)->exists()) {
                    throw new BusinessRuleException("{$row['number']} is already in the books — refresh the list.");
                }
                $v = match ($type) {
                    'grn' => $this->grnVoucher($doc),
                    'grn-reversal' => $this->grnReversalVoucher($doc),
                    'purchase-return' => $this->purchaseReturnVoucher($doc),
                    'stock-adjustment' => $this->stockAdjustmentVoucher($doc),
                    'stock-opening' => $this->stockImportVoucher($doc),
                    'stock-opening-reversal' => $this->stockImportReversalVoucher($doc),
                };
                if ($note) {
                    $v['memo'] .= ' — '.$note;
                }

                return $this->postVoucher($v);
            });
        }
        $posted = array_values(array_filter($posted));
        if ($posted) {
            Activity::log('accounts.vouchers-posted', 'Posted '.count($posted).' waiting voucher(s): '.collect($posted)->pluck('number')->implode(', '), null);
        }

        return $posted;
    }

    /** "Sales 12-Dec-26" / "GRN-…" for a waiting voucher's key (messages). */
    private function keyNumber(string $key): string
    {
        $parts = explode(':', $key);
        if (in_array($parts[0], self::DAY_KINDS, true)) {
            return ['sales-day' => 'Sales', 'voids-day' => 'Voids', 'returns-day' => 'Refunds'][$parts[0]].' '.Carbon::parse($parts[1])->format('d-M-y');
        }

        return match ($parts[0]) {
            'grn' => Grn::whereKey($parts[1])->value('number') ?? $key,
            'stock-opening' => "Opening stock #{$parts[1]}",
            default => $key,
        };
    }

    public const HELD_LABELS = [
        'sales-day' => 'Day’s sales', 'voids-day' => 'Day’s voids', 'returns-day' => 'Day’s refunds',
        'grn' => 'Goods received', 'grn-reversal' => 'GRN reversed', 'purchase-return' => 'Purchase return',
        'stock-adjustment' => 'Stock adjustment', 'stock-opening' => 'Opening stock', 'stock-opening-reversal' => 'Opening stock reversed',
    ];

    /** A document's voucher: the header and its merged lines; `key` names it in the waiting list. */
    private function voucher(int $branchId, string $date, string $type, string $memo, Model $source, array $lines, mixed $at, ?string $after = null): array
    {
        $key = "{$type}:{$source->getKey()}";

        return [
            'key' => $key, 'branch_id' => $branchId, 'date' => $date, 'type' => $type, 'memo' => $memo, 'source' => $source,
            'number' => $source->number ?? ($source instanceof StockImport ? "Opening stock #{$source->id}" : "Adjustment #{$source->id}"),
            'lines' => self::merge($lines), 'at' => $at, 'after' => $after ? ["{$after}:{$source->getKey()}"] : [],
        ];
    }

    /** Posted now, or — when the accountant posts stock vouchers — left waiting (the month must still be open). */
    private function postOrHold(array $v): ?JournalEntry
    {
        if (self::reviewed()) {
            $this->assertCanHold($v['date']);

            return null;
        }

        return $this->postVoucher($v);
    }

    /** Whether this voucher is (or would be) waiting in the list: in the books' period, not posted, done since holding began. */
    private function isHeld(array $v): bool
    {
        $since = AccountsConfig::get()['stock_vouchers_since'] ?: null;

        return $since && JournalService::books($v['date']) && $v['lines']
            && $v['at'] && $v['at']->toDateTimeString() >= $since
            && ! JournalEntry::where('source_type', class_basename($v['source']))->where('source_id', $v['source']->getKey())->where('type', $v['type'])->exists();
    }

    /** A document dated in a closed month can't wait for a voucher that could never be posted. */
    private function assertCanHold(string $date): void
    {
        $locked = AccountsConfig::lockedThrough();
        if (JournalService::books($date) && $locked !== null && $date <= $locked) {
            throw new BusinessRuleException("The books are closed up to {$locked}. Use a date in an open month.");
        }
    }

    private function postVoucher(array $v): ?JournalEntry
    {
        return $this->post($v['branch_id'], $v['date'], $v['type'], $v['memo'], $v['source'], $v['lines']);
    }

    // ── Cash ───────────────────────────────────────────────────────────────────────────

    /** A drawer's difference at closing: short = Cash over / short against the branch's cash; over = the other way. */
    public function cashClosing(CashClosing $c): ?JournalEntry
    {
        $cash = ChartOfAccounts::cashFor(Branch::findOrFail($c->branch_id));
        $c->loadMissing('cashier:id,name');

        return $this->post($c->branch_id, $c->date->toDateString(), 'cash-closing', "Cash closing difference — {$c->cashier?->name}".($c->shift > 1 ? " (shift {$c->shift})" : ''), $c,
            self::signed($cash, ChartOfAccounts::system('cash_over_short'), $c->variance), $c->user_id);
    }

    // ── Helpers ────────────────────────────────────────────────────────────────────────

    /** The account a till payment method lands in: cash → the branch's cash, on account → receivables, others as set (else "to sort out"). */
    public function methodAccount(string $method, Branch $branch): Account
    {
        if ($method === 'cash') {
            return ChartOfAccounts::cashFor($branch);
        }
        if ($method === 'credit') {
            return ChartOfAccounts::system('receivables');
        }
        $id = AccountsConfig::get()['method_accounts'][$method] ?? null;
        $account = $id ? Account::where('is_active', true)->find($id) : null;

        return $account ?? ChartOfAccounts::system('till_suspense');
    }

    /**
     * @param  list<array{0: Account, 1: int, 2: int}|null>  $lines  [account, debit, credit]; zero and null lines are dropped, same account + side merged
     */
    private function post(int $branchId, string $date, string $type, string $memo, ?Model $source, array $lines, ?int $drawerUserId = null): ?JournalEntry
    {
        if (! JournalService::books($date)) {
            return null;
        }
        $merged = self::merge($lines);
        if (! $merged) {
            return null;
        }

        return $this->journal->post([
            'branch' => Branch::findOrFail($branchId), 'date' => $date, 'type' => $type, 'memo' => $memo,
            'source' => $source, 'drawer_user_id' => $drawerUserId,
        ], $merged);
    }

    /**
     * One line per account: debits and credits to the same account are netted; zero lines dropped.
     *
     * @return list<array{account: Account, debit: int, credit: int}>
     */
    private static function merge(array $lines): array
    {
        // Already merged (a held voucher being posted).
        if ($lines && isset(array_values($lines)[0]['account'])) {
            return $lines;
        }
        $net = [];
        $accounts = [];
        foreach (array_filter($lines) as [$account, $dr, $cr]) {
            $net[$account->id] = ($net[$account->id] ?? 0) + (int) $dr - (int) $cr;
            $accounts[$account->id] = $account;
        }
        $merged = [];
        foreach ($net as $id => $amount) {
            if ($amount !== 0) {
                $merged[] = ['account' => $accounts[$id], 'debit' => max($amount, 0), 'credit' => max(-$amount, 0)];
            }
        }

        return $merged;
    }

    /** Rounding added to a bill (+) is income; taken off (−) is a cost. */
    private function rounding(int $rounding): ?array
    {
        return $rounding ? [ChartOfAccounts::system('rounding'), max(-$rounding, 0), max($rounding, 0)] : null;
    }

    /** Value at cost of the stock movements of a document (signed: + in, − out). */
    private function movementValue(string $type, int $id): int
    {
        return (int) round((float) StockMovement::where('reference_type', $type)->where('reference_id', $id)->sum(DB::raw('qty * unit_cost')));
    }

    /** `$amount` debited to `$debit` and credited to `$credit` (the other way round when negative). */
    private static function signed(Account $debit, Account $credit, int $amount): array
    {
        return [[$debit, $amount, 0], [$credit, 0, $amount]];
    }

    /** @param  list<array|null>  $lines */
    private static function swap(array $lines): array
    {
        return array_map(fn ($l) => $l ? [$l[0], $l[2], $l[1], ...array_slice($l, 3)] : null, $lines);
    }
}
