<?php

namespace Tests\Feature;

use App\Models\Batch;
use App\Models\PriceList;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class ReportsTest extends TestCase
{
    /** @var array<string, int> */
    private array $units;

    private int $productId;

    protected function setUp(): void
    {
        parent::setUp();
        $p = $this->postJson('/api/v1/products', [
            'name' => 'Panadol', 'strength' => '500mg', 'dosage_form' => 'tablet',
            'units' => [['name' => 'Tablet', 'multiplier' => 1], ['name' => 'Strip', 'multiplier' => 10], ['name' => 'Box', 'multiplier' => 100, 'is_purchase_unit' => true]],
        ], $this->admin())->assertCreated()->json();
        $this->productId = $p['id'];
        $this->units = array_column($p['units'], 'id', 'name');
        $this->putJson('/api/v1/price-lists/'.PriceList::main()->id.'/items', ['items' => [['product_unit_id' => $this->units['Box'], 'price' => 33000]]], $this->admin())->assertOk();
        $id = $this->postJson('/api/v1/stock-imports', ['name' => 'Opening', 'rows' => [
            ['code' => 'P00001', 'unit' => 'Tablet', 'batch_no' => 'A', 'expiry' => today()->addMonths(6)->format('m/Y'), 'quantity' => 150, 'unit_cost' => 250, 'mrp' => 330],
            ['code' => 'P00001', 'unit' => 'Tablet', 'batch_no' => 'B', 'expiry' => today()->addMonths(18)->format('m/Y'), 'quantity' => 200, 'unit_cost' => 260, 'mrp' => 330],
        ]], $this->br1())->assertCreated()->json('id');
        $this->postJson("/api/v1/stock-imports/{$id}/post", [], $this->br1())->assertOk();

        // 2 strips + 1 box (Rs 396, cost Rs 300), then one strip comes back.
        $sale = $this->postJson('/api/v1/sales', ['client_ref' => (string) Str::uuid(), 'items' => [
            ['product_unit_id' => $this->units['Strip'], 'quantity' => 2],
            ['product_unit_id' => $this->units['Box'], 'quantity' => 1],
        ]], $this->br1())->assertCreated();
        $this->postJson("/api/v1/sales/{$sale->json('id')}/returns", ['items' => [['sale_item_id' => $sale->json('lines.0.id'), 'base_qty' => 10]]], $this->br1())->assertCreated();
    }

    private function br1(): array
    {
        return $this->admin($this->branches['BR1']);
    }

    private function period(): string
    {
        return 'from='.today()->toDateString().'&to='.today()->toDateString();
    }

    public function test_sales_report_is_net_of_returns_with_profit_at_batch_cost(): void
    {
        $r = $this->getJson('/api/v1/reports/sales?group=product&'.$this->period(), $this->br1())->assertOk();
        $this->assertSame([1, 39600, 3300, 36300, 27500, 8800, 24.2], [
            $r->json('summary.bills'), $r->json('summary.gross'), $r->json('summary.returns'), $r->json('summary.net'),
            $r->json('summary.cost'), $r->json('summary.profit'), $r->json('summary.margin'),
        ]);
        $this->assertSame(['Panadol 500mg', 110, 36300], [$r->json('rows.0.label'), $r->json('rows.0.qty'), $r->json('rows.0.net')]);

        $pay = $this->getJson('/api/v1/reports/sales?group=payment&'.$this->period(), $this->br1())->assertOk();
        $this->assertSame(['cash', 39600, 3300, 36300], [$pay->json('rows.0.method'), $pay->json('rows.0.amount'), $pay->json('rows.0.refunds'), $pay->json('rows.0.net')]);

        foreach (['day', 'category', 'manufacturer', 'cashier', 'customer', 'branch'] as $group) {
            $this->assertSame(36300, $this->getJson("/api/v1/reports/sales?group={$group}&".$this->period(), $this->br1())->assertOk()->json('rows.0.net'), $group);
        }
        // Another branch sold nothing; all branches together = BR1.
        $this->assertSame(0, $this->getJson('/api/v1/reports/sales?group=day&'.$this->period(), $this->admin($this->branches['BR2']))->json('summary.net'));
        $this->assertSame(36300, $this->getJson('/api/v1/reports/sales?group=branch&scope=all&'.$this->period(), $this->admin($this->branches['BR2']))->json('summary.net'));
    }

    public function test_a_return_counts_on_the_day_it_is_entered_and_past_days_stay_as_they_were(): void
    {
        // The sale was yesterday; the strip came back today.
        DB::table('sales')->update(['created_at' => now()->subDay()]);
        $yesterday = today()->subDay()->toDateString();
        $y = $this->getJson("/api/v1/reports/sales?group=day&from={$yesterday}&to={$yesterday}", $this->br1())->assertOk();
        $this->assertSame([1, 39600, 0, 39600, 30000], [$y->json('summary.bills'), $y->json('summary.gross'), $y->json('summary.returns'), $y->json('summary.net'), $y->json('summary.cost')]);

        $t = $this->getJson('/api/v1/reports/sales?group=product&'.$this->period(), $this->br1())->assertOk();
        // Today: no bills, a Rs 33 return and its Rs 25 cost taken back.
        $this->assertSame([0, 0, 3300, -3300, -2500, -800], [$t->json('summary.bills'), $t->json('summary.gross'), $t->json('summary.returns'), $t->json('summary.net'), $t->json('summary.cost'), $t->json('summary.profit')]);
        $this->assertSame(-10, $t->json('rows.0.qty'));

        // Both days together = the old net figure.
        $both = $this->getJson("/api/v1/reports/sales?group=day&from={$yesterday}&to=".today()->toDateString(), $this->br1())->assertOk();
        $this->assertSame([36300, 2], [$both->json('summary.net'), count($both->json('rows'))]);
    }

    public function test_dashboard_stock_and_slow_moving(): void
    {
        $d = $this->getJson('/api/v1/dashboard', $this->br1())->assertOk();
        $this->assertSame([36300, 36300, 8800], [$d->json('today.net'), $d->json('month.net'), $d->json('month.profit')]);
        $this->assertSame('Panadol 500mg', $d->json('top_products.0.label'));
        // A: 150 − 120 + 10 back = 40 at 2.50; B: 200 at 2.60.
        $this->assertSame(40 * 250 + 200 * 260, $d->json('stock.value'));

        $v = $this->getJson('/api/v1/reports/stock-valuation', $this->br1())->assertOk();
        $this->assertSame([240, 62000, 79200, 79200], [$v->json('rows.0.sellable'), $v->json('rows.0.cost_value'), $v->json('rows.0.mrp_value'), $v->json('rows.0.retail_value')]);

        // Stocked today: too new to judge.
        $this->assertSame('new', $this->getJson('/api/v1/reports/slow-moving?days=90', $this->br1())->json('rows.0.status'));
        // Stocked 100 days ago: 240 on hand, 110 sold in 90 days → about 196 days of cover: slow.
        DB::table('stock_movements')->where('source', 'opening')->update(['created_at' => now()->subDays(100)]);
        $s = $this->getJson('/api/v1/reports/slow-moving?days=90', $this->br1())->assertOk();
        $this->assertSame([110, 196, 'slow'], [$s->json('rows.0.sold'), $s->json('rows.0.cover_days'), $s->json('rows.0.status')]);

        $pl = $this->getJson('/api/v1/reports/price-lists', $this->br1())->assertOk();
        $box = collect($pl->json('rows.data'))->firstWhere('unit', 'Box');
        $this->assertSame([33000, 26000, 21.2], [$box['prices'][PriceList::main()->id], $box['cost'], $box['margin']]);
        $this->assertSame(0, $this->getJson('/api/v1/reports/purchases?group=supplier&'.$this->period(), $this->br1())->assertOk()->json('totals.amount'));

        // 2 boxes at Rs 280 less 10% + 1 box free.
        $supplier = $this->postJson('/api/v1/suppliers', ['name' => 'Muller & Phipps'], $this->admin())->json('id');
        $grn = $this->postJson('/api/v1/grns', ['supplier_id' => $supplier, 'supplier_invoice_no' => 'X1'], $this->br1())->json('id');
        $this->postJson("/api/v1/grns/{$grn}/items", ['product_id' => $this->productId, 'quantity' => 2, 'bonus_qty' => 1, 'unit_cost' => 28000, 'discount_percent' => 10, 'batch_no' => 'C', 'expiry' => '12/2029'], $this->br1())->assertCreated();
        $this->postJson("/api/v1/grns/{$grn}/post", [], $this->br1())->assertOk();
        $p = $this->getJson('/api/v1/reports/purchases?group=supplier&'.$this->period(), $this->br1())->assertOk();
        $this->assertSame(['Muller & Phipps', 50400, 28000, 300, 100], [$p->json('rows.0.label'), $p->json('rows.0.amount'), $p->json('rows.0.bonus_value'), $p->json('rows.0.qty'), $p->json('rows.0.bonus_qty')]);
        $this->assertSame(300, $this->getJson('/api/v1/reports/purchases?group=product&'.$this->period(), $this->br1())->json('rows.0.qty'));

        // Received yesterday, reversed today: yesterday keeps it, today shows it taken off.
        DB::table('grns')->where('id', $grn)->update(['invoice_date' => today()->subDay()->toDateString()]);
        $this->postJson("/api/v1/grns/{$grn}/reverse", ['reason' => 'Wrong supplier'], $this->br1())->assertOk();
        $yesterday = today()->subDay()->toDateString();
        $this->assertSame(50400, $this->getJson("/api/v1/reports/purchases?group=supplier&from={$yesterday}&to={$yesterday}", $this->br1())->json('totals.amount'));
        $this->assertSame(-50400, $this->getJson('/api/v1/reports/purchases?group=supplier&'.$this->period(), $this->br1())->json('totals.amount'));
    }

    public function test_branch_filter_picks_one_branch_or_several_combined(): void
    {
        [$br1, $br2] = [$this->branches['BR1']->id, $this->branches['BR2']->id];
        $sales = fn (string $q, ?array $h = null) => $this->getJson("/api/v1/reports/sales?{$q}&".$this->period(), $h ?? $this->admin($this->branches['BR2']));

        $this->assertSame(36300, $sales("group=day&branches={$br1}")->assertOk()->json('summary.net'));
        $this->assertSame(0, $sales("group=day&branches={$br2}")->json('summary.net'));
        $both = $sales("group=branch&branches={$br1},{$br2}")->assertOk();
        $this->assertSame([36300, 1], [$both->json('summary.net'), count($both->json('rows'))]);
        $this->assertSame(36300, $sales('group=day&branches=all')->json('summary.net'));
        $sales('group=day&branches=1,x')->assertStatus(422);

        // Stock and purchases split by branch, each branch at its own prices.
        $v = $this->getJson('/api/v1/reports/stock-valuation?group=branch&branches=all', $this->br1())->assertOk();
        $this->assertSame(['BR1', 62000, 79200], [$v->json('rows.0.code'), $v->json('rows.0.cost_value'), $v->json('rows.0.retail_value')]);
        $this->getJson('/api/v1/reports/purchases?group=branch&branches=all&'.$this->period(), $this->br1())->assertOk();

        // A manager sees only their own branch.
        $manager = $this->makeUser(['branch-manager'], ['BR1']);
        $h = $this->bearer($manager['token'], $this->branches['BR1']);
        $this->assertSame(['BR1'], array_column($this->getJson('/api/v1/reports/branches', $h)->assertOk()->json('branches'), 'code'));
        $this->assertSame(36300, $sales("group=day&branches={$br1}", $h)->assertOk()->json('summary.net'));
        $sales("group=day&branches={$br2}", $h)->assertForbidden();
        $sales("group=day&branches={$br1},{$br2}", $h)->assertForbidden();
        $sales('group=day&branches=all', $h)->assertForbidden();
        $this->assertGreaterThan(1, count($this->getJson('/api/v1/reports/branches', $this->br1())->json('branches')));
    }

    public function test_day_end_summary(): void
    {
        $d = $this->getJson('/api/v1/reports/day-end', $this->br1())->assertOk();
        $this->assertSame([true, 1, 39600, 3300, 36300, 8800, 1], [
            $d->json('is_today'), $d->json('sales.bills'), $d->json('sales.gross'), $d->json('sales.returns'), $d->json('sales.net'), $d->json('sales.profit'), $d->json('sales.returns_count'),
        ]);
        $this->assertSame(['cash', 36300], [$d->json('payments.0.method'), $d->json('payments.0.net')]);
        // One drawer, not counted yet: Rs 396 taken, Rs 33 paid back.
        $this->assertSame([36300, 1, 0, 36300], [$d->json('cash.expected'), $d->json('cash.drawers'), $d->json('cash.closed'), $d->json('cash.not_counted')]);
        $this->assertSame([false, 36300], [$d->json('drawers.0.closed'), $d->json('drawers.0.expected_cash')]);
        $this->assertSame([0, 0], [$d->json('purchases.received_count'), $d->json('stock.adjustments')]);
        $this->assertSame([], $d->json('by_branch'));

        // Counted Rs 1,000 float + Rs 360: Rs 3 short.
        $this->postJson('/api/v1/cash-closing', ['date' => today()->toDateString(), 'user_id' => $d->json('drawers.0.user_id'), 'counted_cash' => 136000, 'opening_float' => 100000], $this->br1())->assertOk();
        $d = $this->getJson('/api/v1/reports/day-end', $this->br1())->assertOk();
        $this->assertSame([1, 136000, -300, 0], [$d->json('cash.closed'), $d->json('cash.counted'), $d->json('cash.variance'), $d->json('cash.not_counted')]);

        // All branches: one row each.
        $all = $this->getJson('/api/v1/reports/day-end?branches=all', $this->br1())->assertOk();
        $this->assertSame(36300, $all->json('sales.net'));
        $this->assertSame(36300, collect($all->json('by_branch'))->firstWhere('code', 'BR1')['net']);

        // Yesterday was empty; tomorrow can't be asked for.
        $this->assertSame(0, $this->getJson('/api/v1/reports/day-end?date='.today()->subDay()->toDateString(), $this->br1())->json('sales.net'));
        $this->getJson('/api/v1/reports/day-end?date='.today()->addDay()->toDateString(), $this->br1())->assertStatus(422);

        // Without cost permission there's no profit or stock loss; cashiers can't see it.
        $cashier = $this->makeUser(['cashier'], ['BR1']);
        $this->getJson('/api/v1/reports/day-end', $this->bearer($cashier['token'], $this->branches['BR1']))->assertForbidden();
    }

    public function test_permissions(): void
    {
        $manager = $this->makeUser(['branch-manager'], ['BR1']);
        $cashier = $this->makeUser(['cashier'], ['BR1']);
        $this->getJson('/api/v1/dashboard', $this->bearer($cashier['token'], $this->branches['BR1']))->assertForbidden();
        $this->getJson('/api/v1/dashboard', $this->bearer($manager['token'], $this->branches['BR1']))->assertOk();
        $this->getJson('/api/v1/dashboard?scope=all', $this->bearer($manager['token'], $this->branches['BR1']))->assertForbidden();
        $this->assertNotNull(Batch::first());
    }
}
