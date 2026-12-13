<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\JournalEntry;
use App\Support\ChartOfAccounts;
use Tests\TestCase;

/** Chart of accounts, manual entries (expense, transfer, owner, journal, opening), reversal, ledger, trial balance. */
class AccountsTest extends TestCase
{
    private function acct(string $code): int
    {
        return Account::where('code', $code)->value('id');
    }

    private function cash(string $branch): int
    {
        return ChartOfAccounts::cashFor($this->branches[$branch])->id;
    }

    private function cashCode(string $branch): string
    {
        return ChartOfAccounts::cashFor($this->branches[$branch])->code;
    }

    private function start(string $date = '2026-07-01'): void
    {
        $this->putJson('/api/v1/accounts/settings', ['start_date' => $date], $this->admin())->assertOk()->assertJsonPath('start_date', $date);
    }

    private function entry(array $body, ?array $headers = null)
    {
        return $this->postJson('/api/v1/journal', ['branch_id' => $this->branches['BR1']->id, 'entry_date' => today()->toDateString(), ...$body], $headers ?? $this->admin());
    }

    public function test_only_accounts_permissions_open_the_books_and_branch_managers_see_nothing(): void
    {
        $cashier = $this->makeUser(['cashier'], ['BR1']);
        $manager = $this->makeUser(['branch-manager'], ['BR1']);
        $accountant = $this->makeUser(['accountant']);
        $this->getJson('/api/v1/accounts', $this->bearer($cashier['token']))->assertForbidden();
        $this->getJson('/api/v1/journal', $this->bearer($manager['token']))->assertForbidden();
        $this->getJson('/api/v1/accounts/trial-balance', $this->bearer($manager['token']))->assertForbidden();

        $chart = $this->getJson('/api/v1/accounts', $this->bearer($accountant['token']))->assertOk()->json();
        $this->assertContains('Inventory', array_column($chart, 'name'));
        $this->assertSame(['receivables', 'payables', 'inventory', 'sales', 'cogs', 'capital', 'drawings'], array_values(array_intersect(
            ['receivables', 'payables', 'inventory', 'sales', 'cogs', 'capital', 'drawings'], array_column($chart, 'system_key'))));
        // Each branch has its own cash account under Cash in hand.
        $cash = collect($chart)->where('kind', 'cash')->pluck('branch.code')->sort()->values()->all();
        $this->assertSame(['BR1', 'BR2', 'BR3'], $cash);
    }

    public function test_nothing_posts_before_the_books_start(): void
    {
        $this->entry(['type' => 'capital', 'account_id' => $this->cash('BR1'), 'amount' => 100000])
            ->assertStatus(422)->assertJsonPath('message', 'Set the date the books start first (Accounts → Settings).');
        $this->start(today()->toDateString());
        $this->entry(['type' => 'capital', 'account_id' => $this->cash('BR1'), 'amount' => 100000, 'entry_date' => today()->subDay()->toDateString()])->assertStatus(422);
        $this->entry(['type' => 'capital', 'account_id' => $this->cash('BR1'), 'amount' => 100000, 'entry_date' => today()->addDay()->toDateString()])
            ->assertStatus(422)->assertJsonPath('message', 'The date can’t be in the future.');
        $this->entry(['type' => 'capital', 'account_id' => $this->cash('BR1'), 'amount' => 100000])->assertCreated();
        // Entries exist from today: the start can move earlier, not later.
        $this->putJson('/api/v1/accounts/settings', ['start_date' => today()->addDay()->toDateString()], $this->admin())->assertStatus(422);
    }

