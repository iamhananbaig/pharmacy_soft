<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Support\AccountsConfig;
use App\Support\ChartOfAccounts;
use Tests\TestCase;

/** Profit & loss, balance sheet (with this and earlier years' profit), cash & bank, and closing months. */
class AccountsReportsTest extends TestCase
{
    private function acct(string $code): int
    {
        return Account::where('code', $code)->value('id');
    }

    private function cash(): int
    {
        return ChartOfAccounts::cashFor($this->branches['BR1'])->id;
    }

    private function entry(array $body)
    {
        return $this->postJson('/api/v1/journal', ['branch_id' => $this->branches['BR1']->id, ...$body], $this->admin());
    }

    public function test_statements_add_up_across_the_financial_year(): void
    {
        $yearStart = AccountsConfig::yearStart(today()->toDateString());
        $lastYear = date('Y-m-d', strtotime("{$yearStart} -20 days"));
        $this->putJson('/api/v1/accounts/settings', ['start_date' => date('Y-m-d', strtotime("{$yearStart} -1 month"))], $this->admin())->assertOk();

        // Last year: Rs 100 of other income. This year: capital 1,000, other income 500, rent 200.
        $this->entry(['type' => 'journal', 'entry_date' => $lastYear, 'memo' => 'Scrap sold', 'lines' => [['account_id' => $this->cash(), 'debit' => 10000], ['account_id' => $this->acct('4900'), 'credit' => 10000]]])->assertCreated();
        $today = today()->toDateString();
        $this->entry(['type' => 'capital', 'entry_date' => $today, 'account_id' => $this->cash(), 'amount' => 100000])->assertCreated();
        $this->entry(['type' => 'journal', 'entry_date' => $today, 'memo' => 'Commission', 'lines' => [['account_id' => $this->cash(), 'debit' => 50000], ['account_id' => $this->acct('4900'), 'credit' => 50000]]])->assertCreated();
        $this->entry(['type' => 'expense', 'entry_date' => $today, 'account_id' => $this->acct('6100'), 'paid_from_id' => $this->cash(), 'amount' => 20000])->assertCreated();

        $pl = $this->getJson("/api/v1/accounts/profit-loss?from={$yearStart}&to={$today}&by=month", $this->admin())->assertOk();
        $this->assertSame([50000, 0, 20000], array_column($pl->json('sections'), 'total'));
        $this->assertSame([50000, 30000], [$pl->json('gross_profit'), $pl->json('net_profit')]);
        $this->assertSame(substr($yearStart, 0, 7), $pl->json('months.0'));
        $this->assertSame(30000, array_sum($pl->json('net_months')));
        $rows = collect($pl->json('sections.2.rows'))->keyBy('account.code');
        $this->assertSame([20000, 20000, 1], [$rows['6000']['amount'], $rows['6100']['amount'], $rows['6100']['depth']]);

        $bs = $this->getJson("/api/v1/accounts/balance-sheet?to={$today}", $this->admin())->assertOk();
        $this->assertTrue($bs->json('balanced'));
        $this->assertSame([30000, 10000], [$bs->json('profit_this_year'), $bs->json('profit_earlier')]);
        $this->assertSame([140000, 0, 140000], array_column($bs->json('sections'), 'total')); // 100 + 1,000 + 500 − 200 cash; capital 1,000 + profits 400

        $book = $this->getJson("/api/v1/accounts/cash-book?from={$yearStart}&to={$today}", $this->admin())->assertOk();
        $cash = collect($book->json('rows'))->firstWhere('account.id', $this->cash());
        $this->assertSame([10000, 150000, 20000, 140000], [$cash['opening'], $cash['in'], $cash['out'], $cash['closing']]);
    }

    public function test_closed_months_take_no_entries(): void
    {
        $this->putJson('/api/v1/accounts/settings', ['start_date' => today()->subMonths(3)->startOfMonth()->toDateString()], $this->admin())->assertOk();
        $lastMonthEnd = today()->startOfMonth()->subDay()->toDateString();
        $this->putJson('/api/v1/accounts/settings', ['locked_through' => today()->endOfMonth()->toDateString()], $this->admin())->assertStatus(422); // not over yet
        $this->putJson('/api/v1/accounts/settings', ['locked_through' => today()->subMonths(2)->startOfMonth()->addDays(3)->toDateString()], $this->admin())->assertStatus(422); // not a month end
        $this->putJson('/api/v1/accounts/settings', ['locked_through' => $lastMonthEnd], $this->admin())->assertOk()->assertJsonPath('locked_through', $lastMonthEnd);

        $this->entry(['type' => 'capital', 'entry_date' => $lastMonthEnd, 'account_id' => $this->cash(), 'amount' => 100])
            ->assertStatus(422)->assertJsonPath('message', "The books are closed up to {$lastMonthEnd}. Post it in an open month.");
        $this->entry(['type' => 'capital', 'entry_date' => today()->toDateString(), 'account_id' => $this->cash(), 'amount' => 100])->assertCreated();
        // Reopening is a change to settings like any other (and logged).
        $this->putJson('/api/v1/accounts/settings', ['locked_through' => null], $this->admin())->assertOk()->assertJsonPath('locked_through', '');
        $this->entry(['type' => 'capital', 'entry_date' => $lastMonthEnd, 'account_id' => $this->cash(), 'amount' => 100])->assertCreated();
    }
}
