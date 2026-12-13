<?php

namespace App\Services;

use App\Exceptions\BusinessRuleException;
use App\Models\Account;
use App\Models\Branch;
use App\Models\ExpenseBill;
use App\Models\ExpensePayment;
use App\Models\ExpensePaymentBill;
use App\Models\JournalEntry;
use App\Models\Payee;
use App\Models\WithholdingDeduction;
use App\Models\WithholdingTax;
use App\Support\Activity;
use App\Support\ChartOfAccounts;
use App\Support\PaymentAccounts;
use App\Support\Sequence;
use Illuminate\Support\Facades\DB;

/**
 * Expenses recorded first, paid later. A bill posts Dr the expense / Cr Expenses payable at once; a
 * payment settles chosen bills (in part or whole), withholds each bill's tax (rate on the payment date
 * for the payee's entity type, filer or not) and pays the rest from cash / bank. `build()` makes the
 * payment's voucher without saving — the same lines are shown as a live preview and then posted.
 */
class ExpensePayables
{
    /** Expense accounts the app fills itself: not for bills typed by hand. */
    private const AUTOMATIC = ['cogs', 'stock_loss', 'expired_stock', 'purchase_return_diff', 'invoice_differences'];

    public function __construct(private readonly Bookkeeper $books, private readonly JournalService $journal) {}

    /** `{ payee_id, account_id, bill_date, amount, bill_no?, withholding_tax_id?, notes? }` */
    public function createBill(Branch $branch, array $data): ExpenseBill
    {
        $payee = Payee::findOrFail($data['payee_id']);
        if (! $payee->is_active) {
            throw new BusinessRuleException("{$payee->name} is inactive.");
        }
        $account = Account::findOrFail($data['account_id']);
        if ($account->type !== 'expense' || $account->is_group || ! $account->is_active || in_array($account->system_key, self::AUTOMATIC, true)) {
            throw new BusinessRuleException('Pick an active expense account (rent, electricity, salaries…).', ['account_id' => ['Not an expense account.']]);
        }
        $taxId = $data['withholding_tax_id'] ?? null;
        if ($taxId && ! WithholdingTax::whereKey($taxId)->where('is_active', true)->exists()) {
            throw new BusinessRuleException('That tax isn’t active.');
        }

        return DB::transaction(function () use ($branch, $data, $payee, $account, $taxId) {
            $bill = ExpenseBill::create([
                'branch_id' => $branch->id, 'payee_id' => $payee->id, 'account_id' => $account->id, 'number' => Sequence::document('EXP', $branch),
                'bill_no' => isset($data['bill_no']) ? trim($data['bill_no']) ?: null : null, 'bill_date' => $data['bill_date'], 'amount' => (int) $data['amount'],
                'withholding_tax_id' => $taxId, 'notes' => $data['notes'] ?? null, 'created_by' => auth()->id(),
            ]);
            // The tax is remembered for the account: its next bills start from it.
            if ((int) $account->withholding_tax_id !== (int) $taxId) {
                $account->update(['withholding_tax_id' => $taxId]);
            }
            $this->books->expenseBill($bill);
            Activity::log('expense.bill', "Expense {$bill->number}: {$account->name}, {$payee->name}, Rs ".number_format($bill->amount / 100, 2), $bill);

            return $bill;
        });
    }

    public function voidBill(ExpenseBill $bill, string $reason): ExpenseBill
    {
        return DB::transaction(function () use ($bill, $reason) {
            $bill = ExpenseBill::whereKey($bill->id)->lockForUpdate()->firstOrFail();
            if ($bill->voided_at) {
                throw new BusinessRuleException('This expense is already voided.');
            }
            if ($this->paidOn([$bill->id])[$bill->id] ?? 0) {
                throw new BusinessRuleException('Payments were made against it — void them first.');
            }
            $bill->update(['voided_at' => now(), 'voided_by' => auth()->id(), 'void_reason' => $reason]);
            $this->books->expenseBillVoid($bill);
            Activity::log('expense.bill-voided', "Voided expense {$bill->number}: {$reason}", $bill);

            return $bill;
        });
    }

    /** Paid so far on each bill (payments not voided): `[bill id => paisa]`. */
    public function paidOn(array $billIds): array
    {
        return ExpensePaymentBill::whereIn('expense_bill_id', $billIds)->whereHas('payment', fn ($q) => $q->whereNull('voided_at'))
            ->groupBy('expense_bill_id')->selectRaw('expense_bill_id, SUM(amount) as paid')->pluck('paid', 'expense_bill_id')->map(fn ($v) => (int) $v)->all();
    }

