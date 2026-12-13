<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\JournalEntry;
use App\Models\WithholdingTax;
use App\Support\ChartOfAccounts;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Expenses recorded first, then paid together: the preview is the voucher that posts; tax withheld per bill. */
class ExpenseBillsTest extends TestCase
{
    private int $bank;

    private int $rentTax;

    protected function setUp(): void
    {
        parent::setUp();
        $this->putJson('/api/v1/accounts/settings', ['start_date' => today()->subMonths(2)->startOfMonth()->toDateString()], $this->admin())->assertOk();
        $this->bank = $this->postJson('/api/v1/accounts', ['code' => '1201', 'name' => 'HBL', 'kind' => 'bank', 'parent_id' => Account::where('code', '1200')->value('id')], $this->admin())->json('id');
        $this->rentTax = WithholdingTax::where('kind', 'income')->value('id');
        $this->postJson("/api/v1/withholding-taxes/{$this->rentTax}/rates", ['section' => '155', 'tax_code' => '64150001',
            'description' => 'Rent of property', 'filer_rate' => 10, 'non_filer_rate' => 20], $this->admin())->assertCreated();
    }

    private function br1(): array
    {
        return $this->admin($this->branches['BR1']);
    }

    private function balance(int $id): int
    {
        return collect($this->getJson('/api/v1/accounts', $this->admin())->json())->firstWhere('id', $id)['balance'];
    }

