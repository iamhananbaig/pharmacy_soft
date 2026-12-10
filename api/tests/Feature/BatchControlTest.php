<?php

namespace Tests\Feature;

use App\Models\Batch;
use App\Models\PriceList;
use App\Models\SaleItem;
use App\Models\StockAdjustment;
use App\Support\Barcode;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Batch stickers (the till knows which box was sold) and shelf counts of near-expiry stock. */
class BatchControlTest extends TestCase
{
    private int $productId;

    /** @var array<string, int> */
    private array $units;

    private int $batchA; // expires first

    private int $batchB;

    protected function setUp(): void
    {
        parent::setUp();
        $p = $this->postJson('/api/v1/products', [
            'name' => 'Panadol', 'strength' => '500mg', 'dosage_form' => 'tablet',
            'units' => [
                ['name' => 'Tablet', 'multiplier' => 1],
                ['name' => 'Strip', 'multiplier' => 10],
                ['name' => 'Box', 'multiplier' => 100, 'is_purchase_unit' => true, 'barcodes' => ['4006381333931']],
            ],
        ], $this->admin())->assertCreated()->json();
        $this->productId = $p['id'];
        $this->units = array_column($p['units'], 'id', 'name');
        $this->putJson('/api/v1/price-lists/'.PriceList::main()->id.'/items', ['items' => [['product_unit_id' => $this->units['Box'], 'price' => 33000]]], $this->admin())->assertOk();

        $id = $this->postJson('/api/v1/stock-imports', ['name' => 'Opening', 'rows' => [
            ['code' => 'P00001', 'unit' => 'Tablet', 'batch_no' => 'A', 'expiry' => today()->addMonths(2)->format('m/Y'), 'quantity' => 150, 'unit_cost' => 250, 'mrp' => 330],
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

    private function sell(array $items)
    {
        return $this->postJson('/api/v1/sales', ['client_ref' => (string) Str::uuid(), 'items' => $items], $this->br1());
    }

    public function test_batch_barcodes_are_their_own_range(): void
    {
        $this->assertSame('2900000000124', Barcode::batch(12));
        $this->assertTrue(Barcode::isEan13(Barcode::batch(987654)));
        $this->assertSame(12, Barcode::batchId('2900000000124'));
        $this->assertSame(12, Barcode::batchId('02900000000124')); // GTIN-14 form from some scanners
        $this->assertNull(Barcode::batchId('2900000000125')); // bad check digit
        $this->assertNull(Barcode::batchId(Barcode::internal(12))); // a product's in-store code
    }

    public function test_stickers_for_stock_on_the_shelf_and_for_a_posted_grn(): void
    {
        $res = $this->getJson('/api/v1/labels/batches?'.http_build_query(['batch_ids' => [$this->batchA, $this->batchB]]), $this->br1())->assertOk();
        $this->assertSame([Barcode::batch($this->batchA), 'Box', 'A', 33000, 2], [$res->json('0.barcode'), $res->json('0.unit_name'), $res->json('0.batch_no'), $res->json('0.price'), $res->json('0.count')]);

        // Rack by rack, for stickering stock already on the shelves.
        $this->getJson('/api/v1/labels/racks', $this->br1())->assertOk()->assertJsonPath('0.rack', null)->assertJsonPath('0.batches', 2);
        $this->putJson('/api/v1/stock/levels', ['items' => [['product_id' => $this->productId, 'rack' => 'A-1']]], $this->br1())->assertOk();
        $this->getJson('/api/v1/labels/racks', $this->br1())->assertJsonPath('0.rack', 'A-1');
        $this->getJson('/api/v1/labels/batches?rack=A-1', $this->br1())->assertOk()->assertJsonCount(2);
        $this->getJson('/api/v1/labels/batches?rack=-', $this->br1())->assertOk()->assertJsonCount(0);
        $this->getJson('/api/v1/labels/batches', $this->br1())->assertStatus(422);

        $supplier = $this->postJson('/api/v1/suppliers', ['name' => 'Muller & Phipps'], $this->admin())->json('id');
        $grn = $this->postJson('/api/v1/grns', ['supplier_id' => $supplier, 'supplier_invoice_no' => 'X1'], $this->br1())->json('id');
        $this->getJson("/api/v1/labels/batches?grn_id={$grn}", $this->br1())->assertStatus(422);
        // GRN numbers run across branches by month (GRN-2612-1); the branch is a tag beside it.
        $this->getJson("/api/v1/grns/{$grn}", $this->br1())->assertJsonPath('number', 'GRN-'.now()->format('ym').'-1')->assertJsonPath('branch.code', 'BR1');
        $this->postJson("/api/v1/grns/{$grn}/items", ['product_id' => $this->productId, 'product_unit_id' => $this->units['Box'], 'quantity' => 3, 'bonus_qty' => 1, 'unit_cost' => 25000, 'batch_no' => 'C', 'expiry' => '12/2029'], $this->br1())->assertCreated();
        $this->postJson("/api/v1/grns/{$grn}/post", [], $this->br1())->assertOk();
        $this->getJson("/api/v1/labels/batches?grn_id={$grn}", $this->br1())->assertOk()
            ->assertJsonCount(1)->assertJsonPath('0.batch_no', 'C')->assertJsonPath('0.count', 4);
    }

    public function test_a_scanned_sticker_sells_that_batch_and_a_sold_out_one_is_remembered(): void
    {
        // The box in hand is batch B, though A expires first.
        $scan = $this->getJson('/api/v1/pos/lookup?code='.Barcode::batch($this->batchB), $this->br1())->assertOk();
        $this->assertSame([$this->units['Box'], $this->batchB, null], [$scan->json('product_unit_id'), $scan->json('batch.id'), $scan->json('sticker.problem')]);
        $this->sell([['product_unit_id' => $this->units['Box'], 'quantity' => 1, 'batch_id' => $this->batchB]])->assertCreated();
        $this->assertSame([150, 100], [Batch::find($this->batchA)->qty_on_hand, Batch::find($this->batchB)->qty_on_hand]);

        // The system sold A out (staff handed over B boxes as A) — then an A box turns up.
        $this->sell([['product_unit_id' => $this->units['Tablet'], 'quantity' => 150, 'batch_id' => $this->batchA]])->assertCreated();
        $scan = $this->getJson('/api/v1/pos/lookup?code='.Barcode::batch($this->batchA), $this->br1())->assertOk();
        $this->assertSame(['none_left', null], [$scan->json('sticker.problem'), $scan->json('batch')]);
        $sale = $this->sell([['product_unit_id' => $this->units['Strip'], 'quantity' => 1, 'scanned_batch_id' => $this->batchA]])->assertCreated();
        $this->assertSame($this->batchA, SaleItem::find($sale->json('lines.0.id'))->scanned_batch_id);
        $this->assertSame(90, Batch::find($this->batchB)->qty_on_hand);

        // That product goes on the count sheet even far from expiry.
        $sheet = $this->getJson('/api/v1/stock/count-sheet?within=0', $this->br1())->assertOk();
        $this->assertSame(['sticker', 1], [$sheet->json('0.reason'), $sheet->json('0.sticker_mismatches')]);

        // Another branch's sticker: not sold from here.
        $this->getJson('/api/v1/pos/lookup?code='.Barcode::batch($this->batchB), $this->admin($this->branches['BR2']))->assertOk()
            ->assertJsonPath('sticker.problem', 'other_branch')->assertJsonPath('batch', null);
    }

    public function test_shelf_count_lists_every_batch_and_spots_the_wrong_batch_sold(): void
    {
        $sheet = $this->getJson('/api/v1/stock/count-sheet?within=90', $this->br1())->assertOk()->assertJsonCount(1);
        $this->assertSame([[$this->batchA, 150], [$this->batchB, 200]], array_map(fn ($b) => [$b['id'], $b['expected']], $sheet->json('0.batches')));
        $this->getJson('/api/v1/stock/count-sheet?within=30', $this->br1())->assertOk()->assertJsonCount(0);

        // All as expected: nothing posted.
        $this->postJson('/api/v1/stock/counts', ['lines' => [
            ['batch_id' => $this->batchA, 'expected' => 150, 'counted' => 150],
        ]], $this->br1())->assertOk()->assertJsonPath('differences', 0)->assertJsonPath('adjustment_id', null);

        // 20 tablets of B went out as A: A has 20 more on the shelf, B 20 fewer.
        $res = $this->postJson('/api/v1/stock/counts', ['lines' => [
            ['batch_id' => $this->batchA, 'expected' => 150, 'counted' => 170],
            ['batch_id' => $this->batchB, 'expected' => 200, 'counted' => 180],
        ]], $this->br1())->assertOk();
        $this->assertSame([2, 20], [$res->json('differences'), $res->json('swapped.0.qty')]);
        $this->assertSame([5000, 5200], [$res->json('value_over'), $res->json('value_short')]);
        $this->assertSame([170, 180], [Batch::find($this->batchA)->qty_on_hand, Batch::find($this->batchB)->qty_on_hand]);
        $this->assertSame('count', StockAdjustment::find($res->json('adjustment_id'))->reason);

        // Sold while counting: the sheet said 170, someone sold 160, the shelf had 0 left
        // over what the sheet said — only what is still there comes out.
        $this->sell([['product_unit_id' => $this->units['Tablet'], 'quantity' => 160, 'batch_id' => $this->batchA]])->assertCreated();
        $this->postJson('/api/v1/stock/counts', ['lines' => [
            ['batch_id' => $this->batchA, 'expected' => 170, 'counted' => 0],
        ]], $this->br1())->assertOk()->assertJsonPath('differences', 1)->assertJsonCount(0, 'swapped');
        $this->assertSame(0, Batch::find($this->batchA)->qty_on_hand);

        $cashier = $this->makeUser(['cashier'], ['BR1']);
        $this->postJson('/api/v1/stock/counts', ['lines' => [['batch_id' => $this->batchB, 'expected' => 180, 'counted' => 180]]], $this->bearer($cashier['token'], $this->branches['BR1']))->assertForbidden();
    }
}