    public function test_salaries_booked_as_owed_then_paid_with_a_payment_voucher(): void
    {
        $this->start();
        $bank = $this->postJson('/api/v1/accounts', ['code' => '1201', 'name' => 'Meezan Bank', 'parent_id' => $this->acct('1200'), 'kind' => 'bank'], $this->admin())->json('id');
        $this->entry(['type' => 'capital', 'account_id' => $bank, 'amount' => 50000000])->assertCreated();
        $owed = $this->postJson('/api/v1/accounts', ['code' => '2400', 'name' => 'Salaries payable', 'parent_id' => $this->acct('2000')], $this->admin())
            ->assertCreated()->assertJsonPath('type', 'liability')->json('id');
        $this->entry(['type' => 'journal', 'memo' => 'November salaries', 'lines' => [
            ['account_id' => $this->acct('6110'), 'debit' => 15000000, 'credit' => 0], ['account_id' => $owed, 'debit' => 0, 'credit' => 15000000],
        ]])->assertCreated();

        // Paid in two parts from the bank; what's left shows on the account.
        $this->entry(['type' => 'expense', 'account_id' => $owed, 'paid_from_id' => $bank, 'amount' => 10000000, 'reference' => 'CHQ 55'])->assertCreated();
        $this->entry(['type' => 'expense', 'account_id' => $owed, 'paid_from_id' => $bank, 'amount' => 3000000])->assertCreated();
        $balance = collect($this->getJson('/api/v1/accounts', $this->admin())->json())->firstWhere('id', $owed)['balance'];
        $this->assertSame(2000000, $balance);

        // What the app keeps itself (supplier payables, taxes) can't be paid this way.
        $this->entry(['type' => 'expense', 'account_id' => $this->acct('2100'), 'paid_from_id' => $bank, 'amount' => 1])->assertStatus(422);
        $this->entry(['type' => 'expense', 'account_id' => $this->acct('2300'), 'paid_from_id' => $bank, 'amount' => 1])->assertStatus(422);
    }

    public function test_expense_transfer_owner_and_trial_balance(): void
    {
        $this->start();
        $bank = $this->postJson('/api/v1/accounts', ['code' => '1201', 'name' => 'Meezan Bank', 'parent_id' => $this->acct('1200'), 'kind' => 'bank', 'account_number' => '0101-55'], $this->admin())
            ->assertCreated()->assertJsonPath('type', 'asset')->json('id');

        $this->entry(['type' => 'capital', 'account_id' => $bank, 'amount' => 50000000])->assertCreated()
            ->assertJsonPath('memo', 'Capital put in by the owner');
        $this->entry(['type' => 'transfer', 'from_id' => $bank, 'to_id' => $this->cash('BR1'), 'amount' => 2000000, 'reference' => 'CHQ 1122'])->assertCreated();
        $rent = $this->entry(['type' => 'expense', 'account_id' => $this->acct('6100'), 'paid_from_id' => $this->cash('BR1'), 'amount' => 1500000, 'payee' => 'Landlord'])
            ->assertCreated()->assertJsonPath('memo', 'Rent')->assertJsonPath('lines.0.debit', 1500000)->json();
        $this->assertSame($this->acct('6100'), $rent['lines'][0]['account']['id']);
        $this->entry(['type' => 'drawings', 'account_id' => $this->cash('BR1'), 'amount' => 300000])->assertCreated();

        // An expense must be an expense, paid from money.
        $this->entry(['type' => 'expense', 'account_id' => $this->acct('1500'), 'paid_from_id' => $bank, 'amount' => 1])->assertStatus(422);
        $this->entry(['type' => 'expense', 'account_id' => $this->acct('6100'), 'paid_from_id' => $this->acct('6110'), 'amount' => 1])->assertStatus(422);

        $tb = $this->getJson('/api/v1/accounts/trial-balance', $this->admin())->assertOk()->json();
        $this->assertSame($tb['total_debit'], $tb['total_credit']);
        $rows = collect($tb['rows'])->keyBy('account.code');
        $this->assertSame(48000000, $rows['1201']['debit']);        // 500,000 − 20,000
        $this->assertSame(200000, $rows[$this->cashCode('BR1')]['debit']);          // 20,000 − 15,000 − 3,000
        $this->assertSame(50000000, $rows['3100']['credit']);
        $this->assertSame(300000, $rows['3200']['debit']);
        $this->assertSame(1500000, $rows['6100']['debit']);

        // The chart rolls balances up into groups; per branch, BR2 has nothing.
        $chart = collect($this->getJson('/api/v1/accounts', $this->admin())->json())->keyBy('code');
        $this->assertSame(48200000, $chart['1000']['balance']);
        $this->assertSame(1500000, $chart['6000']['balance']);
        $br2 = collect($this->getJson('/api/v1/accounts?branch_id='.$this->branches['BR2']->id, $this->admin())->json())->keyBy('code');
        $this->assertSame(0, $br2['1000']['balance']);

        // BR1 cash statement with the running balance.
        $ledger = $this->getJson("/api/v1/accounts/{$this->cash('BR1')}/ledger?from=2026-07-01&to=".today()->toDateString(), $this->admin())->assertOk()->json();
        $this->assertSame([2000000, 500000, 200000], array_column($ledger['lines'], 'balance'));
        $this->assertSame(200000, $ledger['closing']);
    }