    public function test_record_then_pay_with_a_preview(): void
    {
        $landlord = $this->postJson('/api/v1/payees', ['name' => 'Landlord', 'ntn' => '111', 'entity_type' => 'sole_proprietor'], $this->admin())->assertCreated()->json('id');
        $kelectric = $this->postJson('/api/v1/payees', ['name' => 'K-Electric', 'entity_type' => 'company'], $this->admin())->assertCreated()->json('id');
        // One list of parties: a payee is a supplier kept out of goods lists; suppliers of goods are payees too.
        $vendor = $this->postJson('/api/v1/suppliers', ['name' => 'Muller & Phipps'], $this->admin())->json('id');
        $this->assertEqualsCanonicalizing(['Landlord', 'K-Electric', 'Muller & Phipps'], array_column($this->getJson('/api/v1/payees', $this->admin())->json(), 'name'));
        $this->assertSame(['Muller & Phipps'], array_column($this->getJson('/api/v1/suppliers?goods=1', $this->admin())->json('data'), 'name'));
        $this->assertNotNull($vendor);
        $rent = Account::where('code', '6100')->value('id');
        $power = Account::where('code', '6120')->value('id');

        $r1 = $this->postJson('/api/v1/expense-bills', ['payee_id' => $landlord, 'account_id' => $rent, 'bill_date' => today()->toDateString(), 'amount' => 15000000,
            'notes' => 'December rent'], $this->br1())->assertCreated()->json();
        $r2 = $this->postJson('/api/v1/expense-bills', ['payee_id' => $landlord, 'account_id' => $rent, 'bill_date' => today()->toDateString(), 'amount' => 5000000], $this->br1())->assertCreated()->json();
        $kb = $this->postJson('/api/v1/expense-bills', ['payee_id' => $kelectric, 'account_id' => $power, 'bill_date' => today()->toDateString(), 'amount' => 1840000, 'bill_no' => '1123'], $this->br1())
            ->assertCreated()->json();
        $this->postJson('/api/v1/expense-bills', ['payee_id' => $landlord, 'account_id' => Account::where('code', '5100')->value('id'), 'bill_date' => today()->toDateString(), 'amount' => 1], $this->br1())
            ->assertStatus(422); // cost of goods sold is the app's

        // Recorded: the expense is in the books, owed in Expenses payable.
        $payable = ChartOfAccounts::system('expenses_payable')->id;
        $this->assertSame(21840000, $this->balance($payable));
        $this->assertSame(15000000 + 5000000, $this->balance($rent));
        $this->assertCount(3, $this->getJson('/api/v1/expense-bills?status=open', $this->br1())->json('data'));

        // Preview: rent 1 in full + Rs 20,000 of rent 2; 10% (filer) withheld; the rest from HBL.
        $body = ['payee_id' => $landlord, 'payment_date' => today()->toDateString(), 'method' => 'bank', 'account_id' => $this->bank, 'reference' => 'CHQ 9',
            'bills' => [['id' => $r1['id'], 'amount' => 15000000], ['id' => $r2['id'], 'amount' => 2000000]]];
        // The accountant picks the rent rate (section 155) for both bills.
        $rateId = collect($this->getJson('/api/v1/withholding-rates', $this->admin())->json('rates'))->firstWhere('section', '155')['id'];
        $body['filer'] = true;
        $body['adjustments'] = [['type' => 'withholding', 'rate_id' => $rateId, 'mode' => 'percent', 'applies_to' => [(string) $r1['id'], (string) $r2['id']]]];
        $preview = $this->postJson('/api/v1/expense-payments/preview', $body, $this->br1())->assertOk()->json();
        $this->assertSame([17000000, 1700000, 15300000], [$preview['settled'], $preview['tax_withheld'], $preview['amount']]);
        $this->assertSame(['155', '64150001'], [$preview['adjustments'][0]['section'], $preview['adjustments'][0]['tax_code']]);
        $this->assertSame([[15000000, 0], [2000000, 0], [0, 1700000], [0, 15300000]], array_map(fn ($l) => [$l['debit'], $l['credit']], $preview['lines']));
        $this->assertStringContainsString('Landlord', $preview['lines'][0]['memo']);

        // Paying posts exactly that voucher.
        $this->postJson('/api/v1/expense-payments', [...$body, 'payee_id' => $kelectric], $this->br1())->assertStatus(422); // not that payee's bills
        $pay = $this->postJson('/api/v1/expense-payments', $body, $this->br1())->assertCreated()->json();
        $entry = JournalEntry::with('lines')->where('type', 'expense-payment')->latest('id')->first();
        $this->assertSame([[15000000, 0], [2000000, 0], [0, 1700000], [0, 15300000]], $entry->lines->map(fn ($l) => [(int) $l->debit, (int) $l->credit])->all());
        $this->assertSame(21840000 - 17000000, $this->balance($payable));
        $open = collect($this->getJson('/api/v1/expense-bills?status=open', $this->br1())->json('data'))->keyBy('id');
        $this->assertFalse($open->has($r1['id']));
        $this->assertSame(3000000, $open[$r2['id']]['due']);
        $this->assertSame('Landlord', $this->getJson('/api/v1/withholding/deductions', $this->admin())->json('rows.0.supplier.name'));

        // Can't over-pay; books agree; void puts the bills back.
        $this->postJson('/api/v1/expense-payments', [...$body, 'bills' => [['id' => $r1['id'], 'amount' => 1]]], $this->br1())->assertStatus(422);
        $check = collect($this->getJson('/api/v1/accounts/books-check', $this->admin())->json('rows'))->keyBy('key');
        $this->assertSame(0, $check['expenses_payable']['difference']);
        $this->postJson("/api/v1/expense-bills/{$r1['id']}/void", ['reason' => 'x x x'], $this->br1())->assertStatus(422); // paid
        $this->postJson("/api/v1/expense-payments/{$pay['id']}/void", ['reason' => 'Wrong cheque'], $this->br1())->assertOk();
        $this->assertSame(21840000, $this->balance($payable));
        $this->assertCount(3, $this->getJson('/api/v1/expense-bills?status=open', $this->br1())->json('data'));
        $this->postJson("/api/v1/expense-bills/{$kb['id']}/void", ['reason' => 'Duplicate'], $this->br1())->assertOk();
        $this->assertSame(20000000, $this->balance($payable));

        // A store keeper can't record or pay.
        $keeper = $this->makeUser(['store-keeper'], ['BR1']);
        $this->postJson('/api/v1/expense-payments', $body, $this->bearer($keeper['token'], $this->branches['BR1']))->assertForbidden();
    }

