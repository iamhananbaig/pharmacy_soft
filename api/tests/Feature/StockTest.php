<?php

namespace Tests\Feature;

use App\Models\Batch;
use App\Models\StockMovement;
use Tests\TestCase;

class StockTest extends TestCase
{
    /** @var array{id: int, units: array<string, int>} */
    private array $panadol;

    protected function setUp(): void
    {
        parent::setUp();
        $p = $this->postJson('/api/v1/products', [
            'name' => 'Panadol', 'strength' => '500mg', 'dosage_form' => 'tablet',
            'units' => [
                ['name' => 'Tablet', 'multiplier' => 1],
                ['name' => 'Strip', 'multiplier' => 10],
                ['name' => 'Box', 'multiplier' => 100, 'barcodes' => ['4006381333931']],
            ],
        ], $this->admin())->assertCreated()->json();
        $this->panadol = ['id' => $p['id'], 'units' => array_column($p['units'], 'id', 'name')];
    }

    private function br1(): array
    {
        return $this->admin($this->branches['BR1']);
    }

    /** Posts an opening import of the given rows at BR1 and returns its id. */
    private function opening(array $rows): int
    {
        $id = $this->postJson('/api/v1/stock-imports', ['name' => 'Opening', 'rows' => $rows], $this->br1())->assertCreated()->json('id');
        $this->postJson("/api/v1/stock-imports/{$id}/post", [], $this->br1())->assertOk()->assertJsonPath('status', 'posted');

        return $id;
    }

    private function expiry(int $months): string
    {
        return today()->addMonthsNoOverflow($months)->endOfMonth()->format('m/Y');
    }

    public function test_opening_import_checks_rows_and_posts_batches(): void
    {
        $res = $this->postJson('/api/v1/stock-imports', ['name' => 'Shelf count', 'rows' => [
            ['row' => 2, 'name' => 'Tab. Panadol', 'strength' => '500 mg', 'batch_no' => 'A1', 'expiry' => $this->expiry(12), 'quantity' => 5, 'unit_cost' => 28000, 'mrp' => 33000, 'rack' => 'R1'],
            ['row' => 3, 'code' => '4006381333931', 'batch_no' => 'A2', 'expiry' => $this->expiry(18), 'quantity' => 2, 'unit_cost' => 28500],
            ['row' => 4, 'name' => 'Panadol', 'strength' => '500mg', 'unit' => 'strips', 'batch_no' => 'A1', 'expiry' => $this->expiry(12), 'quantity' => 3, 'unit_cost' => 2800],
            ['row' => 5, 'name' => 'Disprin', 'quantity' => 1],
            ['row' => 6, 'code' => 'P00001', 'batch_no' => 'OLD', 'expiry' => '01/2020', 'quantity' => 1],
            ['row' => 7, 'code' => 'P00001', 'unit' => 'carton', 'quantity' => 'two'],
        ]], $this->br1())->assertCreated()->assertJsonPath('rows', 6)->assertJsonPath('errors', 3);
        $id = $res->json('id');

        $detail = $this->getJson("/api/v1/stock-imports/{$id}", $this->br1())->assertJsonPath('row_count', 6);
        $rows = collect($detail->json('rows.data'))->keyBy('row_no');
        $this->assertSame([], $rows[2]['errors']);
        $this->assertSame(['Box', 100], [$rows[3]['unit']['name'], $rows[3]['unit']['multiplier']]);
        // 3 boxes + 3 loose strips of the same batch: allowed, flagged, added together on post.
        $this->assertSame([], $rows[4]['errors']);
        $this->assertSame(['Same batch also on row 2 — both will be added together.'], $rows[4]['warnings']);
        $this->assertSame('Unknown product “Disprin”.', $rows[5]['errors'][0]);
        $this->assertStringContainsString('Already expired', $rows[6]['errors'][0]);
        $this->assertSame('Unit “carton” not found; use Tablet, Strip, Box.', $rows[7]['errors'][0]);
        $this->assertContains('No cost price — this stock will be valued at Rs 0.', $rows[5]['warnings']);

        $this->postJson("/api/v1/stock-imports/{$id}/post", [], $this->br1())->assertStatus(422)
            ->assertJsonPath('message', '3 row(s) still have errors. Fix or delete them first.');

        // Editing a row keeps the checks; drop the rows with errors.
        $this->putJson("/api/v1/stock-imports/{$id}/rows/{$rows[4]['id']}", ['rack' => 'R1'], $this->br1())->assertOk()
            ->assertJsonPath('errors', [])->assertJsonPath('warnings.0', 'Same batch also on row 2 — both will be added together.');
        foreach ([5, 6, 7] as $n) {
            $this->deleteJson("/api/v1/stock-imports/{$id}/rows/{$rows[$n]['id']}", [], $this->br1())->assertNoContent();
        }
        $this->postJson("/api/v1/stock-imports/{$id}/post", [], $this->br1())->assertOk()
            ->assertJsonPath('base_qty', 730)->assertJsonPath('value', 5 * 28000 + 2 * 28500 + 3 * 2800);

        $this->assertSame(730, (int) Batch::where('product_id', $this->panadol['id'])->sum('qty_on_hand'));
        $a1 = Batch::where('batch_no', 'A1')->first();
        $this->assertSame([530, 280.0], [$a1->qty_on_hand, (float) $a1->unit_cost]); // 500 + 30 tablets, cost per tablet in paisa
        $this->getJson("/api/v1/stock/products/{$this->panadol['id']}", $this->br1())
            ->assertJsonPath('sellable', 730)->assertJsonPath('rack', 'R1')->assertJsonPath('batches.0.batch_no', 'A1')
            ->assertJsonPath('other_branches.0.code', 'BR2')->assertJsonPath('other_branches.0.sellable', 0);
        $this->assertSame(3, StockMovement::where('source', 'opening')->count());

        // Posted imports are frozen.
        $this->postJson("/api/v1/stock-imports/{$id}/rows", ['code' => 'P00001', 'quantity' => 1], $this->br1())->assertStatus(422);
    }

