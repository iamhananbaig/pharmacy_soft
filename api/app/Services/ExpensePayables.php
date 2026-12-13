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
        // An expense, or an asset for capital work (civil work, fit-out…) — not money, and not one the app keeps.
        $capital = $account->type === 'asset' && ! in_array($account->kind, ['cash', 'bank', 'wallet'], true) && ! $account->system_key;
        if (! ($account->type === 'expense' || $capital) || $account->is_group || ! $account->is_active || in_array($account->system_key, self::AUTOMATIC, true)) {
            throw new BusinessRuleException('Pick an active expense account (rent, electricity, salaries…) or an asset account for capital work.', ['account_id' => ['Not usable here.']]);
        }
        $taxId = $data['withholding_tax_id'] ?? null;
        if ($taxId && ! WithholdingTax::whereKey($taxId)->where('is_active', true)->exists()) {
            throw new BusinessRuleException('That tax isn’t active.');
        }

        return DB::transaction(function () use ($branch, $data, $payee, $account, $taxId) {
            $bill = ExpenseBill::create([
                'branch_id' => $branch->id, 'payee_id' => $payee->id, 'account_id' => $account->id, 'number' => Sequence::document('EXP', $branch),
                'bill_no' => isset($data['bill_no']) ? trim($data['bill_no']) ?: null : null, 'bill_date' => $data['bill_date'], 'amount' => (int) $data['amount'], 'advance_tax' => (int) ($data['advance_tax'] ?? 0),
                'withholding_tax_id' => $taxId, 'notes' => $data['notes'] ?? null, 'created_by' => auth()->id(),
            ]);
            // The tax is remembered for the account: its next bills start from it.
            if ((int) $account->withholding_tax_id !== (int) $taxId) {
                $account->update(['withholding_tax_id' => $taxId]);
            }
            $this->books->expenseBill($bill);
            Activity::log('expense.bill', "Expense {$bill->number}: {$account->name}, {$payee->name}, Rs ".number_format($bill->amount / 100, 2)
                .($bill->advance_tax ? ' + advance tax Rs '.number_format($bill->advance_tax / 100, 2) : ''), $bill);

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
     * The payment's voucher as it would post, without saving. `$data`: `{ payee_id, payment_date, method, account_id?,
     * bills: [{ id, amount }], adjustments?: [PaymentAdjustments rows] }`.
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
        $items = [];
        foreach ($rows as $r) {
            $bill = $bills->get($r['id']);
            if (! $bill || $bill->branch_id !== $branch->id || $bill->payee_id !== $payee->id || $bill->voided_at) {
                throw new BusinessRuleException('An expense isn’t this payee’s at this branch, or it was voided.');
            }
            $due = $bill->amount + $bill->advance_tax - ($paid[$bill->id] ?? 0);
            if ((int) $r['amount'] > $due) {
                throw new BusinessRuleException("{$bill->number}: pay up to Rs ".number_format($due / 100, 2).'.');
            }
            $picked[] = ['bill' => $bill, 'amount' => (int) $r['amount'], 'due' => $due];
            $items[(string) $bill->id] = ['label' => $bill->bill_no ? "bill {$bill->bill_no}" : $bill->number, 'paid' => (int) $r['amount'], 'sales_tax' => 0];
        }
        $settled = array_sum(array_column($picked, 'amount'));
        $adj = PaymentAdjustments::build($items, $data['adjustments'] ?? [], [
            'entity_type' => $payee->entity_type, 'income_tax_filer' => $payee->income_tax_filer, 'sales_tax_filer' => $payee->income_tax_filer,
        ], $date);
        $cash = $settled - $adj['reduce'] + $adj['add'];

        $from = ! empty($data['account_id']) && $data['method'] !== 'cash' ? Account::find($data['account_id']) : ($data['method'] === 'cash' ? ChartOfAccounts::cashFor($branch) : null);
        $payable = ChartOfAccounts::system('expenses_payable');
        $lines = [];
        foreach ($picked as $p) {
            $b = $p['bill'];
            $what = implode(' · ', array_filter([$b->notes, $b->bill_no ? "bill {$b->bill_no}" : null, $b->number]));
            $lines[] = ['account' => $payable, 'memo' => mb_substr("{$payee->name} — {$b->account->name}: {$what}", 0, 255), 'debit' => $p['amount'], 'credit' => 0];
        }
        array_push($lines, ...$adj['lines']);
        if ($cash > 0) {
            $lines[] = ['account' => $from, 'memo' => $data['reference'] ?? null, 'debit' => 0, 'credit' => $cash];
        }

        return ['payee' => $payee, 'date' => $date, 'settled' => $settled, 'tax_withheld' => $adj['withheld'], 'adjustments' => $adj, 'amount' => $cash, 'picked' => $picked,
            'lines' => $lines, 'from' => $from];
    }

    /** The preview as JSON. */
    public function preview(Branch $branch, array $data): array
    {
        $v = $this->build($branch, $data);

        return [
            'settled' => $v['settled'], 'tax_withheld' => $v['tax_withheld'], 'reduce' => $v['adjustments']['reduce'], 'add' => $v['adjustments']['add'], 'amount' => $v['amount'],
            'adjustments' => PaymentAdjustments::record($v['adjustments']['rows']),
            'lines' => SupplierPayables::linesJson($v['lines']),
        ];
    }

    /** `{ payee_id, payment_date, method, account_id?, drawer_user_id?, reference?, notes?, bills: [{ id, amount }], taxes? }` */
    public function pay(Branch $branch, array $data): ExpensePayment
    {
        return DB::transaction(function () use ($branch, $data) {
            $v = $this->build($branch, $data, true);
            if ($v['amount'] < 0) {
                throw new BusinessRuleException('The adjustments come to more than is being paid.');
            }
            $accountId = $v['amount'] > 0 ? PaymentAccounts::account($data['account_id'] ?? null, $data['method'], $v['date'], true) : null;
            $drawerId = $v['amount'] > 0 ? PaymentAccounts::drawer($data['drawer_user_id'] ?? null, $data['method'], $branch) : null;

            $payment = ExpensePayment::create([
                'branch_id' => $branch->id, 'payee_id' => $v['payee']->id, 'number' => Sequence::document('EPV', $branch), 'payment_date' => $v['date'],
                'settled' => $v['settled'], 'tax_withheld' => $v['tax_withheld'], 'adjustments' => PaymentAdjustments::record($v['adjustments']['rows']),
                'amount' => $v['amount'], 'method' => $data['method'],
                'account_id' => $accountId, 'drawer_user_id' => $drawerId, 'reference' => $data['reference'] ?? null, 'notes' => $data['notes'] ?? null, 'created_by' => auth()->id(),
            ]);
            foreach ($v['picked'] as $p) {
                $payment->bills()->create(['expense_bill_id' => $p['bill']->id, 'amount' => $p['amount']]);
            }
            foreach ($v['adjustments']['deductions'] as $d) {
                WithholdingDeduction::create([...$d, 'branch_id' => $branch->id, 'payee_id' => $v['payee']->id, 'source_type' => 'ExpensePayment',
                    'source_id' => $payment->id, 'deduction_date' => $v['date']]);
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
