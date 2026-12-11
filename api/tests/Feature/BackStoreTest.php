<?php

namespace Tests\Feature;

use App\Models\Batch;
use App\Models\PriceList;
use App\Support\Barcode;
use Illuminate\Support\Str;
use Tests\TestCase;

/** A branch with a back store: goods received go there, the till sells from the shelf first. */
class BackStoreTest extends TestCase
{
    private int $productId;

    /** @var array<string, int> */
    private array $units;

    private int $supplierId;

    protected function setUp(): void
    {
        parent::setUp();
        $p = $this->postJson('/api/v1/products', [
            'name' => 'Panadol', 'strength' => '500mg', 'dosage_form' => 'tablet',
            'units' => [
                ['name' => 'Tablet', 'multiplier' => 1],
                ['name' => 'Strip', 'multiplier' => 10],
                ['name' => 'Box', 'multiplier' => 100, 'is_purchase_unit' => true],
            ],
        ], $this->admin())->assertCreated()->json();
        $this->productId = $p['id'];
        $this->units = array_column($p['units'], 'id', 'name');
        $this->putJson('/api/v1/price-lists/'.PriceList::main()->id.'/items', ['items' => [['product_unit_id' => $this->units['Box'], 'price' => 33000]]], $this->admin())->assertOk();
        $this->supplierId = $this->postJson('/api/v1/suppliers', ['name' => 'Muller & Phipps'], $this->admin())->json('id');
        $this->putJson("/api/v1/branches/{$this->branches['BR1']->id}", ['has_back_store' => true], $this->admin())->assertOk()->assertJsonPath('has_back_store', true);
    }

    private function br1(): array
    {
        return $this->admin($this->branches['BR1']);
    }

    /** Posts a GRN of `$boxes` boxes of batch `$batchNo`; returns the GRN id. */
    private function receive(int $boxes, string $batchNo, string $expiry, bool $toShelf = false): int
    {
        $grn = $this->postJson('/api/v1/grns', ['supplier_id' => $this->supplierId, 'supplier_invoice_no' => Str::random(6)], $this->br1())->json('id');
        if ($toShelf) {
            $this->putJson("/api/v1/grns/{$grn}", ['to_shelf' => true], $this->br1())->assertOk();
        }
        $this->postJson("/api/v1/grns/{$grn}/items", ['product_id' => $this->productId, 'product_unit_id' => $this->units['Box'], 'quantity' => $boxes, 'unit_cost' => 25000, 'batch_no' => $batchNo, 'expiry' => $expiry], $this->br1())->assertCreated();
        $this->postJson("/api/v1/grns/{$grn}/post", [], $this->br1())->assertOk();

        return $grn;
    }

    private function batch(string $no): Batch
    {
        return Batch::where('batch_no', $no)->sole();
    }

    private function sell(int $tablets)
    {
        return $this->postJson('/api/v1/sales', ['client_ref' => (string) Str::uuid(), 'items' => [['product_unit_id' => $this->units['Tablet'], 'quantity' => $tablets]]], $this->br1());
    }

    public function test_received_goods_go_to_the_back_store_and_the_till_sells_the_shelf_first(): void
    {
        $this->receive(3, 'A', '12/2028');
        $this->assertSame([300, 300], [$this->batch('A')->qty_on_hand, $this->batch('A')->reserve_qty]);
        $this->getJson('/api/v1/stock?search=Panadol', $this->br1())->assertJsonPath('data.0.in_reserve', 300);

        // Nothing on the shelf yet: the till still sells, and says where it came from.
        $this->postJson('/api/v1/sales/quote', ['items' => [['product_unit_id' => $this->units['Strip'], 'quantity' => 1]]], $this->br1())
            ->assertJsonPath('lines.0.warnings.0', '1 Strip from the back store — bring it to the shelf.');
        $this->sell(10)->assertCreated();
        $this->assertSame([290, 290], [$this->batch('A')->qty_on_hand, $this->batch('A')->reserve_qty]);

        // On the refill list (shelf empty), one box suggested; move it.
        $refill = $this->getJson('/api/v1/stock/refill', $this->br1())->assertOk();
        $this->assertSame(['empty', [['batch_id' => $this->batch('A')->id, 'qty' => 100]]], [$refill->json('0.reason'), $refill->json('0.suggest')]);
        $this->postJson('/api/v1/stock/moves', ['to' => 'shelf', 'items' => [['batch_id' => $this->batch('A')->id, 'qty' => 100]]], $this->br1())->assertOk()->assertJsonPath('moved', 100);
        $this->postJson('/api/v1/stock/moves', ['to' => 'shelf', 'items' => [['batch_id' => $this->batch('A')->id, 'qty' => 500]]], $this->br1())->assertStatus(422);
        $this->getJson('/api/v1/stock/refill', $this->br1())->assertJsonCount(0);

        // Now the shelf is used first; the back store stays as it is.
        $this->sell(30)->assertCreated();
        $this->assertSame([260, 190], [$this->batch('A')->qty_on_hand, $this->batch('A')->reserve_qty]);

        // A shelf minimum of 1 box puts it back on the list once the shelf runs low.
        $this->putJson('/api/v1/stock/levels', ['items' => [['product_id' => $this->productId, 'shelf_min' => 100]]], $this->br1())->assertOk();
        $this->assertSame('low', $this->getJson('/api/v1/stock/refill', $this->br1())->json('0.reason'));

        // The back store can't be turned off while it holds stock.
        $this->putJson("/api/v1/branches/{$this->branches['BR1']->id}", ['has_back_store' => false], $this->admin())->assertStatus(422);
    }

