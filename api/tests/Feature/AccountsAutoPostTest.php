<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Batch;
use App\Models\Grn;
use App\Models\JournalEntry;
use App\Models\PriceList;
use App\Models\Sale;
use App\Support\AccountsConfig;
use App\Support\ChartOfAccounts;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Sales, returns, voids, payments, GRNs, stock changes and cash closing post their own entries, and the books agree with the app's records. */
class AccountsAutoPostTest extends TestCase
{
    private array $units;

    private int $supplierId;

    protected function setUp(): void
    {
        parent::setUp();
        // These tests follow documents straight into the books (VouchersToPostTest covers holding them).
        AccountsConfig::put(['stock_vouchers' => 'auto', 'stock_vouchers_since' => '']);
        $p = $this->postJson('/api/v1/products', [
            'name' => 'Panadol', 'strength' => '500mg', 'dosage_form' => 'tablet', 'tax_rate' => 0,
            'units' => [['name' => 'Tablet', 'multiplier' => 1], ['name' => 'Strip', 'multiplier' => 10], ['name' => 'Box', 'multiplier' => 100, 'is_purchase_unit' => true]],
        ], $this->admin())->assertCreated()->json();
        $this->units = array_column($p['units'], 'id', 'name');
        $this->putJson('/api/v1/price-lists/'.PriceList::main()->id.'/items', ['items' => [['product_unit_id' => $this->units['Box'], 'price' => 33000]]], $this->admin())->assertOk();
        $this->supplierId = $this->postJson('/api/v1/suppliers', ['name' => 'Muller & Phipps'], $this->admin())->json('id');
    }

    private function br1(): array
    {
        return $this->admin($this->branches['BR1']);
    }

    private function code(string $code): int
    {
        return Account::where('code', $code)->value('id');
    }

    private function balance(string $key, ?string $branch = 'BR1'): int
    {
        $account = ChartOfAccounts::system($key);
        $q = '?branch_id='.$this->branches[$branch]->id;
        $chart = collect($this->getJson('/api/v1/accounts'.$q, $this->admin())->json())->keyBy('id');

        return $chart[$account->id]['balance'];
    }

    private function cashBalance(): int
    {
        $id = ChartOfAccounts::cashFor($this->branches['BR1'])->id;

        return collect($this->getJson('/api/v1/accounts', $this->admin())->json())->firstWhere('id', $id)['balance'];
    }

    private function sell(array $items, array $extra = [])
    {
        return $this->postJson('/api/v1/sales', ['client_ref' => (string) Str::uuid(), 'items' => $items, ...$extra], $this->br1());
    }

    private function receive(int $boxes, string $batch, int $cost, int $charges = 0): int
    {
        $grn = $this->postJson('/api/v1/grns', ['supplier_id' => $this->supplierId], $this->br1())->json('id');
        $this->postJson("/api/v1/grns/{$grn}/items", ['product_id' => Account::query()->getConnection()->table('products')->value('id'), 'product_unit_id' => $this->units['Box'],
            'quantity' => $boxes, 'unit_cost' => $cost, 'batch_no' => $batch, 'expiry' => today()->addYear()->format('m/Y')], $this->br1())->assertCreated();
        $this->postJson("/api/v1/grns/{$grn}/post", [], $this->br1())->assertOk();
        // Advance tax comes with the supplier's invoice.
        if ($charges) {
            $this->postJson('/api/v1/supplier-invoices', ['grn_id' => $grn, 'invoice_no' => Str::random(6), 'invoice_date' => today()->toDateString(),
                'amount' => $boxes * $cost + $charges, 'advance_tax' => $charges], $this->br1())->assertCreated();
        }

        return $grn;
    }