    public function test_reverse_only_while_untouched_and_lock_per_branch(): void
    {
        $id = $this->opening([['code' => 'P00001', 'batch_no' => 'A1', 'expiry' => $this->expiry(12), 'quantity' => 2, 'unit_cost' => 28000]]);
        $this->postJson("/api/v1/stock-imports/{$id}/reverse", [], $this->br1())->assertOk()->assertJsonPath('status', 'reversed');
        $this->assertSame(0, (int) Batch::sum('qty_on_hand'));

        $id = $this->opening([['code' => 'P00001', 'batch_no' => 'A1', 'expiry' => $this->expiry(12), 'quantity' => 2, 'unit_cost' => 28000]]);
        $batch = Batch::first();
        $this->postJson('/api/v1/stock/adjustments', ['reason' => 'damaged', 'items' => [['batch_id' => $batch->id, 'qty' => -1]]], $this->br1())->assertCreated();
        $this->postJson("/api/v1/stock-imports/{$id}/reverse", [], $this->br1())->assertStatus(422);

        // Imports belong to their branch.
        $this->getJson("/api/v1/stock-imports/{$id}", $this->admin($this->branches['BR2']))->assertNotFound();

        $this->putJson('/api/v1/stock-imports/lock', ['locked' => true], $this->br1())->assertOk();
        $this->postJson('/api/v1/stock-imports', ['name' => 'Late', 'rows' => []], $this->br1())->assertStatus(422);
        $this->postJson('/api/v1/stock-imports', ['name' => 'BR2', 'rows' => []], $this->admin($this->branches['BR2']))->assertCreated();
        $this->getJson('/api/v1/stock-imports', $this->br1())->assertJsonPath('locked', true);
    }

    public function test_adjustments_keep_stock_non_negative_and_record_value(): void
    {
        $this->opening([['code' => 'P00001', 'batch_no' => 'A1', 'expiry' => $this->expiry(12), 'quantity' => 1, 'unit_cost' => 28000]]);
        $batch = Batch::first();

        $this->postJson('/api/v1/stock/adjustments', ['reason' => 'lost', 'items' => [['batch_id' => $batch->id, 'qty' => -101]]], $this->br1())
            ->assertStatus(422)->assertJsonPath('message', 'Only 100 left in batch A1 of Panadol 500mg.');
        $this->postJson('/api/v1/stock/adjustments', ['reason' => 'damaged', 'items' => [['batch_id' => $batch->id, 'qty' => 5]]], $this->br1())
            ->assertStatus(422);

        $this->postJson('/api/v1/stock/adjustments', ['reason' => 'correction', 'note' => 'Recount', 'items' => [
            ['batch_id' => $batch->id, 'qty' => -10],
            ['product_id' => $this->panadol['id'], 'qty' => 20, 'batch_no' => 'B7', 'expiry_date' => today()->addYear()->toDateString(), 'unit_cost' => 300],
        ]], $this->br1())->assertCreated()
            ->assertJsonPath('value', -10 * 280 + 20 * 300)
            ->assertJsonPath('lines.0.qty', -10);
        $this->assertSame([90, 20], Batch::orderBy('id')->pluck('qty_on_hand')->all());

        // Found stock in an existing batch averages the cost.
        $this->postJson('/api/v1/stock/adjustments', ['reason' => 'found', 'items' => [
            ['product_id' => $this->panadol['id'], 'qty' => 20, 'batch_no' => 'B7', 'expiry_date' => today()->addYear()->toDateString(), 'unit_cost' => 200],
        ]], $this->br1())->assertCreated();
        $this->assertSame(250.0, (float) Batch::where('batch_no', 'B7')->value('unit_cost'));

        $this->getJson('/api/v1/stock/movements?source=adjustment', $this->br1())->assertJsonPath('total', 3);
        $this->getJson('/api/v1/stock/adjustments', $this->br1())->assertJsonPath('total', 2);
    }