    /**
     * The payment's voucher as it would post, without saving:
     * `{ payee, settled, tax_withheld, amount, taxes: [{ withholding_tax_id, name, section, tax_code, filer, rate, base, computed, amount, reason }],
     *    lines: [{ account_id, account, memo, debit, credit }], bills: [ExpenseBill + amount] }`.
     * `$data`: `{ payee_id, payment_date, method, account_id?, bills: [{ id, amount }], taxes?: [{ withholding_tax_id, amount, reason? }] }`.
     */
    public function build(Branch $branch, array $data, bool $lock = false): array
    {
        $payee = Payee::findOrFail($data['payee_id']);
        $date = $data['payment_date'];
        $rows = collect($data['bills'] ?? [])->filter(fn ($r) => (int) $r['amount'] > 0)->values();
        if ($rows->isEmpty()) {
            throw new BusinessRuleException('Pick the expenses to pay.');
        }
        $query = ExpenseBill::with(['account', 'tax.account'])->whereIn('id', $rows->pluck('id'));
        $bills = ($lock ? $query->lockForUpdate() : $query)->get()->keyBy('id');
        $paid = $this->paidOn($bills->keys()->all());

        $picked = [];
        foreach ($rows as $r) {
            $bill = $bills->get($r['id']);
            if (! $bill || $bill->branch_id !== $branch->id || $bill->payee_id !== $payee->id || $bill->voided_at) {
                throw new BusinessRuleException('An expense isn’t this payee’s at this branch, or it was voided.');
            }
            $due = $bill->amount - ($paid[$bill->id] ?? 0);
            if ((int) $r['amount'] > $due) {
                throw new BusinessRuleException("{$bill->number}: pay up to Rs ".number_format($due / 100, 2).'.');
            }
            $picked[] = ['bill' => $bill, 'amount' => (int) $r['amount'], 'due' => $due];
        }
        $settled = array_sum(array_column($picked, 'amount'));

        // Tax: per tax, on what is paid of the bills that carry it.
        $over = collect($data['taxes'] ?? [])->keyBy('withholding_tax_id');
        $taxes = [];
        foreach (collect($picked)->filter(fn ($p) => $p['bill']->withholding_tax_id)->groupBy(fn ($p) => $p['bill']->withholding_tax_id) as $taxId => $group) {
            $tax = $group->first()['bill']->tax;
            $base = (int) $group->sum('amount');
            $rate = $tax->rateOn($date, $payee->entity_type);
            if (! $rate && ! $tax->rates()->exists()) {
                continue;
            }
            if (! $rate) {
                throw new BusinessRuleException("{$tax->name}: no rate on ".date('d-M-y', strtotime($date)).' for '
                    .($payee->entity_type ? SupplierPayables::ENTITY_LABELS[$payee->entity_type].' payees' : 'a payee without an entity type — set it on the payee').'.');
            }
            $pct = $payee->income_tax_filer ? $rate->filer_rate : $rate->non_filer_rate;
            $computed = (int) round($base * $pct / 100);
            $amount = $computed;
            $reason = null;
            if ($o = $over->get((int) $taxId)) {
                $amount = (int) $o['amount'];
                $reason = trim((string) ($o['reason'] ?? '')) ?: null;
                if ($amount < 0 || $amount > $base) {
                    throw new BusinessRuleException("{$tax->name}: between 0 and the amount it is worked out on.");
                }
            }
            $taxes[] = ['withholding_tax_id' => $tax->id, 'name' => $tax->name, 'tax' => $tax, 'section' => $rate->section, 'tax_code' => $rate->tax_code,
                'filer' => $payee->income_tax_filer, 'rate' => $pct, 'base' => $base, 'computed' => $computed, 'amount' => $amount, 'reason' => $amount !== $computed ? $reason : null];
        }
        $tax = array_sum(array_column($taxes, 'amount'));
        $cash = $settled - $tax;

        $from = ! empty($data['account_id']) && $data['method'] !== 'cash' ? Account::find($data['account_id']) : ($data['method'] === 'cash' ? ChartOfAccounts::cashFor($branch) : null);
        $payable = ChartOfAccounts::system('expenses_payable');
        $lines = [];
        foreach ($picked as $p) {
            $b = $p['bill'];
            $what = implode(' · ', array_filter([$b->notes, $b->bill_no ? "bill {$b->bill_no}" : null, $b->number]));
            $lines[] = ['account' => $payable, 'memo' => mb_substr("{$payee->name} — {$b->account->name}: {$what}", 0, 255), 'debit' => $p['amount'], 'credit' => 0];
        }
        foreach ($taxes as $t) {
            $lines[] = ['account' => $t['tax']->account, 'memo' => trim("{$t['name']} {$t['section']} {$t['rate']}%"), 'debit' => 0, 'credit' => $t['amount']];
        }
        if ($cash > 0) {
            $lines[] = ['account' => $from, 'memo' => $data['reference'] ?? null, 'debit' => 0, 'credit' => $cash];
        }

        return [
            'payee' => $payee, 'date' => $date, 'settled' => $settled, 'tax_withheld' => $tax, 'amount' => $cash, 'picked' => $picked,
            'taxes' => $taxes, 'lines' => $lines, 'from' => $from,
        ];
    }

    /** The preview as JSON. */
    public function preview(Branch $branch, array $data): array
    {
        $v = $this->build($branch, $data);

        return [
            'settled' => $v['settled'], 'tax_withheld' => $v['tax_withheld'], 'amount' => $v['amount'],
            'taxes' => array_map(fn ($t) => array_diff_key($t, ['tax' => 1]), $v['taxes']),
            'lines' => array_map(fn ($l) => ['account_id' => $l['account']?->id, 'account' => $l['account']?->label() ?? 'Pick the account it is paid from', 'memo' => $l['memo'],
                'debit' => $l['debit'], 'credit' => $l['credit']], $v['lines']),
        ];
    }