    public function test_advance_tax_on_a_bill_and_capital_work(): void
    {
        $contractor = $this->postJson('/api/v1/payees', ['name' => 'Builder'], $this->admin())->json('id');
        $cwip = $this->postJson('/api/v1/accounts', ['code' => '1790', 'name' => 'Capital work in progress', 'parent_id' => Account::where('code', '1700')->value('id')], $this->admin())
            ->assertCreated()->json('id');
        $bill = $this->postJson('/api/v1/expense-bills', ['payee_id' => $contractor, 'account_id' => $cwip, 'bill_date' => today()->toDateString(), 'amount' => 30000000,
            'advance_tax' => 300000, 'notes' => 'Civil work — shop front'], $this->br1())->assertCreated()->json();
        $this->assertSame([30300000, 30300000], [$bill['total'], $bill['due']]);
        $this->assertSame(30000000, $this->balance($cwip));
        $this->assertSame(30300000, $this->balance(ChartOfAccounts::system('expenses_payable')->id));
        $this->assertSame(300000, $this->balance(ChartOfAccounts::system('advance_tax')->id));
        // Money accounts can't be billed.
        $this->postJson('/api/v1/expense-bills', ['payee_id' => $contractor, 'account_id' => $this->bank, 'bill_date' => today()->toDateString(), 'amount' => 1], $this->br1())->assertStatus(422);
        // Paid with a discount: the bill is settled in full.
        $this->postJson('/api/v1/expense-payments', ['payee_id' => $contractor, 'payment_date' => today()->toDateString(), 'method' => 'bank', 'account_id' => $this->bank,
            'bills' => [['id' => $bill['id'], 'amount' => 30300000]], 'adjustments' => [['type' => 'discount', 'mode' => 'amount', 'amount' => 300000]]], $this->br1())
            ->assertCreated()->assertJsonPath('amount', 30000000);
        $this->assertSame(0, $this->balance(ChartOfAccounts::system('expenses_payable')->id));
    }

    public function test_a_party_with_its_own_ledger_is_owed_there(): void
    {
        $this->putJson('/api/v1/accounts/settings', ['start_date' => today()->subMonth()->startOfMonth()->toDateString()], $this->admin())->assertOk();
        $liab = Account::where('code', '2000')->value('id');
        $ledger = $this->postJson('/api/v1/accounts', ['code' => '2361', 'name' => 'Landlord payable', 'parent_id' => $liab], $this->admin())->assertCreated()->json('id');
        // Not another control account, and not an expense.
        $this->postJson('/api/v1/payees', ['name' => 'Bad', 'payable_account_id' => Account::where('system_key', 'payables')->value('id')], $this->admin())->assertStatus(422);
        $payee = $this->postJson('/api/v1/payees', ['name' => 'Landlord', 'payable_account_id' => $ledger], $this->admin())->assertCreated()->assertJsonPath('payable_account.id', $ledger)->json('id');
        $bill = $this->postJson('/api/v1/expense-bills', ['payee_id' => $payee, 'account_id' => Account::where('code', '6100')->value('id'), 'bill_date' => today()->toDateString(), 'amount' => 5000000],
            $this->br1())->assertCreated()->assertJsonPath('owed_in.id', $ledger)->json('id');
        $bal = fn () => (int) DB::table('journal_lines')->where('account_id', $ledger)->sum(DB::raw('CAST(credit AS SIGNED) - CAST(debit AS SIGNED)'));
        $this->assertSame(5000000, $bal());
        $this->postJson('/api/v1/expense-payments', ['payee_id' => $payee, 'payment_date' => today()->toDateString(), 'method' => 'cash', 'bills' => [['id' => $bill, 'amount' => 5000000]]], $this->br1())->assertCreated();
        $this->assertSame(0, $bal());
        // Its ledger can't be deactivated while the party uses it; an expense-only party can't be ordered goods from.
        $this->putJson("/api/v1/accounts/{$ledger}", ['is_active' => false], $this->admin())->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'Landlord'));
        $this->postJson('/api/v1/purchase-orders', ['supplier_id' => $payee], $this->br1())->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'expenses only'));
        $this->postJson('/api/v1/grns', ['supplier_id' => $payee], $this->br1())->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'expenses only'));
        // Expenses payable untouched; the books check still agrees.
        $check = collect($this->getJson('/api/v1/accounts/books-check', $this->admin())->json('rows'))->firstWhere('key', 'expenses_payable');
        $this->assertSame([0, 0], [$check['books'], $check['difference']]);
    }
}