    public function test_expiry_alerts_and_write_off(): void
    {
        $this->opening([
            ['code' => 'P00001', 'batch_no' => 'SOON', 'expiry' => today()->addDays(20)->format('d/m/Y'), 'quantity' => 1, 'unit_cost' => 10000],
            ['code' => 'P00001', 'batch_no' => 'LATER', 'expiry' => $this->expiry(24), 'quantity' => 1, 'unit_cost' => 10000],
        ]);
        $alerts = $this->getJson('/api/v1/stock/alerts', $this->br1())->assertOk()->json();
        $this->assertSame(['batches' => 0, 'value' => 0], $alerts['expired']);
        $this->assertSame([1, 20000], [$alerts['in_stock'], $alerts['value']]); // products in stock; cost of the sellable stock
        $this->assertSame([30, 1, 10000], [$alerts['near_expiry'][0]['days'], $alerts['near_expiry'][0]['batches'], $alerts['near_expiry'][0]['value']]);

        $this->travel(25)->days();
        $this->getJson('/api/v1/stock/alerts', $this->br1())->assertJsonPath('expired.batches', 1)->assertJsonPath('value', 10000);
        $this->getJson("/api/v1/stock/products/{$this->panadol['id']}", $this->br1())->assertJsonPath('sellable', 100)->assertJsonPath('expired_qty', 100);
        $this->getJson('/api/v1/stock/expiry', $this->br1())->assertJsonPath('total', 1)->assertJsonPath('data.0.expired', true);
        $this->getJson('/api/v1/stock?status=expired', $this->br1())->assertJsonPath('total', 1);

        [$soon, $later] = Batch::orderBy('id')->get()->all();
        $this->postJson('/api/v1/stock/write-offs', ['batch_ids' => [$later->id]], $this->br1())->assertStatus(422);
        $this->postJson('/api/v1/stock/write-offs', ['batch_ids' => [$soon->id], 'note' => 'Bin'], $this->br1())
            ->assertCreated()->assertJsonPath('reason', 'expired')->assertJsonPath('value', -10000);
        $this->assertSame(0, $soon->fresh()->qty_on_hand);
        $this->assertSame(1, StockMovement::where('source', 'expiry')->count());
    }

    public function test_levels_low_and_out_of_stock(): void
    {
        $other = $this->postJson('/api/v1/products', ['name' => 'Brufen', 'units' => [['name' => 'Tablet', 'multiplier' => 1]]], $this->admin())->json('id');
        $this->opening([['code' => 'P00001', 'batch_no' => 'A1', 'expiry' => $this->expiry(12), 'quantity' => 1, 'unit_cost' => 28000]]);

        $this->putJson('/api/v1/stock/levels', ['items' => [
            ['code' => '04006381333931', 'min_stock' => 150, 'max_stock' => 400, 'rack' => 'A-3'],
            ['product_id' => $other, 'min_stock' => 10],
            ['code' => 'NOPE', 'min_stock' => 1],
        ]], $this->br1())->assertOk()->assertJsonPath('changed', 2)->assertJsonPath('not_found', ['NOPE']);
        $this->putJson('/api/v1/stock/levels', ['items' => [['product_id' => $other, 'min_stock' => 10, 'max_stock' => 5]]], $this->br1())->assertStatus(422);
        // Spreadsheet levels in boxes are converted to tablets.
        $this->putJson('/api/v1/stock/levels', ['in_purchase_units' => true, 'items' => [['code' => 'P00001', 'min_stock' => 2]]], $this->br1())->assertOk();
        $this->getJson("/api/v1/stock/products/{$this->panadol['id']}", $this->br1())->assertJsonPath('min_stock', 200);
        $this->putJson('/api/v1/stock/levels', ['items' => [['code' => 'P00001', 'min_stock' => 150]]], $this->br1())->assertOk();

        $this->getJson('/api/v1/stock/alerts', $this->br1())->assertJsonPath('low_stock', 1)->assertJsonPath('out_of_stock', 1);
        $this->getJson('/api/v1/stock?status=low', $this->br1())->assertJsonPath('data.0.code', 'P00001')->assertJsonPath('data.0.status', 'low');
        $this->getJson('/api/v1/stock?status=out', $this->br1())->assertJsonPath('data.0.name', 'Brufen');
        // Levels are per branch.
        $this->getJson('/api/v1/stock/alerts', $this->admin($this->branches['BR2']))->assertJsonPath('low_stock', 0)->assertJsonPath('out_of_stock', 0);
    }