    public function test_a_day_of_trading_posts_itself_and_matches_the_records(): void
    {
        $this->putJson('/api/v1/accounts/settings', ['start_date' => today()->toDateString(), 'method_accounts' => ['card' => $this->code('1300')]], $this->admin())->assertOk();
        $bank = $this->postJson('/api/v1/accounts', ['code' => '1201', 'name' => 'Meezan Bank', 'parent_id' => $this->code('1200'), 'kind' => 'bank'], $this->admin())->json('id');

        // Goods in: 3 boxes at Rs 250 + Rs 50 advance tax → stock 750, owed 800.
        $this->receive(3, 'A', 25000, 5000);
        $this->assertSame(75000, $this->balance('inventory'));
        $this->assertSame(80000, $this->balance('payables'));
        $this->assertSame(5000, $this->balance('advance_tax'));

        // Sales: cash, card, on account.
        $customer = $this->postJson('/api/v1/customers', ['name' => 'Mr Khan'], $this->admin())->json('id');
        $cash = $this->sell([['product_unit_id' => $this->units['Box'], 'quantity' => 1]])->assertCreated();
        $this->sell([['product_unit_id' => $this->units['Strip'], 'quantity' => 2]], ['payments' => [['method' => 'card', 'amount' => 6600]]])->assertCreated();
        $credit = $this->sell([['product_unit_id' => $this->units['Strip'], 'quantity' => 3]], ['customer_id' => $customer, 'payments' => [['method' => 'credit', 'amount' => 9900]]])->assertCreated();
        // Nothing in the books until the day is posted: one voucher for the day's sales.
        $this->assertSame(0, $this->balance('sales'));
        $this->assertSame(['sales-day'], array_column($this->postJson('/api/v1/accounts/post-sales', [], $this->admin())->assertOk()->json('vouchers'), 'type'));
        $entry = JournalEntry::where('type', 'sales-day')->firstOrFail();
        $this->assertSame(3, Sale::where('journal_entry_id', $entry->id)->count());
        $docs = $this->getJson("/api/v1/journal/{$entry->id}/documents", $this->admin())->assertOk();
        $this->assertSame(['sales', 3, 33000 + 6600 + 9900], [$docs->json('kind'), count($docs->json('rows')), $docs->json('total')]);
        $this->assertSame(33000 + 6600 + 9900, $this->balance('sales'));
        $this->assertSame(25000 + 5000 + 7500, $this->balance('cogs'));
        $this->assertSame(6600, collect($this->getJson('/api/v1/accounts', $this->admin())->json())->firstWhere('code', '1300')['balance']);

        // A strip comes back onto the account; the cash sale is voided; the customer pays Rs 20 in cash.
        $line = $this->getJson("/api/v1/sales/{$credit->json('id')}", $this->br1())->json('lines.0.id');
        $this->postJson("/api/v1/sales/{$credit->json('id')}/returns", ['items' => [['sale_item_id' => $line, 'base_qty' => 10]]], $this->br1())->assertCreated();
        $this->postJson("/api/v1/sales/{$cash->json('id')}/void-requests", ['reason' => 'Wrong item'], $this->br1())->assertCreated();
        $this->postJson('/api/v1/customer-payments', ['customer_id' => $customer, 'amount' => 2000, 'method' => 'cash'], $this->br1())->assertCreated();
        // The day's voids and refunds: one voucher each; posting again adds nothing.
        $this->assertSame(['voids-day', 'returns-day'], array_column($this->postJson('/api/v1/accounts/post-sales', [], $this->admin())->json('vouchers'), 'type'));
        $this->assertSame([], $this->postJson('/api/v1/accounts/post-sales', [], $this->admin())->json('vouchers'));
        $this->assertSame(9900 - 3300 - 2000, $this->balance('receivables'));
        $this->assertSame(-3300, $this->balance('sales_returns')); // takes away from income

        // The supplier: by bank (the account must be named), and cash out of the admin's drawer.
        $this->postJson('/api/v1/supplier-payments', ['supplier_id' => $this->supplierId, 'amount' => 30000, 'method' => 'bank'], $this->br1())
            ->assertStatus(422)->assertJsonPath('message', 'Pick the bank or wallet account the payment went through.');
        $this->postJson('/api/v1/supplier-payments', ['supplier_id' => $this->supplierId, 'amount' => 30000, 'method' => 'bank', 'account_id' => $bank], $this->br1())->assertCreated();
        $this->postJson('/api/v1/supplier-payments', ['supplier_id' => $this->supplierId, 'amount' => 5000, 'method' => 'cash', 'drawer_user_id' => $this->admin->id], $this->br1())->assertCreated();
        $this->postJson('/api/v1/supplier-payments', ['supplier_id' => $this->supplierId, 'amount' => 5000, 'method' => 'bank', 'account_id' => $bank, 'drawer_user_id' => $this->admin->id], $this->br1())->assertStatus(422);
        $this->assertSame(80000 - 35000, $this->balance('payables'));

        // The accountant pays for tea out of the same drawer.
        $this->postJson('/api/v1/journal', ['type' => 'expense', 'entry_date' => today()->toDateString(), 'branch_id' => $this->branches['BR1']->id,
            'account_id' => $this->code('6190'), 'paid_from_id' => ChartOfAccounts::cashFor($this->branches['BR1'])->id, 'amount' => 1500, 'drawer_user_id' => $this->admin->id], $this->admin())->assertCreated();
        $this->postJson('/api/v1/journal', ['type' => 'expense', 'entry_date' => today()->toDateString(), 'branch_id' => $this->branches['BR1']->id,
            'account_id' => $this->code('6190'), 'paid_from_id' => $bank, 'amount' => 1500, 'drawer_user_id' => $this->admin->id], $this->admin())->assertStatus(422);

        // Damaged: 10 tablets at Rs 2.50.
        $batch = Batch::where('batch_no', 'A')->value('id');
        $this->postJson('/api/v1/stock/adjustments', ['reason' => 'damaged', 'items' => [['batch_id' => $batch, 'qty' => -10]]], $this->br1())->assertCreated();
        $this->assertSame(2500, $this->balance('stock_loss'));

        // Cash closing: the drawer took 2,000 (receipt) and paid out 5,000 + 1,500; voided sale aside → expected −4,500… counted 100 short of that plus float.
        $row = collect($this->getJson('/api/v1/cash-closing', $this->br1())->json('cashiers'))->firstWhere('user_id', $this->admin->id);
        $this->assertSame([6500, 2000 - 6500], [$row['payouts'], $row['expected_cash']]);
        $this->postJson('/api/v1/cash-closing', ['date' => today()->toDateString(), 'user_id' => $this->admin->id, 'counted_cash' => 10000 - 4500 - 100, 'opening_float' => 10000], $this->br1())
            ->assertOk()->assertJsonPath('variance', -100);
        $this->assertSame(100, $this->balance('cash_over_short'));
        // Cash: 2,000 in − 5,000 − 1,500 out − 100 short.
        $this->assertSame(2000 - 5000 - 1500 - 100, $this->cashBalance());

        // The books agree with the customer, supplier and stock records, and balance.
        $check = $this->getJson('/api/v1/accounts/books-check', $this->admin())->assertOk();
        $this->assertTrue($check->json('balanced'));
        $this->assertSame([0, 0, 0, 0, 0], array_column($check->json('rows'), 'difference'));
        $tb = $this->getJson('/api/v1/accounts/trial-balance', $this->admin())->json();
        $this->assertSame($tb['total_debit'], $tb['total_credit']);
        // Automatic entries can't be reversed by hand.
        $this->postJson("/api/v1/journal/{$entry->id}/reverse", ['reason' => 'Try'], $this->admin())->assertStatus(422);
    }

