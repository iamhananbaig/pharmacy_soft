<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Batch;
use App\Models\PriceList;
use App\Models\Sale;
use App\Models\SaleDeal;
use App\Models\SaleItem;
use App\Models\SaleReturn;
use App\Models\StockMovement;
use Illuminate\Support\Facades\DB;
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

    public function test_discounts_over_the_branch_limit_go_to_a_manager(): void
    {
        $cashier = $this->makeUser(['cashier'], ['BR1']);
        $pharmacist = $this->makeUser(['pharmacist'], ['BR1']);
        $ph = $this->bearer($pharmacist['token'], $this->branches['BR1']);
        $line = fn ($pct) => [['product_unit_id' => $this->units['Box'], 'quantity' => 1, 'discount_percent' => $pct]];

        // Shop-wide 10%; this branch only 5%.
        $this->putJson('/api/v1/branches/'.$this->branches['BR1']->id, ['max_discount_percent' => 5], $this->admin())->assertOk()->assertJsonPath('max_discount_percent', 5);
        $this->sell($line(5), [], $ph)->assertCreated()->assertJsonPath('total', 31400);
        $quote = $this->postJson('/api/v1/sales/quote', ['items' => $line(8)], $ph)->assertOk();
        $this->assertEquals([true, true, 5], [$quote->json('needs_approval'), $quote->json('lines.0.needs_approval'), $quote->json('discount_limit')]);
        $this->sell($line(8), [], $ph)->assertStatus(422)->assertJsonPath('message', 'Discounts above 5% need a manager’s approval.');
        // Cashiers have the branch limit too; a manager needs no one.
        $cs = $this->bearer($cashier['token'], $this->branches['BR1']);
        $this->assertFalse($this->postJson('/api/v1/sales/quote', ['items' => $line(5)], $cs)->json('needs_approval'));
        $this->sell($line(6), [], $cs)->assertStatus(422)->assertJsonPath('message', 'Discounts above 5% need a manager’s approval.');
        $this->sell($line(20), [], $this->br1())->assertCreated()->assertJsonPath('total', 26400);

        // Ask → manager approves → the till sells that bill once.
        $ref = (string) Str::uuid();
        $this->postJson('/api/v1/discount-requests', ['client_ref' => $ref, 'items' => $line(4)], $ph)->assertStatus(422);
        $req = $this->postJson('/api/v1/discount-requests', ['client_ref' => $ref, 'items' => $line(8), 'note' => 'regular customer'], $ph)->assertCreated();
        $this->assertSame(['pending', 2640, 33000, 8], [$req->json('status'), $req->json('discount'), $req->json('gross'), $req->json('discount_percent')]);
        $id = $req->json('id');
        $sell = fn ($pct, $r = null) => $this->postJson('/api/v1/sales', ['client_ref' => $r ?? $ref, 'items' => $line($pct), 'discount_request_id' => $id], $ph);
        $sell(8)->assertStatus(422)->assertJsonPath('message', 'The manager has not approved the discount yet.');
        $this->postJson("/api/v1/discount-requests/{$id}/approve", [], $ph)->assertForbidden();
        $this->assertCount(1, $this->getJson('/api/v1/discount-requests?status=pending', $this->br1())->json());
        $this->postJson("/api/v1/discount-requests/{$id}/approve", ['note' => 'ok'], $this->br1())->assertOk()->assertJsonPath('status', 'approved');
        $this->assertFalse($this->postJson('/api/v1/sales/quote', ['items' => $line(8), 'discount_request_id' => $id], $ph)->json('needs_approval'));
        $sell(9)->assertStatus(422);
        $sell(8, (string) Str::uuid())->assertStatus(422)->assertJsonPath('message', 'That discount approval is not for this bill.');
        $sale = $sell(8)->assertCreated()->assertJsonPath('total', 30400);
        $this->assertSame(['used', $sale->json('number')], [$this->getJson("/api/v1/discount-requests/{$id}", $ph)->json('status'), $this->getJson("/api/v1/discount-requests/{$id}", $ph)->json('sale.number')]);
    }

    public function test_a_bill_discount_spreads_over_the_lines_but_not_non_discountable_items(): void
    {
        $other = $this->postJson('/api/v1/products', ['name' => 'Fixed Price Kit', 'is_discountable' => false, 'units' => [['name' => 'Pack', 'multiplier' => 1]]], $this->admin())
            ->assertCreated()->assertJsonPath('is_discountable', false)->json();
        $kit = $other['units'][0]['id'];
        $this->putJson('/api/v1/price-lists/'.PriceList::main()->id.'/items', ['items' => [['product_unit_id' => $kit, 'price' => 10000]]], $this->admin())->assertOk();
        $this->postJson('/api/v1/stock-imports/'.$this->postJson('/api/v1/stock-imports', ['name' => 'Kit', 'rows' => [
            ['code' => $other['code'], 'unit' => 'Pack', 'batch_no' => 'K', 'expiry' => today()->addYear()->format('m/Y'), 'quantity' => 10, 'unit_cost' => 8000],
        ]], $this->br1())->json('id').'/post', [], $this->br1())->assertOk();

        $items = [['product_unit_id' => $this->units['Box'], 'quantity' => 1], ['product_unit_id' => $kit, 'quantity' => 1]];
        $q = $this->postJson('/api/v1/sales/quote', ['items' => $items, 'bill_discount' => ['type' => 'percent', 'value' => 10]], $this->br1())->assertOk();
        // 10% of the Panadol only (Rs 330 → 297); the kit stays Rs 100.
        $this->assertSame([3300, 3300, 0, 39700], [$q->json('bill_discount'), $q->json('lines.0.bill_discount'), $q->json('lines.1.bill_discount'), $q->json('total')]);
        $this->assertFalse($q->json('lines.1.discountable'));
        // A line discount on it: the quote ignores it, selling refuses it.
        $this->assertSame(0, $this->postJson('/api/v1/sales/quote', ['items' => [['product_unit_id' => $kit, 'quantity' => 1, 'discount_percent' => 5]]], $this->br1())->json('discount_total'));
        $this->sell([['product_unit_id' => $kit, 'quantity' => 1, 'discount_percent' => 5]])->assertStatus(422)->assertJsonPath('message', 'Fixed Price Kit can’t be discounted.');

        // Rs off, split by value (box Rs 330 + strip Rs 33): Rs 36.30 = 10%, a pharmacist's limit.
        $pharmacist = $this->makeUser(['pharmacist'], ['BR1']);
        $ph = $this->bearer($pharmacist['token'], $this->branches['BR1']);
        $two = [['product_unit_id' => $this->units['Box'], 'quantity' => 1], ['product_unit_id' => $this->units['Strip'], 'quantity' => 1]];
        $sale = $this->sell($two, ['bill_discount' => ['type' => 'amount', 'value' => 3630]], $ph)->assertCreated();
        $this->assertSame([3630, 32700], [$sale->json('discount_total'), $sale->json('total')]);
        $this->assertSame(['amount', 3630.0], [Sale::find($sale->json('id'))->bill_discount_type, (float) Sale::find($sale->json('id'))->bill_discount_value]);
        $this->assertSame(3300, SaleItem::where('sale_id', $sale->json('id'))->orderBy('id')->value('bill_discount'));
        // 15% of the bill is over the limit → a manager approves the bill discount, then it sells.
        $ref = (string) Str::uuid();
        $over = ['type' => 'percent', 'value' => 15];
        $this->sell($two, ['bill_discount' => $over], $ph)->assertStatus(422);
        $req = $this->postJson('/api/v1/discount-requests', ['client_ref' => $ref, 'items' => $two, 'bill_discount' => $over], $ph)->assertCreated();
        $this->assertSame([5445, 15], [$req->json('discount'), $req->json('discount_percent')]);
        $this->postJson('/api/v1/discount-requests/'.$req->json('id').'/approve', [], $this->br1())->assertOk();
        $this->postJson('/api/v1/sales', ['client_ref' => $ref, 'items' => $two, 'bill_discount' => ['type' => 'percent', 'value' => 20], 'discount_request_id' => $req->json('id')], $ph)->assertStatus(422);
        $this->postJson('/api/v1/sales', ['client_ref' => $ref, 'items' => $two, 'bill_discount' => $over, 'discount_request_id' => $req->json('id')], $ph)->assertCreated()->assertJsonPath('total', 30900);
    }

    public function test_deals_apply_by_themselves(): void
    {
        $strip = fn ($n) => ['product_unit_id' => $this->units['Strip'], 'quantity' => $n];
        $box = fn ($n) => ['product_unit_id' => $this->units['Box'], 'quantity' => $n];
        $quote = fn (array $items) => $this->postJson('/api/v1/sales/quote', ['items' => $items], $this->br1())->assertOk();

        // Buy 2 strips get 1 free (strips only: a box doesn't count).
        $bg = $this->postJson('/api/v1/deals', ['name' => 'Strip 2+1', 'type' => 'buy_get', 'buy_qty' => 2, 'get_qty' => 1, 'items' => [['product_unit_id' => $this->units['Strip']]]], $this->admin())
            ->assertCreated()->assertJsonPath('summary', 'Buy 2 get 1 free')->assertJsonPath('status', 'running');
        $q = $quote([$strip(3)]);
        $this->assertSame([9900, 3300, 6600, 'Strip 2+1'], [$q->json('subtotal'), $q->json('discount_total'), $q->json('total'), $q->json('deals.0.name')]);
        $this->assertStringContainsString('Add 1 more', $quote([$strip(2)])->json('deal_hints.0'));
        $this->assertSame(33000, $quote([$box(1)])->json('total'));
        $this->assertSame(6600, $quote([$strip(7)])->json('lines.0.deal_discount')); // 7 strips: 2 free

        // 10% off the product (every pack), but not on strips the 2+1 already took.
        $this->postJson('/api/v1/deals', ['name' => 'Panadol week', 'type' => 'product_off', 'percent' => 10, 'items' => [['product_unit_id' => $this->units['Box']]]], $this->admin())->assertCreated();
        $this->assertSame(29700, $quote([$box(1)])->json('total'));
        $this->assertSame(3300 + 330, $quote([$strip(4)])->json('discount_total')); // 3 in the 2+1, the 4th at 10% off

        // A bundle: 5 strips for Rs 150 (runs before the others).
        $this->postJson('/api/v1/deals', ['name' => 'Five pack', 'type' => 'bundle', 'amount' => 15000, 'items' => [['product_unit_id' => $this->units['Strip'], 'quantity' => 5]]], $this->admin())->assertCreated();
        $this->assertSame(15000, $quote([$strip(5)])->json('total'));

        // Bill offer: Rs 50 off bills of Rs 500+ (after the other deals); a hint when close.
        $bill = $this->postJson('/api/v1/deals', ['name' => 'Big bill', 'type' => 'bill_off', 'amount' => 5000, 'min_total' => 50000], $this->admin())->assertCreated()->json('id');
        $this->assertSame(29700 + 29700 - 5000, $quote([$box(2)])->json('total'));
        $this->assertContains('Add 1 Strip Panadol 500mg for “Five pack” (Together for Rs 150).', $quote([$strip(4)])->json('deal_hints'));
        $this->assertSame(['Rs 53 more for “Big bill” (Rs 50 off bills of Rs 500 or more).'], $quote([$box(1), $strip(5)])->json('deal_hints'));

        // Sold: the lines keep their deal discount and the sale the deals; a used deal can't be deleted.
        $sale = $this->sell([$box(2), $strip(3)])->assertCreated();
        $this->assertSame(29700 * 2 + 6600 - 5000, $sale->json('total'));
        $this->assertSame(3, SaleDeal::where('sale_id', $sale->json('id'))->count());
        $this->deleteJson("/api/v1/deals/{$bill}", [], $this->admin())->assertStatus(422);
        $this->putJson("/api/v1/deals/{$bill}", ['is_active' => false], $this->admin())->assertOk()->assertJsonPath('status', 'off');
        $this->assertSame(59400, $quote([$box(2)])->json('total'));
        // Not running at another branch / after it ends.
        $this->putJson('/api/v1/deals/'.$bg->json('id'), ['branch_ids' => [$this->branches['BR2']->id]], $this->admin())->assertOk();
        $q = $quote([$strip(3)]);
        $this->assertSame([990, ['Panadol week']], [$q->json('discount_total'), array_column($q->json('deals'), 'name')]);
        $this->postJson('/api/v1/deals', ['name' => 'Bad', 'type' => 'product_off', 'items' => [['product_unit_id' => $this->units['Box']]]], $this->admin())->assertStatus(422);
    }

    public function test_sales_register_lists_every_line(): void
    {
        $sale = $this->sell([['product_unit_id' => $this->units['Strip'], 'quantity' => 2, 'discount_percent' => 10], ['product_unit_id' => $this->units['Box'], 'quantity' => 1]])->assertCreated();
        $today = today()->toDateString();
        $r = $this->getJson("/api/v1/reports/sales-register?from={$today}&to={$today}", $this->br1())->assertOk();
        $this->assertSame([2, 1, 39600, 660, 38940], [$r->json('totals.lines'), $r->json('totals.bills'), $r->json('totals.gross'), $r->json('totals.discount'), $r->json('totals.amount')]);
        $first = $r->json('data.0');
        $this->assertSame([$sale->json('number'), 'Panadol 500mg', 'Strip', 2, 3300, 6600, 660, 5940, 'Cash'], [$first['number'], $first['product'], $first['unit'], $first['quantity'], $first['rate'], $first['gross'], $first['discount'], $first['amount'], $first['payment']]);
        $this->assertSame(0, $this->getJson("/api/v1/reports/sales-register?from={$today}&to={$today}&search=zzz", $this->br1())->json('total'));
        $this->assertSame(2, $this->getJson("/api/v1/reports/sales-register?from={$today}&to={$today}&search=".urlencode($sale->json('number')).'&all=1', $this->br1())->json('total'));
    }

    public function test_sales_register_shows_voids_and_returns_as_minus_rows_on_their_own_day(): void
    {
        $today = today()->toDateString();
        $url = "/api/v1/reports/sales-register?from={$today}&to={$today}";
        // Yesterday's bill, one strip of it returned today: only the return shows today.
        $old = $this->sell([['product_unit_id' => $this->units['Strip'], 'quantity' => 2]])->json();
        Sale::whereKey($old['id'])->update(['created_at' => now()->subDay()]);
        $this->postJson("/api/v1/sales/{$old['id']}/returns", ['items' => [['sale_item_id' => $old['lines'][0]['id'], 'base_qty' => 10]], 'refund_method' => 'cash'], $this->br1())->assertCreated();
        // Today's bill, voided today: its sale row and a minus void row.
        $void = $this->sell([['product_unit_id' => $this->units['Box'], 'quantity' => 1]])->json();
        $this->postJson("/api/v1/sales/{$void['id']}/void-requests", ['reason' => 'Wrong'], $this->br1())->assertCreated()->assertJsonPath('status', 'approved'); // a manager's is approved at once
        $this->sell([['product_unit_id' => $this->units['Strip'], 'quantity' => 1]])->assertCreated(); // 3300

        $r = $this->getJson($url.'&all=1', $this->br1())->assertOk();
        $rows = collect($r->json('data'));
        $this->assertEquals(['return' => 1, 'sale' => 2, 'void' => 1], $rows->countBy('type')->sortKeys()->all());
        $this->assertEqualsCanonicalizing([['sale', 33000], ['sale', 3300], ['void', -33000], ['return', -3300]], $rows->map(fn ($x) => [$x['type'], $x['amount']])->all());
        $ret = $rows->firstWhere('type', 'return');
        $this->assertSame([$old['number'], -1, -3300], [$ret['number'], $ret['quantity'], $ret['gross']]);
        $this->assertSame($void['number'], $rows->firstWhere('type', 'void')['number']);
        $t = $r->json('totals');
        $this->assertSame([36300, -33000, -3300, 0, 1, 1], [$t['sales'], $t['voids'], $t['returns'], $t['amount'], $t['void_bills'], $t['return_count']]);
        $this->assertSame($t['amount'] - $t['cost'], $t['profit']);
        // Paid by method, in separate columns: each bill's payments spread over its lines; voids and refunds minus.
        $this->assertEquals(['cash' => 0], $t['payments']);
        $this->assertSame([['method' => 'cash', 'label' => 'Cash']], $r->json('methods'));
        $this->assertEquals(['cash' => -3300], $ret['payments']);
        $mixed = $this->sell([['product_unit_id' => $this->units['Box'], 'quantity' => 1], ['product_unit_id' => $this->units['Strip'], 'quantity' => 1]],
            ['payments' => [['method' => 'card', 'amount' => 10000, 'reference' => '1'], ['method' => 'cash', 'amount' => 26300]]])->assertCreated()->json('number');
        $lines = collect($this->getJson($url.'&search='.urlencode($mixed), $this->br1())->json('data'));
        $this->assertSame(10000, $lines->sum(fn ($l) => $l['payments']['card'] ?? 0));
        $this->assertSame(26300, $lines->sum(fn ($l) => $l['payments']['cash'] ?? 0));
        $this->assertSame(33000 + 3300, $lines->sum(fn ($l) => array_sum($l['payments'])));
        // One kind only.
        $this->assertSame(1, $this->getJson($url.'&type=return', $this->br1())->json('total'));
    }

    public function test_sales_day_lists_sales_voids_and_returns_separately_with_net_card_and_cash(): void
    {
        $old = $this->sell([['product_unit_id' => $this->units['Strip'], 'quantity' => 2]])->json();
        Sale::whereKey($old['id'])->update(['created_at' => now()->subDay()]);
        $this->postJson("/api/v1/sales/{$old['id']}/returns", ['items' => [['sale_item_id' => $old['lines'][0]['id'], 'base_qty' => 10]], 'refund_method' => 'cash'], $this->br1())->assertCreated();
        $void = $this->sell([['product_unit_id' => $this->units['Box'], 'quantity' => 1]])->json();
        $this->postJson("/api/v1/sales/{$void['id']}/void-requests", ['reason' => 'Wrong'], $this->br1())->assertCreated();
        $this->sell([['product_unit_id' => $this->units['Strip'], 'quantity' => 2]], ['payments' => [['method' => 'card', 'amount' => 6600, 'reference' => '1']]])->assertCreated();

        $d = $this->getJson('/api/v1/sales/day', $this->br1())->assertOk();
        $rows = collect($d->json('rows'));
        $this->assertEquals(['return' => 1, 'sale' => 2, 'void' => 1], $rows->countBy('type')->sortKeys()->all());
        $ret = $rows->firstWhere('type', 'return');
        $this->assertSame([$old['number'], -3300], [$ret['number'], $ret['amount']]);
        $this->assertNotNull($ret['return_number']);
        $t = $d->json('totals');
        $this->assertSame([39600, -33000, -3300, 3300], [$t['sales'], $t['voids'], $t['returns'], $t['net']]);
        $this->assertEquals(['cash' => -3300, 'card' => 6600], $t['payments']);

        // A cashier sees only their own.
        $cashier = $this->makeUser(['cashier'], ['BR1']);
        $this->assertSame([], $this->getJson('/api/v1/sales/day', $this->bearer($cashier['token'], $this->branches['BR1']))->assertOk()->json('rows'));
    }

    public function test_activity_log_notes_reprints_held_bills_contact_changes_discount_requests_and_sign_out(): void
    {
        $logged = fn (string $action) => ActivityLog::where('action', $action)->latest('id')->first();
        $sale = $this->sell([['product_unit_id' => $this->units['Strip'], 'quantity' => 1]])->json();
        $this->postJson("/api/v1/sales/{$sale['id']}/reprint", [], $this->br1())->assertNoContent();
        $this->assertStringContainsString($sale['number'], $logged('sale.reprinted')->description);

        $payload = ['lines' => [['product_unit_id' => $this->units['Box'], 'quantity' => 1]]];
        $a = $this->postJson('/api/v1/held-bills', ['label' => 'Ali', 'payload' => $payload, 'item_count' => 1, 'total' => 33000], $this->br1())->assertCreated()->json('id');
        $b = $this->postJson('/api/v1/held-bills', ['label' => 'Sara', 'payload' => $payload, 'item_count' => 1, 'total' => 33000], $this->br1())->assertCreated()->json('id');
        $this->assertNotNull($logged('held-bill.held'));
        $this->deleteJson("/api/v1/held-bills/{$a}", [], $this->br1())->assertOk();
        $this->deleteJson("/api/v1/held-bills/{$b}?discard=1", [], $this->br1())->assertOk();
        $this->assertStringContainsString('Ali', $logged('held-bill.resumed')->description);
        $this->assertStringContainsString('Sara', $logged('held-bill.discarded')->description);

        $customer = $this->postJson('/api/v1/customers', ['type' => 'corporate', 'name' => 'Acme', 'credit_limit' => 50000], $this->admin())->json('id');
        $contact = $this->postJson("/api/v1/customers/{$customer}/contacts", ['name' => 'Bilal'], $this->admin())->json('contacts.0.id');
        $this->putJson("/api/v1/customers/{$customer}/contacts/{$contact}", ['name' => 'Bilal Khan', 'is_active' => false], $this->admin())->assertOk();
        $c = $logged('customer.contact-updated');
        $this->assertEquals(['Bilal', 'Bilal Khan'], [$c->changes['before']['name'], $c->changes['after']['name']]);

        // A cashier asks for a discount over the limit, then cancels it.
        $cashier = $this->makeUser(['cashier'], ['BR1']);
        $asCashier = $this->bearer($cashier['token'], $this->branches['BR1']);
        $req = $this->postJson('/api/v1/discount-requests', ['client_ref' => (string) Str::uuid(), 'items' => [['product_unit_id' => $this->units['Box'], 'quantity' => 1, 'discount_percent' => 50]]], $asCashier);
        $req->assertCreated();
        $this->assertNotNull($logged('discount-request.requested'));
        $this->postJson("/api/v1/discount-requests/{$req->json('id')}/cancel", [], $asCashier)->assertOk();
        $this->assertNotNull($logged('discount-request.cancelled'));

        $this->postJson('/api/v1/auth/logout', [], $this->br1())->assertNoContent();
        $this->assertNotNull($logged('auth.logout'));
    }

    public function test_returns_need_a_managers_approval(): void
    {
        $cashier = $this->makeUser(['cashier'], ['BR1']);
        $asCashier = $this->bearer($cashier['token'], $this->branches['BR1']);
        $sale = $this->sell([['product_unit_id' => $this->units['Strip'], 'quantity' => 3]], [], $asCashier)->json();
        $line = $sale['lines'][0]['id'];
        $stock = $this->qty($this->batchA);

        // Staff can't return straight away; they ask. Nothing moves yet.
        $this->postJson("/api/v1/sales/{$sale['id']}/returns", ['items' => [['sale_item_id' => $line, 'base_qty' => 10]]], $asCashier)->assertForbidden();
        $this->postJson("/api/v1/sales/{$sale['id']}/return-requests", ['items' => [['sale_item_id' => $line, 'base_qty' => 10]]], $asCashier)->assertUnprocessable(); // reason needed
        $req = $this->postJson("/api/v1/sales/{$sale['id']}/return-requests", ['reason' => 'Wrong strength', 'items' => [['sale_item_id' => $line, 'base_qty' => 10]]], $asCashier)
            ->assertCreated()->assertJsonPath('status', 'pending')->assertJsonPath('amount', 3300)->json('id');
        $this->assertSame($stock, $this->qty($this->batchA));
        $this->postJson("/api/v1/sales/{$sale['id']}/return-requests", ['reason' => 'Again', 'items' => [['sale_item_id' => $line, 'base_qty' => 10]]], $asCashier)->assertUnprocessable();
        $this->assertStringContainsString('waiting for approval', $this->postJson("/api/v1/sales/{$sale['id']}/void-requests", ['reason' => 'Void instead'], $this->br1())->assertUnprocessable()->json('message'));
        $this->postJson("/api/v1/return-requests/{$req}/approve", [], $asCashier)->assertForbidden();
        $todo = collect($this->getJson('/api/v1/todo', $this->br1())->json('items'))->keyBy('key');
        $this->assertSame(1, $todo['returns']['count']);

        // Approved: the return is made in the cashier's name (their drawer pays the cash back).
        $this->postJson("/api/v1/return-requests/{$req}/approve", ['note' => 'OK'], $this->br1())->assertOk()
            ->assertJsonPath('status', 'approved')->assertJsonPath('return.total', 3300)->assertJsonPath('items.0.quantity', 1);
        $this->assertSame($stock + 10, $this->qty($this->batchA));
        $this->assertSame($cashier['id'], SaleReturn::latest('id')->value('user_id'));
        $row = collect($this->getJson('/api/v1/cash-closing', $this->br1())->json('cashiers'))->firstWhere('user_id', $cashier['id']);
        $this->assertSame(3 * 3300 - 3300, $row['expected_cash']);
        $this->postJson("/api/v1/return-requests/{$req}/approve", [], $this->br1())->assertUnprocessable();

        // Rejected and cancelled requests move nothing.
        $r2 = $this->postJson("/api/v1/sales/{$sale['id']}/return-requests", ['reason' => 'More', 'items' => [['sale_item_id' => $line, 'base_qty' => 10]]], $asCashier)->json('id');
        $this->postJson("/api/v1/return-requests/{$r2}/reject", ['note' => 'No'], $this->br1())->assertOk()->assertJsonPath('status', 'rejected');
        $r3 = $this->postJson("/api/v1/sales/{$sale['id']}/return-requests", ['reason' => 'More', 'items' => [['sale_item_id' => $line, 'base_qty' => 10]]], $asCashier)->json('id');
        $this->postJson("/api/v1/return-requests/{$r3}/cancel", [], $asCashier)->assertOk()->assertJsonPath('status', 'cancelled');
        $this->assertSame($stock + 10, $this->qty($this->batchA));
        // The cashier sees their own requests.
        $this->assertSame(3, $this->getJson('/api/v1/return-requests', $asCashier)->json('total'));
    }

    public function test_counter_staff_see_three_days_of_sales_and_reach_older_bills_by_receipt_number(): void
    {
        $cashier = $this->makeUser(['cashier'], ['BR1']);
        $asCashier = $this->bearer($cashier['token'], $this->branches['BR1']);
        $recent = $this->sell([['product_unit_id' => $this->units['Strip'], 'quantity' => 1]], [], $asCashier)->json();
        $old = $this->sell([['product_unit_id' => $this->units['Strip'], 'quantity' => 2]], [], $asCashier)->json();
        Sale::whereKey($recent['id'])->update(['created_at' => now()->subDays(2)]);
        Sale::whereKey($old['id'])->update(['created_at' => now()->subDays(3)]);

        // Their list and day view stop at the day before yesterday.
        $this->assertSame([$recent['number']], collect($this->getJson('/api/v1/sales?from='.today()->subDays(10)->toDateString(), $asCashier)->json('data'))->pluck('number')->all());
        $this->getJson('/api/v1/sales/day?date='.today()->subDays(2)->toDateString(), $asCashier)->assertOk();
        $this->assertStringContainsString('receipt number', $this->getJson('/api/v1/sales/day?date='.today()->subDays(3)->toDateString(), $asCashier)->assertStatus(422)->json('message'));
        $this->getJson("/api/v1/sales/{$recent['id']}", $asCashier)->assertOk();
        $this->getJson("/api/v1/sales/{$old['id']}", $asCashier)->assertForbidden();

        // By receipt number they open any bill of the branch, and ask for a return on it.
        $found = $this->getJson('/api/v1/sales/find?number='.$old['number'], $asCashier)->assertOk()->json();
        $this->postJson("/api/v1/sales/{$old['id']}/return-requests", ['reason' => 'Expired at home', 'items' => [['sale_item_id' => $found['lines'][0]['id'], 'base_qty' => 10]]], $asCashier)->assertCreated();
        $byAdmin = $this->sell([['product_unit_id' => $this->units['Strip'], 'quantity' => 1]])->json('number');
        $this->getJson('/api/v1/sales/find?number='.$byAdmin, $asCashier)->assertOk();

        // Managers see every day.
        $this->getJson("/api/v1/sales/{$old['id']}", $this->br1())->assertOk();
        $this->assertCount(3, $this->getJson('/api/v1/sales?from='.today()->subDays(10)->toDateString(), $this->br1())->json('data'));
    }

    public function test_stock_movement_report_adds_up(): void
    {
        $this->sell([['product_unit_id' => $this->units['Strip'], 'quantity' => 2]])->assertCreated();
        $today = today()->toDateString();
        $r = $this->getJson("/api/v1/reports/stock-movement?from={$today}&to={$today}", $this->br1())->assertOk();
        $row = $r->json('rows.0');
        $this->assertSame([0, 0, 20, 350, 330], [$row['opening'], $row['purchased'], $row['sold'], $row['adjusted'], $row['closing']]);
        // From tomorrow: today's closing is the opening.
        $tomorrow = today()->addDay()->toDateString();
        $row = $this->getJson("/api/v1/reports/stock-movement?from={$tomorrow}&to={$tomorrow}", $this->br1())->json('rows.0');
        $this->assertSame([330, 0, 330], [$row['opening'], $row['sold'], $row['closing']]);
        $this->assertSame([], $this->getJson("/api/v1/reports/stock-movement?from={$today}&to={$today}", $this->admin($this->branches['BR2']))->json('rows'));
    }

    public function test_deals_can_be_packages_picked_at_the_till_or_taken_off_a_bill(): void
    {
        $strip = fn ($n) => ['product_unit_id' => $this->units['Strip'], 'quantity' => $n];
        $quote = fn (array $items, array $deals = []) => $this->postJson('/api/v1/sales/quote', ['items' => $items, 'deals' => $deals], $this->br1())->assertOk();
        $pkg = $this->postJson('/api/v1/deals', ['name' => 'Fever pack', 'type' => 'buy_get', 'auto_apply' => false, 'buy_qty' => 2, 'get_qty' => 1,
            'items' => [['product_unit_id' => $this->units['Strip']]]], $this->admin())->assertCreated()->assertJsonPath('auto_apply', false)->json('id');

        // Not by itself: offered instead; picked → applied.
        $q = $quote([$strip(3)]);
        $this->assertSame([0, [$pkg]], [$q->json('discount_total'), array_column($q->json('available_deals'), 'id')]);
        $this->assertSame(3300, $quote([$strip(3)], ['apply' => [$pkg]])->json('discount_total'));
        $this->assertSame(3300, $this->sell([$strip(3)], ['deals' => ['apply' => [$pkg]]])->assertCreated()->json('discount_total'));

        // Searchable: by its name or its product, with what to put on the bill.
        $found = $this->getJson('/api/v1/pos/search?q=fever', $this->br1())->assertOk()->json('deals.0');
        $this->assertSame(['Fever pack', $this->units['Strip'], 3], [$found['name'], $found['lines'][0]['product_unit_id'], $found['lines'][0]['quantity']]);
        $this->assertSame($pkg, $this->getJson('/api/v1/pos/search?q=panadol', $this->br1())->json('deals.0.id'));

        // An automatic deal can be taken off this bill.
        $auto = $this->postJson('/api/v1/deals', ['name' => 'Strip 10%', 'type' => 'product_off', 'percent' => 10, 'items' => [['product_unit_id' => $this->units['Strip']]]], $this->admin())->json('id');
        $this->assertSame(330, $quote([$strip(1)])->json('discount_total'));
        $q = $quote([$strip(1)], ['skip' => [$auto]]);
        $this->assertSame([0, [$auto]], [$q->json('discount_total'), array_column($q->json('available_deals'), 'id')]);
    }

    public function test_bills_can_be_held_and_picked_up_on_another_till(): void
    {
        $cashier = $this->makeUser(['cashier'], ['BR1']);
        $payload = ['ref' => (string) Str::uuid(), 'lines' => [['unitId' => $this->units['Box'], 'quantity' => 1]], 'patient' => 'Ali'];
        $held = $this->postJson('/api/v1/held-bills', ['label' => 'Ali', 'payload' => $payload, 'item_count' => 1, 'total' => 33000], $this->bearer($cashier['token'], $this->branches['BR1']))->assertCreated();
        $this->postJson('/api/v1/held-bills', ['payload' => ['lines' => []], 'item_count' => 0, 'total' => 0], $this->br1())->assertUnprocessable();
        $list = $this->getJson('/api/v1/held-bills', $this->br1())->assertOk();
        $this->assertSame(['Ali', 'Test User', 1], [$list->json('0.label'), $list->json('0.held_by'), count($list->json())]);
        $this->assertSame([], $this->getJson('/api/v1/held-bills', $this->admin($this->branches['BR2']))->json());
        $this->deleteJson('/api/v1/held-bills/'.$held->json('id'), [], $this->admin($this->branches['BR2']))->assertNotFound();
        $back = $this->deleteJson('/api/v1/held-bills/'.$held->json('id'), [], $this->br1())->assertOk();
        $this->assertEquals($payload, $back->json('payload'));
        $this->assertSame([], $this->getJson('/api/v1/held-bills', $this->br1())->json());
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

    public function test_returning_a_bill_in_parts_gives_back_what_was_paid(): void
    {
        // 3 tablets at Rs 3.30 = Rs 9.90, paid Rs 10.
        $sale = $this->sell([['product_unit_id' => $this->units['Tablet'], 'quantity' => 3]])->assertCreated()->assertJsonPath('total', 1000);
        $item = $sale->json('lines.0.id');
        $back = fn () => $this->postJson("/api/v1/sales/{$sale->json('id')}/returns", ['refund_method' => 'cash', 'items' => [['sale_item_id' => $item, 'base_qty' => 1]]], $this->br1())
            ->assertCreated()->json('total');
        // Rounded on the sale's cash refunds together: Rs 3, Rs 4, Rs 3 — not Rs 3 three times.
        $this->assertSame([300, 400, 300], [$back(), $back(), $back()]);
        $this->assertSame(990, (int) DB::table('sale_return_items')->where('sale_item_id', $item)->sum('amount'));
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
        $this->assertStringContainsString('shift is already closed', $this->postJson("/api/v1/sales/{$today}/void-requests", ['reason' => 'After closing'], $this->br1())->assertStatus(422)->json('message'));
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
        // Nothing since that closing: no second shift to close.
        $this->assertStringContainsString('since it was closed', $this->postJson('/api/v1/cash-closing', ['date' => today()->toDateString(), 'user_id' => $cashier['id'], 'counted_cash' => 1], $this->br1())->assertStatus(422)->json('message'));
        $this->getJson('/api/v1/cash-closing', $asCashier)->assertForbidden();
    }

    public function test_a_drawer_closes_per_shift_and_each_closing_counts_only_what_came_after_the_last(): void
    {
        $this->travelTo(today()->setTime(10, 0));
        $cashier = $this->makeUser(['cashier'], ['BR1']);
        $asCashier = $this->bearer($cashier['token'], $this->branches['BR1']);
        $first = $this->sell([['product_unit_id' => $this->units['Box'], 'quantity' => 1]], [], $asCashier)->assertCreated()->json('id'); // 33000 cash

        $this->travelTo(today()->setTime(14, 0));
        $this->postJson('/api/v1/cash-closing', ['date' => today()->toDateString(), 'user_id' => $cashier['id'], 'counted_cash' => 33000], $this->br1())
            ->assertOk()->assertJsonPath('shift', 1)->assertJsonPath('variance', 0);
        $row = fn () => collect($this->getJson('/api/v1/cash-closing', $this->br1())->assertOk()->json('cashiers'))->firstWhere('user_id', $cashier['id']);
        $this->assertNull($row()['open']);

        // The afternoon: more bills, and a bill from the morning can't be voided any more.
        $this->travelTo(today()->setTime(15, 0));
        $this->sell([['product_unit_id' => $this->units['Strip'], 'quantity' => 1]], [], $asCashier)->assertCreated(); // 3300 cash
        $this->assertStringContainsString('shift is already closed', $this->postJson("/api/v1/sales/{$first}/void-requests", ['reason' => 'Late'], $asCashier)->assertStatus(422)->json('message'));
        $line = $this->getJson("/api/v1/sales/{$first}", $this->br1())->json('lines.0.id');
        $this->postJson("/api/v1/sales/{$first}/returns", ['items' => [['sale_item_id' => $line, 'base_qty' => 10]], 'refund_method' => 'cash'], $this->br1())->assertCreated(); // 3300 back, from the admin's drawer

        $r = $row();
        $this->assertSame([2, 36300, 1], [$r['sales_count'], $r['expected_cash'], count($r['shifts'])]); // whole day
        $this->assertSame([1, 3300], [$r['open']['sales_count'], $r['open']['expected_cash']]); // since 2 PM
        $this->assertFalse($r['shifts'][0]['changed_since_close']);
        // The admin paid the refund out of their own drawer, which nets it off in the total.
        $this->assertSame(0, $this->getJson('/api/v1/cash-closing', $this->br1())->json('totals.open_cash'));

        $this->travelTo(today()->setTime(18, 0));
        $this->postJson('/api/v1/cash-closing', ['date' => today()->toDateString(), 'user_id' => $cashier['id'], 'counted_cash' => 3000], $this->br1())
            ->assertOk()->assertJsonPath('shift', 2)->assertJsonPath('expected_cash', 3300)->assertJsonPath('variance', -300);
        $r = $row();
        $this->assertNull($r['open']);
        $this->assertSame([[1, 33000, 0], [2, 3300, -300]], collect($r['shifts'])->map(fn ($s) => [$s['shift'], $s['expected_cash'], $s['variance']])->all());

        $d = collect($this->getJson('/api/v1/reports/day-end', $this->br1())->assertOk()->json('drawers'))->firstWhere('user_id', $cashier['id']);
        $this->assertSame([true, 2, 36300, 36000, -300, 0], [$d['closed'], $d['shifts'], $d['expected_cash'], $d['counted_cash'], $d['variance'], $d['open_expected_cash']]);
    }

    public function test_closing_counts_notes_checks_card_slips_prints_a_slip_and_old_drawers_are_flagged(): void
    {
        $date = today()->toDateString();
        // Yesterday: a bill nobody counted.
        $old = $this->sell([['product_unit_id' => $this->units['Strip'], 'quantity' => 1]])->json('id');
        Sale::whereKey($old)->update(['created_at' => now()->subDay()]);
        $flag = $this->getJson('/api/v1/cash-closing/uncounted', $this->br1())->assertOk();
        $this->assertSame([today()->subDay()->toDateString(), 3300, 0], [$flag->json('days.0.date'), $flag->json('days.0.drawers.0.expected_cash'), $flag->json('days.0.drawers.0.shifts')]);

        $this->sell([['product_unit_id' => $this->units['Box'], 'quantity' => 1]])->assertCreated(); // 33000 cash
        $this->sell([['product_unit_id' => $this->units['Strip'], 'quantity' => 2]], ['payments' => [['method' => 'card', 'amount' => 6600, 'reference' => '1234']]])->assertCreated();
        $row = collect($this->getJson('/api/v1/cash-closing', $this->br1())->json('cashiers'))->firstWhere('user_id', $this->admin->id);
        $this->assertSame([1, 6600], [$row['open']['card_count'], $row['open']['card_amount']]);

        // Notes that aren't notes, or a total that doesn't match them, are refused.
        $base = ['date' => $date, 'user_id' => $this->admin->id];
        $this->postJson('/api/v1/cash-closing', [...$base, 'denominations' => ['3' => 1]], $this->br1())->assertStatus(422);
        $this->postJson('/api/v1/cash-closing', [...$base, 'denominations' => ['100' => 1], 'counted_cash' => 999], $this->br1())->assertStatus(422);

        // Rs 5,000 float + Rs 330 takings, counted in notes: Rs 10 short. The terminal settled Rs 60, not Rs 66.
        $this->postJson('/api/v1/cash-closing', [...$base, 'denominations' => ['5000' => 1, '100' => 3, '20' => 1, '10' => 0], 'opening_float' => 500000,
            'card_slips' => 1, 'card_settled' => 6000], $this->br1())
            ->assertOk()->assertJsonPath('variance', -1000)->assertJsonPath('card_variance', -600);
        $shift = collect($this->getJson('/api/v1/cash-closing', $this->br1())->json('cashiers'))->firstWhere('user_id', $this->admin->id)['shifts'][0];
        $this->assertSame([532000, 1, 6000, -600], [$shift['counted_cash'], $shift['card_slips'], $shift['card_settled'], $shift['card_variance']]);
        $this->assertEquals(['5000' => 1, '100' => 3, '20' => 1], $shift['denominations']);

        $slip = $this->getJson("/api/v1/cash-closings/{$shift['id']}/slip", $this->br1())->assertOk();
        $rows = collect($slip->json('rows'))->mapWithKeys(fn ($r) => [$r['left'] => $r['right']]);
        $this->assertSame(['Rs.330', 'Short Rs.10', 'Rs.5,000', 'Rs.60', 'Short Rs.6'], [$rows['Cash expected'], $rows['Difference'], $rows['5000 x 1'], $rows['Settlement report'], $rows['Card difference']]);
        $this->assertNotNull($slip->json('settings.paper_width'));
    }

    public function test_home_checklist_lists_what_needs_doing_for_what_the_user_may_do(): void
    {
        $cashier = $this->makeUser(['cashier'], ['BR1']);
        $asCashier = $this->bearer($cashier['token'], $this->branches['BR1']);
        $old = $this->sell([['product_unit_id' => $this->units['Strip'], 'quantity' => 1]], [], $asCashier)->json('id');
        Sale::whereKey($old)->update(['created_at' => now()->subDay()]);
        $today = $this->sell([['product_unit_id' => $this->units['Strip'], 'quantity' => 1]], [], $asCashier)->json('id');
        $this->postJson("/api/v1/sales/{$today}/void-requests", ['reason' => 'Wrong item'], $asCashier)->assertCreated();

        $items = collect($this->getJson('/api/v1/todo', $this->br1())->assertOk()->json('items'))->keyBy('key');
        $this->assertSame([1, 'bad', '/cash-closing?date='.today()->subDay()->toDateString()], [$items['drawers']['count'], $items['drawers']['tone'], $items['drawers']['to']]);
        $this->assertSame(1, $items['voids']['count']);
        $this->assertSame('drawers', $items->keys()->first()); // most urgent first

        // A cashier can't count drawers or approve voids: nothing of that for them.
        $mine = collect($this->getJson('/api/v1/todo', $asCashier)->assertOk()->json('items'))->pluck('key');
        $this->assertNotContains('drawers', $mine);
        $this->assertNotContains('voids', $mine);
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
