<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Batch;
use App\Models\PriceList;
use App\Models\Sale;
use App\Models\SalePayment;
use App\Support\ChartOfAccounts;
use Illuminate\Support\Str;
use Tests\TestCase;

/** The bank keeps a % of card takings; payouts cover several days (clubbed) or come short. */
class SettlementTest extends TestCase
{
    private array $units;

    private int $bank;

    protected function setUp(): void
    {
        parent::setUp();
        $p = $this->postJson('/api/v1/products', [
            'name' => 'Panadol', 'strength' => '500mg', 'dosage_form' => 'tablet', 'tax_rate' => 0,
            'units' => [['name' => 'Tablet', 'multiplier' => 1], ['name' => 'Strip', 'multiplier' => 10], ['name' => 'Box', 'multiplier' => 100, 'is_purchase_unit' => true]],
        ], $this->admin())->assertCreated()->json();
        $this->units = array_column($p['units'], 'id', 'name');
        $this->putJson('/api/v1/price-lists/'.PriceList::main()->id.'/items', ['items' => [['product_unit_id' => $this->units['Box'], 'price' => 33000]]], $this->admin())->assertOk();
        $this->putJson('/api/v1/accounts/settings', [
            'start_date' => today()->subDays(5)->toDateString(),
            'method_accounts' => ['card' => $this->code('1300')],
            'method_fees' => ['card' => 2],
        ], $this->admin())->assertOk()->assertJsonPath('method_fees.card', 2);
        $this->bank = $this->postJson('/api/v1/accounts', ['code' => '1201', 'name' => 'Meezan Bank', 'parent_id' => $this->code('1200'), 'kind' => 'bank'], $this->admin())->json('id');
        // 5 boxes found on the shelf at Rs 250.
        $this->postJson('/api/v1/stock/adjustments', ['reason' => 'found', 'items' => [['product_id' => $p['id'], 'qty' => 500, 'batch_no' => 'A', 'expiry_date' => today()->addYear()->toDateString(), 'unit_cost' => 250]]], $this->br1())->assertCreated();
    }

    private function br1(): array
    {
        return $this->admin($this->branches['BR1']);
    }

    private function code(string $code): int
    {
        return Account::where('code', $code)->value('id');
    }

    private function cardSale(string $unit, int $qty, int $amount): int
    {
        return $this->postJson('/api/v1/sales', ['client_ref' => (string) Str::uuid(), 'items' => [['product_unit_id' => $this->units[$unit], 'quantity' => $qty]],
            'payments' => [['method' => 'card', 'amount' => $amount, 'reference' => '1234']]], $this->br1())->assertCreated()->json('id');
    }

    private function balance(string $code): int
    {
        return collect($this->getJson('/api/v1/accounts', $this->admin())->json())->firstWhere('code', $code)['balance'];
    }

    public function test_fees_clubbed_and_short_payouts(): void
    {
        // Yesterday: a box by card (fee 2% = 660). Today: a strip (fee 66), and a box that is voided.
        $yesterday = $this->cardSale('Box', 1, 33000);
        Sale::whereKey($yesterday)->update(['created_at' => now()->subDay()]);
        $this->cardSale('Strip', 1, 3300);
        $voided = $this->cardSale('Box', 1, 33000);
        $this->postJson("/api/v1/sales/{$voided}/void-requests", ['reason' => 'Card declined'], $this->br1())->assertCreated();
        $this->assertSame([660, 66, 660], SalePayment::orderBy('id')->pluck('fee')->all());
        // Sales reach the books as one voucher per day (nightly, or now).
        $this->assertSame(0, $this->balance('1300'));
        $this->postJson('/api/v1/accounts/post-sales', [], $this->admin())->assertOk();
        // The bank owes takings less fees; fees are an expense the day of the sale (the void took its fee back).
        $this->assertSame(32340 + 3234, $this->balance('1300'));
        $this->assertSame(660 + 66, $this->balance('6160'));

        // A rate change doesn't touch past sales.
        $this->putJson('/api/v1/accounts/settings', ['method_fees' => ['card' => 3]], $this->admin())->assertOk();
        $this->assertSame(660, SalePayment::orderBy('id')->value('fee'));

        $open = $this->getJson('/api/v1/settlements/open?method=card', $this->admin())->assertOk();
        $this->assertSame([[today()->subDay()->toDateString(), 32340], [today()->toDateString(), 3234]],
            collect($open->json('days'))->map(fn ($d) => [$d['date'], $d['open']])->all());
        $this->assertSame(35574, $open->json('total_open'));

        $br = $this->branches['BR1']->id;
        $days = fn (int $a, int $b) => [['branch_id' => $br, 'date' => today()->subDay()->toDateString(), 'amount' => $a], ['branch_id' => $br, 'date' => today()->toDateString(), 'amount' => $b]];
        $pay = fn (array $body) => $this->postJson('/api/v1/settlements', ['method' => 'card', 'bank_account_id' => $this->bank, 'settlement_date' => today()->toDateString(), ...$body], $this->admin());

        // Mistakes are refused.
        $pay(['received' => 35000, 'days' => $days(32340, 3234)])->assertStatus(422);              // ticked ≠ received
        $pay(['received' => 35000, 'days' => $days(32340, 9999)])->assertStatus(422);              // more than open
        $pay(['received' => 100, 'days' => [['branch_id' => $br, 'date' => today()->toDateString(), 'amount' => 100]], 'bank_account_id' => $this->code('1300')])->assertStatus(422);

        // Clubbed and short: both days, Rs 350 received — Rs 5.74 stays open on today, still to come.
        $first = $pay(['received' => 35000, 'reference' => 'MEEZAN-881', 'days' => $days(32340, 2660)])->assertCreated()->assertJsonPath('number', 'STL-'.now()->format('ym').'-1');
        $this->assertSame([[today()->toDateString(), 574]], collect($this->getJson('/api/v1/settlements/open?method=card', $this->admin())->json('days'))->map(fn ($d) => [$d['date'], $d['open']])->all());
        $this->assertSame(574, $this->balance('1300'));
        $this->assertSame(35000, $this->balance('1201'));

        // The rest never comes in full: Rs 5 paid, Rs 0.74 written off to bank charges.
        $pay(['received' => 500, 'written_off' => 74, 'days' => [['branch_id' => $br, 'date' => today()->toDateString(), 'amount' => 574]]])->assertCreated();
        $this->assertSame([], $this->getJson('/api/v1/settlements/open?method=card', $this->admin())->json('days'));
        $this->assertSame([0, 35500, 660 + 66 + 74], [$this->balance('1300'), $this->balance('1201'), $this->balance('6160')]);

        // Reversing the first payout opens its days again.
        $this->postJson("/api/v1/settlements/{$first->json('id')}/reverse", ['reason' => 'Wrong bank'], $this->admin())->assertOk();
        $this->postJson("/api/v1/settlements/{$first->json('id')}/reverse", ['reason' => 'Again'], $this->admin())->assertStatus(422);
        $this->assertSame(35000, $this->getJson('/api/v1/settlements/open?method=card', $this->admin())->json('total_open'));
        $this->assertSame(500, $this->balance('1201'));
        $this->assertSame(2, $this->getJson('/api/v1/settlements', $this->admin())->assertOk()->json('total'));
        // The cashier sees none of it.
        $cashier = $this->makeUser(['cashier'], ['BR1']);
        $this->getJson('/api/v1/settlements/open', $this->bearer($cashier['token']))->assertForbidden();
        $this->assertTrue(Batch::exists());
        $this->assertSame(ChartOfAccounts::system('bank_charges')->code, '6160');
    }
}