    public function test_journal_vouchers_balance_and_respect_control_accounts(): void
    {
        $this->start();
        $lines = fn (int $dr, int $cr) => [['account_id' => $this->acct('6900'), 'debit' => $dr], ['account_id' => $this->cash('BR1'), 'credit' => $cr]];
        $this->entry(['type' => 'journal', 'memo' => 'Test', 'lines' => $lines(1000, 900)])->assertStatus(422)->assertJsonPath('message', 'Debits (10.00) and credits (9.00) must be equal.');
        $this->entry(['type' => 'journal', 'lines' => $lines(1000, 1000)])->assertStatus(422)->assertJsonPath('errors.memo.0', 'Describe the entry.');
        $this->entry(['type' => 'journal', 'memo' => 'Group', 'lines' => [['account_id' => $this->acct('6000'), 'debit' => 5], ['account_id' => $this->cash('BR1'), 'credit' => 5]]])->assertStatus(422);
        $this->entry(['type' => 'journal', 'memo' => 'Both sides', 'lines' => [['account_id' => $this->acct('6900'), 'debit' => 5, 'credit' => 5], ['account_id' => $this->cash('BR1'), 'credit' => 0, 'debit' => 0]]])->assertStatus(422);
        // Inventory / receivables / payables follow the stock and party records: hands off, except the opening entry.
        $this->entry(['type' => 'journal', 'memo' => 'Stock', 'lines' => [['account_id' => $this->acct('1500'), 'debit' => 5], ['account_id' => $this->cash('BR1'), 'credit' => 5]]])->assertStatus(422);
        $this->entry(['type' => 'opening', 'lines' => [
            ['account_id' => $this->acct('1500'), 'debit' => 900000],
            ['account_id' => $this->acct('1400'), 'debit' => 50000],
            ['account_id' => $this->cash('BR1'), 'debit' => 25000],
            ['account_id' => $this->acct('2100'), 'credit' => 400000],
            ['account_id' => $this->acct('3300'), 'credit' => 575000],
        ]])->assertCreated()->assertJsonPath('memo', 'Opening balances')->assertJsonPath('total', 975000);

        // A cash account books to its own branch, whatever branch the voucher is for.
        $this->entry(['type' => 'journal', 'memo' => 'BR2 pays for BR1', 'branch_id' => $this->branches['BR1']->id, 'lines' => [
            ['account_id' => $this->acct('6120'), 'debit' => 7000], ['account_id' => $this->cash('BR2'), 'credit' => 7000],
        ]])->assertCreated()->assertJsonPath('lines.1.branch_id', $this->branches['BR2']->id)->assertJsonPath('lines.0.branch_id', $this->branches['BR1']->id);

        $reference = $this->getJson('/api/v1/accounts/opening-reference?branch_id='.$this->branches['BR1']->id, $this->admin())->assertOk();
        $this->assertSame([0, 0, 0], [$reference->json('stock_value'), $reference->json('receivables'), $reference->json('payables')]);
        $this->assertSame('Inventory', $reference->json('accounts.inventory.name'));
    }