    public function test_stock_check_by_gs1_and_permissions(): void
    {
        $this->opening([['code' => 'P00001', 'batch_no' => 'A1', 'expiry' => $this->expiry(12), 'quantity' => 3, 'unit_cost' => 28000]]);
        $cashier = $this->makeUser(['cashier'], ['BR1']);
        $headers = $this->bearer($cashier['token'], $this->branches['BR1']);

        $this->getJson('/api/v1/stock/check?code='.urlencode('(01)04006381333931(17)281231(10)ZZ9'), $headers)->assertOk()
            ->assertJsonPath('product.code', 'P00001')
            ->assertJsonPath('product_unit_id', $this->panadol['units']['Box'])
            ->assertJsonPath('gs1.batch_no', 'ZZ9')
            ->assertJsonPath('sellable', 300)
            ->assertJsonPath('batches.0.unit_cost', null)
            ->assertJsonPath('value', null);
        $this->getJson('/api/v1/stock/check?code=999', $headers)->assertNotFound();
        // An unknown GS1 2D code: the pack's EAN-13, ready for the new-product form.
        $this->getJson('/api/v1/stock/check?code='.urlencode('0106253341410722'."10AB\x1D17271231"), $headers)
            ->assertNotFound()->assertJsonPath('barcode', '6253341410722');
        $this->getJson('/api/v1/stock', $headers)->assertForbidden();
        $this->postJson('/api/v1/stock-imports', ['name' => 'x', 'rows' => []], $headers)->assertForbidden();
        $this->getJson('/api/v1/products/lookup?code='.urlencode('(01)04006381333931(10)Q1'), $this->admin())
            ->assertJsonPath('gs1.batch_no', 'Q1')->assertJsonPath('product_unit_id', $this->panadol['units']['Box']);
    }

    public function test_name_without_strength_matches_when_unambiguous(): void
    {
        $rows = function () {
            $id = $this->postJson('/api/v1/stock-imports', ['name' => 'Name only', 'rows' => [['name' => 'Panadol', 'quantity' => 1]]], $this->br1())->assertCreated()->json('id');

            return $this->getJson("/api/v1/stock-imports/{$id}", $this->br1())->json('rows.data');
        };
        $this->assertSame('Panadol 500mg', $rows()[0]['product']['name']);

        $this->postJson('/api/v1/products', ['name' => 'Panadol Extra', 'units' => [['name' => 'Tablet', 'multiplier' => 1]]], $this->admin())->assertCreated();
        $this->assertStringStartsWith('Several products match “Panadol”', $rows()[0]['errors'][0]);
    }

    public function test_scanned_rows_take_batch_and_expiry_from_gs1(): void
    {
        $id = $this->postJson('/api/v1/stock-imports', ['name' => 'Scan', 'rows' => []], $this->br1())->json('id');
        $this->postJson("/api/v1/stock-imports/{$id}/rows", ['code' => '(01)04006381333931(17)291231(10)SCAN1', 'quantity' => 2], $this->br1())
            ->assertCreated()->assertJsonPath('errors', []);
        $this->getJson("/api/v1/stock-imports/{$id}", $this->br1())
            ->assertJsonPath('rows.data.0.batch_no', 'SCAN1')->assertJsonPath('rows.data.0.expiry_date', '2029-12-31')
            ->assertJsonPath('rows.data.0.unit.name', 'Box');
    }
}