    /** `{ payee_id, payment_date, method, account_id?, drawer_user_id?, reference?, notes?, bills: [{ id, amount }], taxes? }` */
    public function pay(Branch $branch, array $data): ExpensePayment
    {
        return DB::transaction(function () use ($branch, $data) {
            $v = $this->build($branch, $data, true);
            foreach ($v['taxes'] as $t) {
                if ($t['amount'] !== $t['computed'] && ! $t['reason']) {
                    throw new BusinessRuleException("{$t['name']}: Rs ".number_format($t['amount'] / 100, 2).' instead of Rs '.number_format($t['computed'] / 100, 2).' — give the reason.', ['taxes' => ['Reason needed.']]);
                }
            }
            if ($v['amount'] < 0) {
                throw new BusinessRuleException('The tax comes to more than is being paid.');
            }
            $accountId = $v['amount'] > 0 ? PaymentAccounts::account($data['account_id'] ?? null, $data['method'], $v['date'], true) : null;
            $drawerId = $v['amount'] > 0 ? PaymentAccounts::drawer($data['drawer_user_id'] ?? null, $data['method'], $branch) : null;

            $payment = ExpensePayment::create([
                'branch_id' => $branch->id, 'payee_id' => $v['payee']->id, 'number' => Sequence::document('EPV', $branch), 'payment_date' => $v['date'],
                'settled' => $v['settled'], 'tax_withheld' => $v['tax_withheld'], 'amount' => $v['amount'], 'method' => $data['method'],
                'account_id' => $accountId, 'drawer_user_id' => $drawerId, 'reference' => $data['reference'] ?? null, 'notes' => $data['notes'] ?? null, 'created_by' => auth()->id(),
            ]);
            foreach ($v['picked'] as $p) {
                $payment->bills()->create(['expense_bill_id' => $p['bill']->id, 'amount' => $p['amount']]);
            }
            foreach ($v['taxes'] as $t) {
                if ($t['amount'] > 0) {
                    WithholdingDeduction::create([
                        'branch_id' => $branch->id, 'payee_id' => $v['payee']->id, 'withholding_tax_id' => $t['withholding_tax_id'], 'source_type' => 'ExpensePayment',
                        'source_id' => $payment->id, 'deduction_date' => $v['date'], 'filer' => $t['filer'], 'rate' => $t['rate'], 'section' => $t['section'],
                        'tax_code' => $t['tax_code'], 'base' => $t['base'], 'amount' => $t['amount'], 'reason' => $t['reason'],
                    ]);
                }
            }
            if (JournalService::books($v['date'])) {
                $this->journal->post([
                    'branch' => $branch, 'date' => $v['date'], 'type' => 'expense-payment', 'memo' => "Paid {$payment->number} — {$v['payee']->name}",
                    'payee' => $v['payee']->name, 'reference' => $payment->reference, 'source' => $payment, 'drawer_user_id' => $drawerId,
                ], array_map(fn ($l) => $l['account'] ? $l : [...$l, 'account' => Account::findOrFail($accountId)], $v['lines']));
            }
            Activity::log('expense.payment', "Paid {$v['payee']->name} {$payment->number}: Rs ".number_format($v['settled'] / 100, 2)
                .($v['tax_withheld'] ? ', tax withheld Rs '.number_format($v['tax_withheld'] / 100, 2) : ''), $payment);

            return $payment;
        });
    }

    public function voidPayment(ExpensePayment $payment, string $reason): ExpensePayment
    {
        return DB::transaction(function () use ($payment, $reason) {
            $payment = ExpensePayment::whereKey($payment->id)->lockForUpdate()->firstOrFail();
            if ($payment->voided_at) {
                throw new BusinessRuleException('This payment is already voided.');
            }
            $deductions = WithholdingDeduction::where('source_type', 'ExpensePayment')->where('source_id', $payment->id)->lockForUpdate()->get();
            if ($deductions->whereNotNull('withholding_deposit_id')->isNotEmpty()) {
                throw new BusinessRuleException('Tax withheld from it has been deposited with FBR — void that deposit first.');
            }
            WithholdingDeduction::whereIn('id', $deductions->pluck('id'))->update(['voided_at' => now()]);
            $payment->update(['voided_at' => now(), 'voided_by' => auth()->id(), 'void_reason' => $reason]);
            $entry = JournalEntry::where('source_type', 'ExpensePayment')->where('source_id', $payment->id)->where('type', 'expense-payment')->first();
            if ($entry) {
                $this->journal->reverse($entry, max(today()->toDateString(), $entry->entry_date->toDateString()), "{$payment->number} voided: {$reason}", false);
            }
            Activity::log('expense.payment-voided', "Voided {$payment->number}: {$reason}", $payment);

            return $payment;
        });
    }
}
