<?php

namespace App\Services;

use App\Models\Account;
use App\Models\Branch;
use App\Models\CashClosing;
use App\Models\CustomerLedgerEntry;
use App\Models\CustomerPayment;
use App\Models\Grn;
use App\Models\JournalEntry;
use App\Models\PurchaseReturn;
use App\Models\Sale;
use App\Models\SaleReturn;
use App\Models\StockAdjustment;
use App\Models\StockImport;
use App\Models\StockMovement;
use App\Models\SupplierLedgerEntry;
use App\Models\SupplierPayment;
use App\Support\AccountsConfig;
use App\Support\ChartOfAccounts;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Posts the automatic entries: each document (sale, return, payment, GRN, stock change, cash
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

    // ── Sales ──────────────────────────────────────────────────────────────────────────

    /** Payments in (cash, card, … on account), sales and sales tax out, rounding; cost of the goods out of stock. */
    public function sale(Sale $sale): ?JournalEntry
    {
        return $this->post($sale->branch_id, $sale->created_at->toDateString(), 'sale', "Sale {$sale->number}", $sale, $this->saleLines($sale));
    }

    public function saleVoid(Sale $sale): ?JournalEntry
    {
        return $this->post($sale->branch_id, today()->toDateString(), 'sale-void', "Sale {$sale->number} voided", $sale, self::swap($this->saleLines($sale)));
    }

    public function saleReturn(SaleReturn $return): ?JournalEntry
    {
        $return->loadMissing(['items.saleItem', 'sale']);
        $branch = Branch::findOrFail($return->branch_id);
        $tax = 0;
        $gross = 0;
        foreach ($return->items as $item) {
            $gross += $item->amount;
            $line = $item->saleItem;
            $tax += $line->total > 0 ? (int) round($item->amount * $line->tax_amount / $line->total) : 0;
        }
        $cost = $this->movementValue('SaleReturn', $return->id);
        $lines = [
            [ChartOfAccounts::system('sales_returns'), $gross - $tax, 0],
            [ChartOfAccounts::system('sales_tax'), $tax, 0],
            $this->rounding(-$return->rounding),
            [$this->methodAccount($return->refund_method, $branch), 0, $return->total],
            [ChartOfAccounts::system('inventory'), $cost, 0],
            [ChartOfAccounts::system('cogs'), 0, $cost],
        ];

        return $this->post($return->branch_id, $return->created_at->toDateString(), 'sale-return', "Return {$return->number} on {$return->sale->number}", $return, $lines);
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

    /** Stock (after discounts) and advance tax in; owed to the supplier. */
    public function grn(Grn $grn): ?JournalEntry
    {
        return $this->post($grn->branch_id, ($grn->invoice_date ?? today())->toDateString(), 'grn', "Goods received {$grn->number}".($grn->supplier_invoice_no ? " (invoice {$grn->supplier_invoice_no})" : ''), $grn, $this->grnLines($grn));
    }

    public function grnReversal(Grn $grn): ?JournalEntry
    {
        return $this->post($grn->branch_id, today()->toDateString(), 'grn-reversal', "{$grn->number} reversed", $grn, self::swap($this->grnLines($grn)));
    }

    private function grnLines(Grn $grn): array
    {
        $charges = (int) $grn->other_charges;

        return [
            [ChartOfAccounts::system('inventory'), $grn->total - $charges, 0],
            [ChartOfAccounts::system('advance_tax'), $charges, 0],
            [ChartOfAccounts::system('payables'), 0, $grn->total],
        ];
    }

    /** Owed less by the credit; stock out at cost; the difference between credit and cost to its own account. */
    public function purchaseReturn(PurchaseReturn $return): ?JournalEntry
    {
        $cost = -$this->movementValue('PurchaseReturn', $return->id);
        $diff = $return->total - $cost;

        return $this->post($return->branch_id, $return->created_at->toDateString(), 'purchase-return', "Returned {$return->number} to the supplier", $return, [
            [ChartOfAccounts::system('payables'), $return->total, 0],
            [ChartOfAccounts::system('inventory'), 0, $cost],
            [ChartOfAccounts::system('purchase_return_diff'), max(-$diff, 0), max($diff, 0)],
        ]);
    }

    public function supplierPayment(SupplierPayment $p): ?JournalEntry
    {
        return $this->post($p->branch_id, $p->payment_date->toDateString(), 'supplier-payment', "Paid {$p->number}", $p, $this->supplierPaymentLines($p), $p->drawer_user_id);
    }

    public function supplierPaymentVoid(SupplierPayment $p): ?JournalEntry
    {
        return $this->post($p->branch_id, today()->toDateString(), 'supplier-payment-void', "{$p->number} voided", $p, self::swap($this->supplierPaymentLines($p)), $p->drawer_user_id);
    }

    private function supplierPaymentLines(SupplierPayment $p): array
    {
        $from = $p->account_id ? Account::findOrFail($p->account_id) : ChartOfAccounts::cashFor(Branch::findOrFail($p->branch_id));

        return [[ChartOfAccounts::system('payables'), $p->amount, 0], [$from, 0, $p->amount]];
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
        $other = ChartOfAccounts::system($a->reason === 'expired' ? 'expired_stock' : 'stock_loss');
        $label = $a->reason === 'expired' ? 'Expired stock written off' : ($a->reason === 'count' ? 'Shelf count differences' : "Stock adjustment ({$a->reason})");

        return $this->post($a->branch_id, $a->created_at->toDateString(), 'stock-adjustment', "{$label} #{$a->id}", $a, self::signed(ChartOfAccounts::system('inventory'), $other, $a->value));
    }

    /** Opening stock entered after the books started: stock against Opening balances. */
    public function stockImport(StockImport $import): ?JournalEntry
    {
        return $this->post($import->branch_id, ($import->posted_at ?? now())->toDateString(), 'stock-opening', "Opening stock “{$import->name}”", $import, $this->stockImportLines($import));
    }

    public function stockImportReversal(StockImport $import): ?JournalEntry
    {
        // The stock has just been taken back out: value the import by what went in.
        $lines = $this->stockImportLines($import, true);

        return $this->post($import->branch_id, today()->toDateString(), 'stock-opening-reversal', "Opening stock “{$import->name}” reversed", $import, self::swap($lines));
    }

    private function stockImportLines(StockImport $import, bool $inOnly = false): array
    {
        $value = (int) round((float) StockMovement::where('reference_type', 'StockImport')->where('reference_id', $import->id)
            ->when($inOnly, fn ($q) => $q->where('qty', '>', 0))->sum(DB::raw('qty * unit_cost')));

        return self::signed(ChartOfAccounts::system('inventory'), ChartOfAccounts::system('opening_balances'), $value);
    }

    // ── Cash ───────────────────────────────────────────────────────────────────────────

    /** A drawer's difference at closing: short = Cash over / short against the branch's cash; over = the other way. */
    public function cashClosing(CashClosing $c): ?JournalEntry
    {
        $cash = ChartOfAccounts::cashFor(Branch::findOrFail($c->branch_id));
        $c->loadMissing('cashier:id,name');

        return $this->post($c->branch_id, $c->date->toDateString(), 'cash-closing', "Cash closing difference — {$c->cashier?->name}", $c,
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
    private function post(int $branchId, string $date, string $type, string $memo, Model $source, array $lines, ?int $drawerUserId = null): ?JournalEntry
    {
        if (! JournalService::books($date)) {
            return null;
        }
        $merged = [];
        foreach (array_filter($lines) as [$account, $dr, $cr]) {
            foreach ([[(int) $dr, 'debit'], [(int) $cr, 'credit']] as [$amount, $side]) {
                if ($amount === 0) {
                    continue;
                }
                // A negative amount belongs on the other side.
                [$amount, $side] = $amount < 0 ? [-$amount, $side === 'debit' ? 'credit' : 'debit'] : [$amount, $side];
                $key = "{$account->id}:{$side}";
                $merged[$key] ??= ['account' => $account, 'debit' => 0, 'credit' => 0];
                $merged[$key][$side] += $amount;
            }
        }
        if (! $merged) {
            return null;
        }

        return $this->journal->post([
            'branch' => Branch::findOrFail($branchId), 'date' => $date, 'type' => $type, 'memo' => $memo,
            'source' => $source, 'drawer_user_id' => $drawerUserId,
        ], array_values($merged));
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
        return array_map(fn ($l) => $l ? [$l[0], $l[2], $l[1]] : null, $lines);
    }
}