    public function test_straight_to_shelf_grns_older_batches_in_store_and_reversal_after_a_move(): void
    {
        $this->receive(1, 'NEW', '12/2029', toShelf: true);
        $this->assertSame(0, $this->batch('NEW')->reserve_qty);
        $grn = $this->receive(2, 'OLD', '06/2028');

        // The older batch sits in the back store while the shelf has the newer one: bring out a
        // shelf's worth (the 1 box the shelf holds), not the whole delivery.
        $refill = $this->getJson('/api/v1/stock/refill', $this->br1())->assertOk();
        $this->assertSame(['older_in_store', [['batch_id' => $this->batch('OLD')->id, 'qty' => 100]]], [$refill->json('0.reason'), $refill->json('0.suggest')]);

        // Moving it doesn't stop the GRN being reversed; the reversal takes it from wherever it is.
        $this->postJson('/api/v1/stock/moves', ['to' => 'shelf', 'items' => [['batch_id' => $this->batch('OLD')->id, 'qty' => 50]]], $this->br1())->assertOk();
        $this->postJson("/api/v1/grns/{$grn}/reverse", ['reason' => 'Wrong supplier'], $this->br1())->assertOk();
        $this->assertSame([0, 0], [$this->batch('OLD')->qty_on_hand, $this->batch('OLD')->reserve_qty]);
    }

    public function test_back_store_and_shelf_are_counted_separately(): void
    {
        $this->receive(2, 'A', '03/2027');
        $this->postJson('/api/v1/stock/moves', ['to' => 'shelf', 'items' => [['batch_id' => $this->batch('A')->id, 'qty' => 50]]], $this->br1())->assertOk();
        $sheet = $this->getJson('/api/v1/stock/count-sheet?within=365', $this->br1())->assertOk();
        $this->assertSame([50, 150], [$sheet->json('0.batches.0.expected_shelf'), $sheet->json('0.batches.0.expected_reserve')]);

        $id = $this->batch('A')->id;
        $this->postJson('/api/v1/stock/counts', ['lines' => [
            ['batch_id' => $id, 'location' => 'store', 'expected' => 150, 'counted' => 140],
            ['batch_id' => $id, 'location' => 'shelf', 'expected' => 50, 'counted' => 50],
        ]], $this->br1())->assertOk()->assertJsonPath('differences', 1)->assertJsonPath('lines.0.location', 'store');
        $this->assertSame([190, 140], [$this->batch('A')->qty_on_hand, $this->batch('A')->reserve_qty]);

        // A branch without a back store refuses moves.
        $this->postJson('/api/v1/stock/moves', ['to' => 'shelf', 'items' => [['batch_id' => $id, 'qty' => 1]]], $this->admin($this->branches['BR2']))->assertStatus(422);
    }

    public function test_one_move_list_moves_several_batches_and_a_sticker_scan_names_its_batch(): void
    {
        $this->receive(2, 'A', '12/2028');
        $this->receive(3, 'B', '06/2029');
        [$a, $b] = [$this->batch('A'), $this->batch('B')];

        $this->getJson('/api/v1/stock/check?code='.Barcode::batch($b->id), $this->br1())->assertOk()->assertJsonPath('batch_id', $b->id);
        $this->getJson("/api/v1/stock/check?product_id={$this->productId}", $this->br1())->assertOk()->assertJsonPath('batch_id', null);

        $this->postJson('/api/v1/stock/moves', ['to' => 'shelf', 'items' => [['batch_id' => $a->id, 'qty' => 100], ['batch_id' => $b->id, 'qty' => 30]]], $this->br1())
            ->assertOk()->assertJson(['moved' => 130, 'lines' => 2]);
        $this->assertSame([100, 270], [$a->fresh()->reserve_qty, $b->fresh()->reserve_qty]);

        // Too much on one line: nothing moves.
        $this->postJson('/api/v1/stock/moves', ['to' => 'shelf', 'items' => [['batch_id' => $a->id, 'qty' => 50], ['batch_id' => $b->id, 'qty' => 999]]], $this->br1())->assertStatus(422);
        $this->assertSame([100, 270], [$a->fresh()->reserve_qty, $b->fresh()->reserve_qty]);
    }
}
