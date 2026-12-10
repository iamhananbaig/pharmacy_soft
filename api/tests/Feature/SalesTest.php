<?php

namespace Tests\Feature;

use App\Models\Batch;
use App\Models\PriceList;
use App\Models\Sale;
use App\Models\StockMovement;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class SalesTest extends TestCase
{
    private int $productId;

    /** @var array<string, int> unit name → id */
    private array $units;

    private int $batchA; // expires first

    private int $batchB;

    protected function setUp(): void
    {
        parent::setUp();
        $p = $this->postJson('/api/v1/products', [
            'name' => 'Panadol', 'strength' => '500mg', 'dosage_form' => 'tablet', 'tax_rate' => 0,
            'units' => [
                ['name' => 'Tablet', 'multiplier' => 1],
                ['name' => 'Strip', 'multiplier' => 10],
                ['name' => 'Box', 'multiplier' => 100, 'is_purchase_unit' => true, 'barcodes' => ['4006381333931']],
            ],
        ], $this->admin())->assertCreated()->json();
        $this->productId = $p['id'];
        $this->units = array_column($p['units'], 'id', 'name');
        // Box Rs 330: strip 33, tablet 3.30 (derived).
        $this->putJson('/api/v1/price-lists/'.PriceList::main()->id.'/items', ['items' => [['product_unit_id' => $this->units['Box'], 'price' => 33000]]], $this->admin())->assertOk();

        $id = $this->postJson('/api/v1/stock-imports', ['name' => 'Opening', 'rows' => [
            ['code' => 'P00001', 'unit' => 'Tablet', 'batch_no' => 'A', 'expiry' => today()->addMonths(6)->format('m/Y'), 'quantity' => 150, 'unit_cost' => 250, 'mrp' => 330],
            ['code' => 'P00001', 'unit' => 'Tablet', 'batch_no' => 'B', 'expiry' => today()->addMonths(18)->format('m/Y'), 'quantity' => 200, 'unit_cost' => 260, 'mrp' => 330],
        ]], $this->br1())->assertCreated()->json('id');
        $this->postJson("/api/v1/stock-imports/{$id}/post", [], $this->br1())->assertOk();
        $this->batchA = Batch::where('batch_no', 'A')->value('id');
        $this->batchB = Batch::where('batch_no', 'B')->value('id');
    }

    private function br1(): array
    {
        return $this->admin($this->branches['BR1']);
    }

    private function sell(array $items, array $extra = [], ?array $headers = null): TestResponse
    {
        return $this->postJson('/api/v1/sales', ['client_ref' => (string) Str::uuid(), 'items' => $items, ...$extra], $headers ?? $this->br1());
    }

    private function qty(int $batchId): int
    {
        return Batch::find($batchId)->qty_on_hand;
    }

    public function test_sale_takes_first_expiry_first_gives_change_and_is_idempotent(): void
    {
        $ref = (string) Str::uuid();
        $body = ['client_ref' => $ref, 'amount_received' => 50000, 'items' => [
            ['product_unit_id' => $this->units['Strip'], 'quantity' => 2],
            ['product_unit_id' => $this->units['Box'], 'quantity' => 1],
        ]];
        $sale = $this->postJson('/api/v1/sales', $body, $this->br1())->assertCreated();
        $this->assertSame(['IW-BR1-'.now()->format('ym').'-1', 39600, 10400, false], [$sale->json('number'), $sale->json('total'), $sale->json('change'), $sale->json('replayed')]);
        $this->assertSame(3300, $sale->json('lines.0.unit_price'));
        // 120 tablets: 120 from A (expires first), nothing from B.
        $this->assertSame([30, 200], [$this->qty($this->batchA), $this->qty($this->batchB)]);
        $this->assertSame([5000, 25000], [$sale->json('lines.0.cost'), $sale->json('lines.1.cost')]); // at Rs 2.50 a tablet

        // Same client_ref again (a retry): the same sale, nothing sold twice.
        $this->postJson('/api/v1/sales', $body, $this->br1())->assertOk()->assertJsonPath('replayed', true)->assertJsonPath('id', $sale->json('id'));
        $this->assertSame(30, $this->qty($this->batchA));

        // 40 more tablets: 30 from A, 10 from B. 3.30 × 40 = 132 exactly.
        $this->sell([['product_unit_id' => $this->units['Tablet'], 'quantity' => 40]])->assertCreated();
        $this->assertSame([0, 190], [$this->qty($this->batchA), $this->qty($this->batchB)]);

        // Loose tablets give paisa: 3 × 3.30 = 9.90 → Rs 10.
        $this->sell([['product_unit_id' => $this->units['Tablet'], 'quantity' => 3]])->assertCreated()
            ->assertJsonPath('rounding', 10)->assertJsonPath('total', 1000);
        $this->sell([['product_unit_id' => $this->units['Box'], 'quantity' => 2]])->assertStatus(422)
            ->assertJsonPath('message', 'Panadol 500mg: only 1 Box + 87 loose in stock.');
        $this->assertSame(3, StockMovement::where('source', 'sale')->where('reference_type', 'Sale')->distinct('reference_id')->count('reference_id'));
    }

    public function test_invoice_numbers_use_the_prefix_setting_and_restart_each_month(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 20));
        $strip = [['product_unit_id' => $this->units['Strip'], 'quantity' => 1]];
        $this->assertSame('IW-BR1-2612-1', $this->sell($strip)->assertCreated()->json('number'));

        $this->putJson('/api/v1/settings/sales', ['invoice_prefix' => 'in-1'], $this->admin())->assertUnprocessable();
        $this->putJson('/api/v1/settings/sales', ['invoice_prefix' => 'sw'], $this->admin())->assertOk()->assertJsonPath('invoice_prefix', 'SW');
        // Same month: the counter carries on under the new prefix.
        $this->assertSame('SW-BR1-2612-2', $this->sell($strip)->assertCreated()->json('number'));

        $this->travelTo(now()->setDate(2027, 1, 2));
        $this->assertSame('SW-BR1-2701-1', $this->sell($strip)->assertCreated()->json('number'));
    }

    public function test_scanned_batch_expired_batch_and_quote(): void
    {
        $this->sell([['product_unit_id' => $this->units['Strip'], 'quantity' => 1, 'batch_id' => $this->batchB]])->assertCreated();
        $this->assertSame([150, 190], [$this->qty($this->batchA), $this->qty($this->batchB)]);

        Batch::whereKey($this->batchA)->update(['expiry_date' => today()->subDay()]);
        $this->sell([['product_unit_id' => $this->units['Strip'], 'quantity' => 1, 'batch_id' => $this->batchA]])->assertStatus(422);
        // FEFO skips the expired batch.
        $this->sell([['product_unit_id' => $this->units['Strip'], 'quantity' => 1]])->assertCreated();
        $this->assertSame([150, 180], [$this->qty($this->batchA), $this->qty($this->batchB)]);

        $quote = $this->postJson('/api/v1/sales/quote', ['items' => [['product_unit_id' => $this->units['Box'], 'quantity' => 2]]], $this->br1())->assertOk();
        $this->assertSame(66000, $quote->json('total'));
        $this->assertSame(180, $quote->json('lines.0.available'));
        $this->assertSame(['Only 1 Box + 80 loose in stock.'], $quote->json('lines.0.warnings'));

        // The till's scan lookup finds the 2D code's batch here.
        $scan = $this->getJson('/api/v1/pos/lookup?code='.urlencode('(01)04006381333931(10)B(17)'.today()->addMonths(18)->endOfMonth()->format('ymd')), $this->br1())->assertOk();
        $this->assertSame([$this->units['Box'], $this->batchB, 33000], [$scan->json('product_unit_id'), $scan->json('batch.id'), $scan->json('units.2.price')]);
        $this->assertSame(180, $this->getJson('/api/v1/pos/search?q=pana', $this->br1())->json('items.0.sellable'));
        // Words in any order (strength included); form words like "tab" are ignored.
        $this->assertSame(180, $this->getJson('/api/v1/pos/search?q='.urlencode('500 tab pana'), $this->br1())->json('items.0.sellable'));
    }

    public function test_discounts_need_permission_and_stay_within_the_limit(): void
    {
        $cashier = $this->makeUser(['cashier'], ['BR1']);
        $pharmacist = $this->makeUser(['pharmacist'], ['BR1']);
        $line = fn ($pct) => [['product_unit_id' => $this->units['Box'], 'quantity' => 1, 'discount_percent' => $pct]];
        $this->sell($line(5), [], $this->bearer($cashier['token'], $this->branches['BR1']))->assertStatus(422)->assertJsonPath('message', 'You are not allowed to give discounts.');
        $this->sell($line(15), [], $this->bearer($pharmacist['token'], $this->branches['BR1']))->assertStatus(422)->assertJsonPath('message', 'Discounts above 10% need a manager.');
        $this->sell($line(10), [], $this->bearer($pharmacist['token'], $this->branches['BR1']))->assertCreated()
            ->assertJsonPath('discount_total', 3300)->assertJsonPath('total', 29700);
        $this->sell($line(20), [], $this->br1())->assertCreated()->assertJsonPath('total', 26400);
    }

    public function test_credit_sales_follow_the_limit_and_corporate_prices(): void
    {
        $list = $this->postJson('/api/v1/price-lists', ['name' => 'Corporate', 'discount_percent' => 10], $this->admin())->json('id');
        $customer = $this->postJson('/api/v1/customers', ['type' => 'corporate', 'name' => 'Acme Textiles', 'credit_limit' => 50000, 'price_list_id' => $list], $this->admin())
            ->assertCreated()->assertJsonPath('code', 'C00001')->json('id');
        $contact = $this->postJson("/api/v1/customers/{$customer}/contacts", ['name' => 'Bilal', 'employee_no' => 'E-17'], $this->admin())->json('contacts.0.id');

        $box = [['product_unit_id' => $this->units['Box'], 'quantity' => 1]];
        $this->sell($box, ['payments' => [['method' => 'credit', 'amount' => 33000]]])->assertStatus(422)
            ->assertJsonPath('message', 'Choose the customer to put this bill on account.');
        // Corporate price: 10% off → Rs 297.
        $sale = $this->sell($box, ['customer_id' => $customer, 'customer_contact_id' => $contact, 'payments' => [['method' => 'credit', 'amount' => 29700]]])
            ->assertCreated()->assertJsonPath('total', 29700)->assertJsonPath('credit_amount', 29700)->assertJsonPath('lines.0.price_source', 'main');
        $this->sell($box, ['customer_id' => $customer, 'payments' => [['method' => 'credit', 'amount' => 20000]]])->assertStatus(422)
            ->assertJsonPath('message', 'Payments add up to Rs 200.00 but the bill is Rs 297.00.');

        // Split: 10000 cash + 19700 on account would take the balance to 49400 — fine; another full one is over.
        $this->sell($box, ['customer_id' => $customer, 'payments' => [['method' => 'cash', 'amount' => 10000], ['method' => 'credit', 'amount' => 19700]]])->assertCreated();
        $over = ['customer_id' => $customer, 'payments' => [['method' => 'credit', 'amount' => 29700]]];
        $this->assertStringContainsString('over the limit of Rs 500.00', $this->sell($box, $over)->assertStatus(422)->json('message'));
        $this->sell($box, [...$over, 'credit_override' => true])->assertCreated();

        $detail = $this->getJson("/api/v1/customers/{$customer}", $this->admin())->assertOk();
        $this->assertSame(29700 + 19700 + 29700, $detail->json('ageing.balance'));

        // A payment at the counter, then the statement.
        $this->postJson('/api/v1/customer-payments', ['customer_id' => $customer, 'amount' => 30000, 'method' => 'cash'], $this->br1())
            ->assertCreated()->assertJsonPath('balance', 79100 - 30000);
        $statement = $this->getJson("/api/v1/customers/{$customer}/ledger", $this->admin())->assertOk();
        $this->assertSame(['sale', 'sale', 'sale', 'payment'], array_column($statement->json('entries'), 'type'));
        $this->assertSame('Bilal', $statement->json('entries.0.contact'));
        $this->assertSame(49100, $statement->json('closing_balance'));

        // On hold: no more credit.
        $this->putJson("/api/v1/customers/{$customer}", ['is_on_hold' => true], $this->admin())->assertOk();
        $strip = [['product_unit_id' => $this->units['Strip'], 'quantity' => 1]];
        $this->assertStringContainsString('on hold', $this->sell($strip, ['customer_id' => $customer, 'payments' => [['method' => 'credit', 'amount' => 3000]]])->assertStatus(422)->json('message'));
    }

    public function test_returns_go_back_to_their_batches_and_credit_the_account(): void
    {
        $customer = $this->postJson('/api/v1/customers', ['name' => 'Mr Khan'], $this->admin())->json('id');
        $sale = $this->sell([['product_unit_id' => $this->units['Box'], 'quantity' => 2]], ['customer_id' => $customer, 'payments' => [['method' => 'credit', 'amount' => 66000]]])->assertCreated();
        $item = $sale->json('lines.0.id');
        // 200 tablets: 150 from A, 50 from B.
        $this->assertSame([0, 150], [$this->qty($this->batchA), $this->qty($this->batchB)]);

        // One strip back: last taken, first back → B.
        $ret = $this->postJson("/api/v1/sales/{$sale->json('id')}/returns", ['items' => [['sale_item_id' => $item, 'base_qty' => 10]]], $this->br1())
            ->assertCreated()->assertJsonPath('total', 3300)->assertJsonPath('refund_method', 'credit');
        $this->assertSame([0, 160], [$this->qty($this->batchA), $this->qty($this->batchB)]);
        $this->assertSame(66000 - 3300, $this->getJson("/api/v1/customers/{$customer}", $this->admin())->json('ageing.balance'));

        // The rest: exactly what is left of the line, back to B then A.
        $this->postJson("/api/v1/sales/{$sale->json('id')}/returns", ['refund_method' => 'cash', 'items' => [['sale_item_id' => $item, 'base_qty' => 190]]], $this->br1())
            ->assertCreated()->assertJsonPath('total', 66000 - 3300);
        $this->assertSame([150, 200], [$this->qty($this->batchA), $this->qty($this->batchB)]);
        $this->assertTrue($ret->json('sale.has_returns'));
        $this->postJson("/api/v1/sales/{$sale->json('id')}/returns", ['items' => [['sale_item_id' => $item, 'base_qty' => 1]]], $this->br1())->assertStatus(422);
        // A sale with returns can't be voided.
        $this->postJson("/api/v1/sales/{$sale->json('id')}/void-requests", ['reason' => 'Mistake'], $this->br1())->assertStatus(422);
    }

    public function test_short_list_suggests_fast_sellers_without_a_minimum_level(): void
    {
        $this->getJson('/api/v1/purchasing/suggestions', $this->br1())->assertOk()->assertJsonCount(0, 'items');
        // 330 of 350 tablets sold in a month: 20 left is under two weeks of sales.
        $this->sell([['product_unit_id' => $this->units['Box'], 'quantity' => 3], ['product_unit_id' => $this->units['Strip'], 'quantity' => 3]])->assertCreated();
        $res = $this->getJson('/api/v1/purchasing/suggestions', $this->br1())->assertOk()->assertJsonCount(1, 'items');
        $this->assertSame(['selling', 330, 310, 4], [$res->json('items.0.reason'), $res->json('items.0.sold_30d'), $res->json('items.0.need'), $res->json('items.0.quantity')]);
    }

    public function test_a_cash_refund_is_rounded_to_the_rupee(): void
    {
        // 7 tablets at Rs 3.30 = Rs 23.10, paid Rs 23 after rounding.
        $sale = $this->sell([['product_unit_id' => $this->units['Tablet'], 'quantity' => 7]])->assertCreated()->assertJsonPath('total', 2300);
        // 3 back: Rs 9.90 → Rs 10 in cash; the report keeps 9.90 and the 10 paisa as rounding.
        $this->postJson("/api/v1/sales/{$sale->json('id')}/returns", ['refund_method' => 'cash', 'items' => [['sale_item_id' => $sale->json('lines.0.id'), 'base_qty' => 3]]], $this->br1())
            ->assertCreated()->assertJsonPath('total', 1000);
        $day = $this->getJson('/api/v1/reports/day-end', $this->br1())->assertOk();
        $this->assertSame([990, -20], [$day->json('sales.returns'), $day->json('sales.rounding')]);
        $this->assertSame(2300 - 1000, $day->json('cash.expected'));
    }

    public function test_void_request_is_approved_by_a_manager_and_puts_everything_back(): void
    {
        $cashier = $this->makeUser(['cashier'], ['BR1']);
        $asCashier = $this->bearer($cashier['token'], $this->branches['BR1']);
        $sale = $this->sell([['product_unit_id' => $this->units['Box'], 'quantity' => 1]], [], $asCashier)->assertCreated();

        $req = $this->postJson("/api/v1/sales/{$sale->json('id')}/void-requests", ['reason' => 'Wrong item'], $asCashier)->assertCreated()->assertJsonPath('status', 'pending');
        $this->postJson("/api/v1/void-requests/{$req->json('id')}/approve", [], $asCashier)->assertForbidden();
        $this->assertSame(50, $this->qty($this->batchA));

        // Cash closing waits for the void to be settled.
        $this->postJson('/api/v1/cash-closing', ['date' => today()->toDateString(), 'user_id' => $cashier['id'], 'counted_cash' => 0], $this->br1())->assertStatus(422);

        $this->postJson("/api/v1/void-requests/{$req->json('id')}/approve", ['note' => 'OK'], $this->br1())->assertOk()->assertJsonPath('status', 'approved');
        $this->assertSame(150, $this->qty($this->batchA));
        $this->getJson("/api/v1/sales/{$sale->json('id')}", $asCashier)->assertJsonPath('voided_by', 'Admin');
        $this->postJson("/api/v1/sales/{$sale->json('id')}/void-requests", ['reason' => 'Again'], $asCashier)->assertStatus(422);
        // The cashier sees only their own sales.
        $other = $this->sell([['product_unit_id' => $this->units['Strip'], 'quantity' => 1]])->json('id');
        $this->getJson("/api/v1/sales/{$other}", $asCashier)->assertForbidden();
        $this->assertCount(1, $this->getJson('/api/v1/sales', $asCashier)->json('data'));
    }

    public function test_voids_only_on_the_day_of_the_sale_and_before_the_drawer_closes(): void
    {
        $old = $this->sell([['product_unit_id' => $this->units['Strip'], 'quantity' => 1]])->json('id');
        Sale::whereKey($old)->update(['created_at' => now()->subDay()]);
        $this->assertStringContainsString('past days are closed', $this->postJson("/api/v1/sales/{$old}/void-requests", ['reason' => 'Late'], $this->br1())->assertStatus(422)->json('message'));
        // A return is fine.
        $line = $this->getJson("/api/v1/sales/{$old}", $this->br1())->json('lines.0.id');
        $this->postJson("/api/v1/sales/{$old}/returns", ['items' => [['sale_item_id' => $line, 'base_qty' => 10]]], $this->br1())->assertCreated();

        $today = $this->sell([['product_unit_id' => $this->units['Strip'], 'quantity' => 1]])->json('id');
        $this->postJson('/api/v1/cash-closing', ['date' => today()->toDateString(), 'user_id' => $this->admin->id, 'counted_cash' => 0], $this->br1())->assertOk();
        $this->assertStringContainsString('drawer is already closed', $this->postJson("/api/v1/sales/{$today}/void-requests", ['reason' => 'After closing'], $this->br1())->assertStatus(422)->json('message'));
    }

    public function test_cash_closing_counts_cash_sales_refunds_and_receipts(): void
    {
        $cashier = $this->makeUser(['cashier'], ['BR1']);
        $asCashier = $this->bearer($cashier['token'], $this->branches['BR1']);
        $this->sell([['product_unit_id' => $this->units['Box'], 'quantity' => 1]], [], $asCashier)->assertCreated(); // 33000 cash
        $this->sell([['product_unit_id' => $this->units['Strip'], 'quantity' => 2]], ['payments' => [['method' => 'card', 'amount' => 6600, 'reference' => '1234']]], $asCashier)->assertCreated();

        $day = $this->getJson('/api/v1/cash-closing', $this->br1())->assertOk();
        $row = collect($day->json('cashiers'))->firstWhere('user_id', $cashier['id']);
        $this->assertSame([2, 33000, 6600, 33000], [$row['sales_count'], $row['cash_sales'], $row['non_cash_amount'], $row['expected_cash']]);

        $this->postJson('/api/v1/cash-closing', ['date' => today()->toDateString(), 'user_id' => $cashier['id'], 'counted_cash' => 35000, 'opening_float' => 2000], $this->br1())
            ->assertOk()->assertJsonPath('variance', 0);
        $this->postJson('/api/v1/cash-closing', ['date' => today()->toDateString(), 'user_id' => $cashier['id'], 'counted_cash' => 1], $this->br1())->assertStatus(422);
        $this->getJson('/api/v1/cash-closing', $asCashier)->assertForbidden();
    }

    public function test_receipt_and_item_history(): void
    {
        $sale = $this->sell([['product_unit_id' => $this->units['Strip'], 'quantity' => 2]], ['patient_name' => 'Ayesha', 'amount_received' => 10000])->assertCreated();
        $receipt = $this->getJson("/api/v1/sales/{$sale->json('id')}/receipt", $this->br1())->assertOk();
        $this->assertSame(['Panadol 500mg', 2, 'Strip', 3300, 6600], [
            $receipt->json('items.0.name'), $receipt->json('items.0.quantity'), $receipt->json('items.0.unit'), $receipt->json('items.0.rate'), $receipt->json('items.0.amount'),
        ]);
        $this->assertStringStartsWith('A exp ', $receipt->json('items.0.batch'));
        $this->assertSame([10000, 3400, 'Ayesha'], [$receipt->json('amount_received'), $receipt->json('change'), $receipt->json('patient_name')]);
        $this->getJson('/api/v1/sales/find?number='.$sale->json('number'), $this->br1())->assertOk()->assertJsonPath('id', $sale->json('id'));

        $history = $this->getJson("/api/v1/stock/products/{$this->productId}/purchases", $this->br1())->assertOk();
        $this->assertSame(['IW-BR1-'.now()->format('ym').'-1', 'Ayesha', 2], [$history->json('sales.0.number'), $history->json('sales.0.customer'), $history->json('sales.0.quantity')]);
    }
}