    public function test_documents_before_the_books_start_are_not_posted_but_their_undo_is(): void
    {
        $this->receive(1, 'A', 25000);
        $sale = $this->sell([['product_unit_id' => $this->units['Strip'], 'quantity' => 1]])->assertCreated();
        Sale::whereKey($sale->json('id'))->update(['created_at' => now()->subDay()]); // sold before the books start
        $this->assertSame(0, JournalEntry::count());

        // The books start today with the opening entry typed from the app's figures.
        $this->putJson('/api/v1/accounts/settings', ['start_date' => today()->toDateString()], $this->admin())->assertOk();
        $ref = $this->getJson('/api/v1/accounts/opening-reference?branch_id='.$this->branches['BR1']->id, $this->admin())->json();
        $this->assertSame([22500, 0], [$ref['stock_value'], $ref['payables']]); // the GRN is dated today: it is in the books' period
        $this->postJson('/api/v1/journal', ['type' => 'opening', 'entry_date' => today()->toDateString(), 'branch_id' => $this->branches['BR1']->id, 'lines' => [
            ['account_id' => $this->code('1500'), 'debit' => 22500],
            ['account_id' => ChartOfAccounts::cashFor($this->branches['BR1'])->id, 'debit' => 3300],
            ['account_id' => $this->code('2100'), 'credit' => 25000],
            ['account_id' => $this->code('3300'), 'credit' => 800],
        ]], $this->admin())->assertCreated();

        // Voiding the earlier sale today takes it back out of the books.
        Sale::whereKey($sale->json('id'))->update(['created_at' => now()]); // voids are same-day only
        Sale::whereKey($sale->json('id'))->update(['journal_entry_id' => JournalEntry::first()->id]); // as if in the opening entry
        $this->postJson("/api/v1/sales/{$sale->json('id')}/void-requests", ['reason' => 'Mistake'], $this->br1())->assertCreated();
        $this->postJson('/api/v1/accounts/post-sales', [], $this->admin())->assertOk();
        $void = JournalEntry::where('type', 'voids-day')->firstOrFail();
        $this->assertSame(3300 + 2500, $void->total);
        $check = collect($this->getJson('/api/v1/accounts/books-check', $this->admin())->json('rows'))->keyBy('key');
        $this->assertSame([0, 0], [$check['inventory']['difference'], $check['payables']['difference']]);

        // A till method with no account set goes to "to sort out" and shows on the books check.
        AccountsConfig::put(['method_accounts' => []]);
        $this->sell([['product_unit_id' => $this->units['Strip'], 'quantity' => 1]], ['payments' => [['method' => 'card', 'amount' => 3300]]])->assertCreated();
        $this->assertSame(['days' => 1, 'sales' => 1, 'voids' => 0, 'returns' => 0, 'vouchers' => 0, 'review' => false], $this->getJson('/api/v1/accounts/books-check', $this->admin())->json('pending'));
        $this->postJson('/api/v1/accounts/post-sales', [], $this->admin())->assertOk();
        $check = collect($this->getJson('/api/v1/accounts/books-check', $this->admin())->json('rows'))->keyBy('key');
        $this->assertSame(3300, $check['till_suspense']['books']);
    }