    public function test_reversal_and_branch_access(): void
    {
        $this->start();
        $entry = $this->entry(['type' => 'expense', 'account_id' => $this->acct('6190'), 'paid_from_id' => $this->cash('BR1'), 'amount' => 25000])->json();
        $reversal = $this->postJson("/api/v1/journal/{$entry['id']}/reverse", ['reason' => 'Wrong branch'], $this->admin())
            ->assertCreated()->assertJsonPath('type', 'reversal')->assertJsonPath('lines.0.credit', 25000)->json();
        $this->postJson("/api/v1/journal/{$entry['id']}/reverse", ['reason' => 'Again'], $this->admin())->assertStatus(422);
        $this->postJson("/api/v1/journal/{$reversal['id']}/reverse", ['reason' => 'Undo'], $this->admin())->assertStatus(422);
        $this->getJson("/api/v1/journal/{$entry['id']}", $this->admin())->assertOk()->assertJsonPath('reversed_by.number', $reversal['number']);
        $tb = $this->getJson('/api/v1/accounts/trial-balance', $this->admin())->json();
        $this->assertSame([], $tb['rows']);

        // Somebody with accounts permissions but only BR1: can't post for BR2 or read it.
        $role = $this->postJson('/api/v1/roles', ['name' => 'br1-books', 'permissions' => ['accounts:view', 'accounts:post']], $this->admin())->assertCreated()->json('name');
        $user = $this->makeUser([$role], ['BR1']);
        $this->entry(['type' => 'capital', 'account_id' => $this->cash('BR2'), 'amount' => 100, 'branch_id' => $this->branches['BR2']->id], $this->bearer($user['token']))->assertForbidden();
        $this->getJson('/api/v1/journal?branch_id='.$this->branches['BR2']->id, $this->bearer($user['token']))->assertForbidden();
        $this->getJson('/api/v1/journal', $this->bearer($user['token']))->assertOk()->assertJsonPath('total', 2);
        // …and can't touch the chart or settings.
        $this->putJson('/api/v1/accounts/settings', ['start_date' => '2026-01-01'], $this->bearer($user['token']))->assertForbidden();
    }

    public function test_chart_rules(): void
    {
        $this->start();
        $this->putJson("/api/v1/accounts/{$this->acct('1500')}", ['is_active' => false], $this->admin())->assertStatus(422);
        $this->putJson("/api/v1/accounts/{$this->cash('BR1')}", ['parent_id' => $this->acct('1200')], $this->admin())->assertStatus(422);
        // Entries only ever sit at the bottom of the tree: nothing goes under an account that takes entries,
        // an account can't become a group, and a group can't take entries (JournalService).
        $this->postJson('/api/v1/accounts', ['code' => '6101', 'name' => 'Shop rent', 'parent_id' => $this->acct('6100')], $this->admin())
            ->assertStatus(422)->assertJsonPath('message', '6100 Rent is not a group — put the new account inside a group.');
        $this->putJson("/api/v1/accounts/{$this->acct('6100')}", ['is_group' => true], $this->admin())->assertOk()->assertJsonPath('is_group', false);
        $this->putJson("/api/v1/accounts/{$this->acct('6100')}", ['parent_id' => $this->acct('6110')], $this->admin())->assertStatus(422);
        $this->postJson('/api/v1/accounts', ['code' => '6100', 'name' => 'Dup', 'parent_id' => $this->acct('6000')], $this->admin())->assertStatus(422);
        $this->postJson('/api/v1/accounts', ['code' => '6050', 'name' => 'Wallet?', 'parent_id' => $this->acct('6000'), 'kind' => 'wallet'], $this->admin())->assertStatus(422);

        // An account with a balance stays active until it's emptied.
        $this->entry(['type' => 'expense', 'account_id' => $this->acct('6170'), 'paid_from_id' => $this->cash('BR1'), 'amount' => 900])->assertCreated();
        $this->putJson("/api/v1/accounts/{$this->acct('6170')}", ['is_active' => false], $this->admin())->assertStatus(422);
        $this->putJson("/api/v1/accounts/{$this->acct('6180')}", ['is_active' => false, 'name' => 'Transport'], $this->admin())->assertOk()->assertJsonPath('is_active', false);
        $this->entry(['type' => 'expense', 'account_id' => $this->acct('6180'), 'paid_from_id' => $this->cash('BR1'), 'amount' => 900])->assertStatus(422);

        // Till methods post to asset accounts that aren't cash or system ones.
        $this->putJson('/api/v1/accounts/settings', ['method_accounts' => ['card' => $this->acct('1300'), 'jazzcash' => $this->acct('1251')]], $this->admin())
            ->assertOk()->assertJsonPath('method_accounts.card', $this->acct('1300'));
        $this->putJson('/api/v1/accounts/settings', ['method_accounts' => ['card' => $this->acct('1400')]], $this->admin())->assertStatus(422);
        $this->putJson('/api/v1/accounts/settings', ['method_accounts' => ['card' => $this->cash('BR1')]], $this->admin())->assertStatus(422);
        $this->putJson("/api/v1/accounts/{$this->acct('1251')}", ['is_active' => false], $this->admin())->assertStatus(422);
        $this->assertSame(0, JournalEntry::where('type', 'reversal')->count());
    }
}