    public function test_days_post_overnight_and_before_a_month_closes(): void
    {
        $this->putJson('/api/v1/accounts/settings', ['start_date' => today()->subMonths(2)->startOfMonth()->toDateString()], $this->admin())->assertOk();
        $this->receive(2, 'A', 25000);
        $lastMonth = $this->sell([['product_unit_id' => $this->units['Box'], 'quantity' => 1]])->json('id');
        Sale::whereKey($lastMonth)->update(['created_at' => today()->subMonth()->startOfMonth()->addDays(9)->setTime(11, 0)]);
        $yesterday = $this->sell([['product_unit_id' => $this->units['Strip'], 'quantity' => 1]])->json('id');
        Sale::whereKey($yesterday)->update(['created_at' => now()->subDay()]);
        $this->sell([['product_unit_id' => $this->units['Strip'], 'quantity' => 1]])->assertCreated(); // today: waits for tonight

        // Closing last month posts its waiting day first.
        $this->putJson('/api/v1/accounts/settings', ['locked_through' => today()->startOfMonth()->subDay()->toDateString()], $this->admin())->assertOk();
        $this->assertNotNull(Sale::find($lastMonth)->journal_entry_id);
        $this->assertNull(Sale::find($yesterday)->journal_entry_id);

        // The nightly run posts up to yesterday, not today.
        $this->artisan('accounts:post-sales')->assertSuccessful();
        $this->assertNotNull(Sale::find($yesterday)->journal_entry_id);
        $this->assertSame([today()->toDateString()], array_column($this->getJson('/api/v1/accounts/pending-sales', $this->admin())->json(), 'date'));
        $this->assertSame(2, JournalEntry::where('type', 'sales-day')->count());
    }
}
