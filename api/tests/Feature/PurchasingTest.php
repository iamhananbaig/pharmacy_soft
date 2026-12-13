<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Batch;
use App\Models\SupplierProduct;
use Tests\TestCase;

class PurchasingTest extends TestCase
{
    private int $productId;

    /** @var array<string, int> unit name → id */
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
                ['name' => 'Box', 'multiplier' => 100, 'is_purchase_unit' => true, 'barcodes' => ['4006381333931']],
            ],
        ], $this->admin())->assertCreated()->json();
        $this->productId = $p['id'];
        $this->units = array_column($p['units'], 'id', 'name');
        $this->supplierId = $this->postJson('/api/v1/suppliers', ['name' => 'Muller & Phipps', 'payment_terms_days' => 30], $this->admin())->assertCreated()->json('id');
    }

    private function br1(): array
    {
        return $this->admin($this->branches['BR1']);
    }

    private function gs1(string $batch, int $months = 18): string
    {
        return '(01)04006381333931(17)'.today()->addMonthsNoOverflow($months)->format('ym').'00(10)'.$batch;
    }

    /** A posted GRN of 10 boxes @ Rs 280 + bonus, batch A1. @return array the GRN */
    private function receive(int $boxes = 10, int $bonus = 1, string $invoice = 'INV-1'): array
    {
        $grn = $this->postJson('/api/v1/grns', ['supplier_id' => $this->supplierId, 'supplier_invoice_no' => $invoice], $this->br1())->assertCreated()->json();
        $res = $this->postJson("/api/v1/grns/{$grn['id']}/items", ['code' => $this->gs1('A1')], $this->br1())->assertCreated();
        $this->putJson("/api/v1/grns/{$grn['id']}/items/{$res->json('item_id')}", ['quantity' => $boxes, 'bonus_qty' => $bonus, 'unit_cost' => 28000, 'mrp' => 33000], $this->br1())->assertOk();

        return $this->postJson("/api/v1/grns/{$grn['id']}/post", [], $this->br1())->assertOk()->assertJsonPath('status', 'posted')->json();
    }

    public function test_short_list_becomes_purchase_orders_and_counts_as_on_order(): void
    {
        $this->putJson('/api/v1/stock/levels', ['items' => [['product_id' => $this->productId, 'min_stock' => 200]]], $this->br1())->assertOk();

        $items = $this->getJson('/api/v1/purchasing/suggestions', $this->br1())->assertOk()->json('items');
        $this->assertCount(1, $items);
        // Nothing on hand, no max: order up to 2 × min = 400 tablets = 4 boxes.
        $this->assertSame([400, 4, $this->units['Box'], null], [$items[0]['need'], $items[0]['quantity'], $items[0]['product_unit_id'], $items[0]['supplier']]);

        $orders = $this->postJson('/api/v1/purchasing/suggestions/orders', ['lines' => [
            ['product_id' => $this->productId, 'supplier_id' => $this->supplierId, 'quantity' => 4],
        ]], $this->br1())->assertCreated()->json('orders');
        $this->assertCount(1, $orders);
        $this->assertSame(['draft', 'PO-BR1-'.now()->format('ym').'-1'], [$orders[0]['status'], $orders[0]['number']]);

        // The draft order covers it: no longer suggested. Another branch has its own list.
        $this->assertSame([], $this->getJson('/api/v1/purchasing/suggestions', $this->br1())->json('items'));
        $this->getJson("/api/v1/purchase-orders/{$orders[0]['id']}", $this->admin($this->branches['BR2']))->assertNotFound();

        $this->postJson("/api/v1/purchase-orders/{$orders[0]['id']}/send", [], $this->br1())->assertOk()->assertJsonPath('status', 'sent');
        $this->putJson("/api/v1/purchase-orders/{$orders[0]['id']}", ['notes' => 'Urgent'], $this->br1())->assertOk()->assertJsonPath('notes', 'Urgent');
        $this->postJson("/api/v1/purchase-orders/{$orders[0]['id']}/close", [], $this->br1())->assertOk()->assertJsonPath('status', 'cancelled');
        $this->assertCount(1, $this->getJson('/api/v1/purchasing/suggestions', $this->br1())->json('items'));
    }

    public function test_grn_posts_stock_with_bonus_lowering_cost_and_owes_the_supplier(): void
    {
        $grn = $this->postJson('/api/v1/grns', ['supplier_id' => $this->supplierId, 'supplier_invoice_no' => 'INV-1'], $this->br1())->assertCreated()->json();

        // Scanning the GS1 code: batch and expiry come from the pack; a second scan adds 1.
        $first = $this->postJson("/api/v1/grns/{$grn['id']}/items", ['code' => $this->gs1('A1')], $this->br1())->assertCreated();
        $this->assertSame('A1', $first->json('grn.lines.0.batch_no'));
        $this->assertSame('Box', $first->json('grn.lines.0.unit.name'));
        $this->assertContains('Enter the cost (trade price).', $first->json('grn.lines.0.errors'));
        $this->postJson("/api/v1/grns/{$grn['id']}/items", ['code' => $this->gs1('A1')], $this->br1())->assertOk()
            ->assertJsonPath('merged', true)->assertJsonPath('grn.lines.0.quantity', 2);
        $lineId = $first->json('item_id');

        $this->postJson("/api/v1/grns/{$grn['id']}/post", [], $this->br1())->assertStatus(422);

        // 10 boxes at Rs 280 less 2%, 1 box free; Rs 100 invoice discount. (Advance tax goes on the supplier invoice, not the GRN.)
        $detail = $this->putJson("/api/v1/grns/{$grn['id']}/items/{$lineId}", ['quantity' => 10, 'bonus_qty' => 1, 'unit_cost' => 28000, 'discount_percent' => 2, 'mrp' => 33000], $this->br1())->assertOk();
        $this->assertSame([], $detail->json('lines.0.errors'));
        $this->assertSame(274400, $detail->json('subtotal'));
        $this->putJson("/api/v1/grns/{$grn['id']}", ['other_charges' => 1400], $this->br1())->assertStatus(422);
        $this->putJson("/api/v1/grns/{$grn['id']}", ['discount' => 10000, 'other_charges' => 0], $this->br1())->assertOk()->assertJsonPath('total', 264400);

        $posted = $this->postJson("/api/v1/grns/{$grn['id']}/post", [], $this->br1())->assertOk()->assertJsonPath('status', 'posted')->assertJsonPath('total', 264400);
        // Stock cost = (274400 − 10000) / 1100 tablets.
        $this->assertEqualsWithDelta(240.3636, $posted->json('lines.0.base_cost'), 0.0001);

        $batch = Batch::where('product_id', $this->productId)->sole();
        $this->assertSame([1100, 'A1', $this->supplierId], [$batch->qty_on_hand, $batch->batch_no, $batch->supplier_id]);
        $this->assertSame(330.0, (float) $batch->mrp);

        $sp = SupplierProduct::where('product_id', $this->productId)->sole();
        $this->assertSame([280.0, 2.0, true], [(float) $sp->last_cost, (float) $sp->last_discount_percent, $sp->is_preferred]);

        $balances = $this->getJson('/api/v1/supplier-balances', $this->br1())->assertOk();
        $this->assertSame(264400, $balances->json('total'));
        $this->assertSame(0, $balances->json('overdue')); // within the 30-day terms
        $this->assertSame(0, $this->getJson('/api/v1/supplier-balances', $this->admin($this->branches['BR2']))->json('total'));

        // Same invoice again (it came in parts) is a reminder, not a stop; the next GRN suggests the last price.
        $again = $this->postJson('/api/v1/grns', ['supplier_id' => $this->supplierId, 'supplier_invoice_no' => 'INV-1'], $this->br1())->json('id');
        $line = $this->postJson("/api/v1/grns/{$again}/items", ['product_id' => $this->productId, 'quantity' => 1], $this->br1())->assertCreated();
        $this->assertSame([28000, 2], [$line->json('grn.lines.0.unit_cost'), $line->json('grn.lines.0.discount_percent')]);
        $this->assertSame(33000, $line->json('grn.lines.0.mrp'));
        $this->assertSame([], $line->json('grn.errors'));
        $this->assertStringContainsString('also on GRN-'.now()->format('ym').'-1', $line->json('grn.warnings.0'));

        // One delivery, two batches: split the line, then give the new line its batch.
        $lineId = $line->json('grn.lines.0.id');
        $this->putJson("/api/v1/grns/{$again}/items/{$lineId}", ['quantity' => 5, 'batch_no' => 'B1'], $this->br1())->assertOk();
        $split = $this->postJson("/api/v1/grns/{$again}/items/{$lineId}/split", ['quantity' => 2], $this->br1())->assertOk();
        $this->assertSame([3, 2], [$split->json('lines.0.quantity'), $split->json('lines.1.quantity')]);
        $this->assertSame(['B1', '', 28000], [$split->json('lines.0.batch_no'), $split->json('lines.1.batch_no'), $split->json('lines.1.unit_cost')]);
        $this->postJson("/api/v1/grns/{$again}/items/{$lineId}/split", ['quantity' => 3], $this->br1())->assertUnprocessable();

        $history = $this->getJson("/api/v1/stock/products/{$this->productId}/purchases", $this->br1())->assertOk();
        $this->assertSame([10, 1, 'Muller & Phipps'], [$history->json('purchases.0.quantity'), $history->json('purchases.0.bonus_qty'), $history->json('purchases.0.supplier')]);
        $this->assertTrue($history->json('suppliers.0.is_preferred'));
    }

    public function test_goods_can_be_posted_before_the_invoice_arrives(): void
    {
        $id = $this->postJson('/api/v1/grns', ['supplier_id' => $this->supplierId], $this->br1())->assertCreated()->json('id');
        $this->postJson("/api/v1/grns/{$id}/items", ['product_id' => $this->productId, 'quantity' => 2, 'unit_cost' => 28000, 'batch_no' => 'L1', 'expiry' => '12/30'], $this->br1())->assertCreated();
        $this->putJson("/api/v1/grns/{$id}/invoice", ['supplier_invoice_no' => 'X'], $this->br1())->assertStatus(422); // a draft takes it in its header
        $this->postJson("/api/v1/grns/{$id}/post", [], $this->br1())->assertOk()->assertJsonPath('invoice_pending', true);
        $this->assertSame([$id], array_column($this->getJson('/api/v1/grns?status=invoice_pending', $this->br1())->json('data'), 'id'));

        $r = $this->putJson("/api/v1/grns/{$id}/invoice", ['supplier_invoice_no' => ' INV-77 ', 'invoice_date' => today()->toDateString()], $this->br1())->assertOk();
        // The number typed on the GRN is kept for reference; it stays "not invoiced" until the accountant posts the invoice.
        $this->assertSame(['INV-77', true, null], [$r->json('supplier_invoice_no'), $r->json('invoice_pending'), $r->json('notice')]);
        $this->postJson('/api/v1/supplier-invoices', ['grn_id' => $id, 'invoice_no' => 'INV-77', 'invoice_date' => today()->toDateString(), 'amount' => 56000], $this->br1())->assertCreated();
        $this->assertSame([], $this->getJson('/api/v1/grns?status=not_invoiced', $this->br1())->json('data'));
        $this->putJson("/api/v1/grns/{$id}/invoice", ['supplier_invoice_no' => 'INV-77', 'invoice_date' => today()->addDay()->toDateString()], $this->br1())->assertUnprocessable();
    }

    public function test_editing_a_purchase_order_and_deleting_a_draft_grn_are_logged(): void
    {
        $po = $this->postJson('/api/v1/purchase-orders', ['supplier_id' => $this->supplierId, 'items' => [
            ['product_id' => $this->productId, 'quantity' => 10, 'unit_cost' => 28000],
        ]], $this->br1())->assertCreated()->json();
        $this->putJson("/api/v1/purchase-orders/{$po['id']}", ['items' => [['product_id' => $this->productId, 'quantity' => 12, 'unit_cost' => 27000]]], $this->br1())->assertOk();
        $log = ActivityLog::where('action', 'purchase-order.updated')->latest('id')->first();
        $this->assertSame([10, 12], [$log->changes['before']['items'][0]['quantity'], $log->changes['after']['items'][0]['quantity']]);

        $grn = $this->postJson('/api/v1/grns', ['supplier_id' => $this->supplierId, 'supplier_invoice_no' => 'DRAFT-9'], $this->br1())->assertCreated()->json();
        $this->deleteJson("/api/v1/grns/{$grn['id']}", [], $this->br1())->assertNoContent();
        $this->assertStringContainsString('DRAFT-9', ActivityLog::where('action', 'grn.draft-deleted')->latest('id')->value('description'));
    }

    public function test_grn_against_a_purchase_order_receives_in_parts_and_can_be_reversed(): void
    {
        $po = $this->postJson('/api/v1/purchase-orders', ['supplier_id' => $this->supplierId, 'items' => [
            ['product_id' => $this->productId, 'quantity' => 10, 'unit_cost' => 28000],
        ]], $this->br1())->assertCreated()->json();
        $this->postJson("/api/v1/purchase-orders/{$po['id']}/send", [], $this->br1())->assertOk();

        $grn = $this->postJson('/api/v1/grns', ['purchase_order_id' => $po['id'], 'supplier_invoice_no' => 'A-77'], $this->br1())->assertCreated();
        $this->assertSame([10, 28000, null], [$grn->json('lines.0.quantity'), $grn->json('lines.0.unit_cost'), $grn->json('lines.0.expiry_date')]);
        $grnId = $grn->json('id');
        $lineId = $grn->json('lines.0.id');

        // A GS1 scan fills the ordered line's batch and expiry instead of adding a line.
        $this->postJson("/api/v1/grns/{$grnId}/items", ['code' => $this->gs1('B7')], $this->br1())->assertOk()
            ->assertJsonPath('merged', true)->assertJsonCount(1, 'grn.lines')->assertJsonPath('grn.lines.0.batch_no', 'B7');
        $this->putJson("/api/v1/grns/{$grnId}/items/{$lineId}", ['quantity' => 4], $this->br1())->assertOk();
        $this->postJson("/api/v1/grns/{$grnId}/post", [], $this->br1())->assertOk();

        $order = $this->getJson("/api/v1/purchase-orders/{$po['id']}", $this->br1())->assertJsonPath('status', 'partial');
        $this->assertSame([400, 600], [$order->json('lines.0.received_base'), $order->json('lines.0.outstanding_base')]);

        // The next GRN from the order brings only what's still due.
        $next = $this->postJson('/api/v1/grns', ['purchase_order_id' => $po['id']], $this->br1())->assertCreated();
        $this->assertSame(6, $next->json('lines.0.quantity'));
        $this->deleteJson("/api/v1/grns/{$next->json('id')}", [], $this->br1())->assertNoContent();

        $this->postJson("/api/v1/grns/{$grnId}/reverse", ['reason' => 'Wrong invoice'], $this->br1())->assertOk()->assertJsonPath('status', 'reversed');
        $this->assertSame(0, Batch::where('product_id', $this->productId)->sum('qty_on_hand'));
        $this->getJson("/api/v1/purchase-orders/{$po['id']}", $this->br1())->assertJsonPath('status', 'sent')->assertJsonPath('lines.0.received_base', 0);
        $this->assertSame(0, $this->getJson('/api/v1/supplier-balances', $this->br1())->json('total'));
        $this->postJson("/api/v1/grns/{$grnId}/reverse", ['reason' => 'Again'], $this->br1())->assertStatus(422);
    }

    public function test_grn_refuses_expired_stock_and_a_grn_whose_stock_moved_cannot_be_reversed(): void
    {
        $grn = $this->postJson('/api/v1/grns', ['supplier_id' => $this->supplierId], $this->br1())->json('id');
        $res = $this->postJson("/api/v1/grns/{$grn}/items", ['product_id' => $this->productId, 'quantity' => 2, 'unit_cost' => 28000, 'batch_no' => 'OLD', 'expiry' => '01/2020'], $this->br1())->assertCreated();
        $this->assertStringContainsString('Already expired', $res->json('grn.lines.0.errors.0'));
        $this->assertContains('No supplier invoice number — fine if the invoice comes later: post now and add it on the GRN when it arrives.', $res->json('grn.warnings'));
        $this->postJson("/api/v1/grns/{$grn}/items", ['product_id' => $this->productId, 'quantity' => 1, 'expiry' => 'soon'], $this->br1())->assertStatus(422);
        // A tablet's cost typed on a Box line.
        $cheap = $this->postJson("/api/v1/grns/{$grn}/items", ['product_id' => $this->productId, 'product_unit_id' => $this->units['Box'], 'quantity' => 1, 'unit_cost' => 280, 'mrp' => 33000, 'batch_no' => 'C1', 'expiry' => '12/2029'], $this->br1())->assertCreated();
        $this->assertContains('Cost is under a fifth of the MRP — is that the price of one Tablet instead of one Box?', $cheap->json('grn.lines.1.warnings'));
        // An unknown pack: 404 with the EAN-13 to put on a new product, and what the 2D code said.
        $this->postJson("/api/v1/grns/{$grn}/items", ['code' => '(01)08964000000017(17)271200(10)Z9'], $this->br1())->assertNotFound()
            ->assertJsonPath('barcode', '8964000000017')->assertJsonPath('gs1.batch_no', 'Z9');

        $posted = $this->receive();
        $batch = Batch::where('batch_no', 'A1')->sole();
        $this->postJson('/api/v1/stock/adjustments', ['reason' => 'damaged', 'items' => [['batch_id' => $batch->id, 'qty' => -1]]], $this->br1())->assertCreated();
        $this->postJson("/api/v1/grns/{$posted['id']}/reverse", ['reason' => 'Mistake'], $this->br1())->assertStatus(422);
    }

    public function test_purchase_return_payments_and_ledger(): void
    {
        $this->receive(); // owes 280000 for 1100 tablets
        $batch = Batch::where('batch_no', 'A1')->sole();

        // 2 boxes back at what they cost (Rs 254.55 each after the free box).
        $return = $this->postJson('/api/v1/purchase-returns', ['supplier_id' => $this->supplierId, 'reason' => 'damaged', 'items' => [
            ['batch_id' => $batch->id, 'product_unit_id' => $this->units['Box'], 'quantity' => 2],
        ]], $this->br1())->assertCreated();
        $this->assertSame(['PR-BR1-'.now()->format('ym').'-1', 25455, 50910], [$return->json('number'), $return->json('lines.0.unit_price'), $return->json('total')]);
        $this->assertSame(900, $batch->refresh()->qty_on_hand);
        $this->postJson('/api/v1/purchase-returns', ['supplier_id' => $this->supplierId, 'reason' => 'damaged', 'items' => [
            ['batch_id' => $batch->id, 'quantity' => 901],
        ]], $this->br1())->assertStatus(422);

        $payment = $this->postJson('/api/v1/supplier-payments', ['supplier_id' => $this->supplierId, 'amount' => 100000, 'method' => 'cheque', 'reference' => 'CHQ 123'], $this->br1())
            ->assertCreated()->assertJsonPath('number', 'PAY-BR1-'.now()->format('ym').'-1');
        $this->postJson('/api/v1/supplier-ledger', ['supplier_id' => $this->supplierId, 'type' => 'opening', 'amount' => 5000, 'description' => 'Before go-live'], $this->br1())
            ->assertCreated()->assertJsonPath('balance', 280000 - 50910 - 100000 + 5000);
        $this->postJson('/api/v1/supplier-ledger', ['supplier_id' => $this->supplierId, 'type' => 'opening', 'amount' => 5000, 'description' => 'Twice'], $this->br1())->assertStatus(422);

        $this->postJson("/api/v1/supplier-payments/{$payment->json('id')}/void", ['reason' => 'Cheque bounced'], $this->br1())->assertOk();
        $this->postJson("/api/v1/supplier-payments/{$payment->json('id')}/void", ['reason' => 'Again'], $this->br1())->assertStatus(422);

        $ledger = $this->getJson("/api/v1/suppliers/{$this->supplierId}/ledger", $this->br1())->assertOk();
        $this->assertSame(280000 - 50910 + 5000, $ledger->json('balance'));
        $entries = $ledger->json('entries.data');
        $this->assertSame(['payment-void', 'opening', 'payment', 'return', 'grn'], array_column($entries, 'type'));
        $this->assertSame(280000 - 50910 + 5000, $entries[0]['balance_after']);
        $this->assertSame(280000, $entries[4]['balance_after']);
        $this->assertTrue($entries[2]['voided']);
    }

    public function test_permissions(): void
    {
        $cashier = $this->makeUser(['cashier'], ['BR1']);
        $keeper = $this->makeUser(['store-keeper'], ['BR1']);
        $this->getJson('/api/v1/grns', $this->bearer($cashier['token'], $this->branches['BR1']))->assertForbidden();
        $this->postJson('/api/v1/grns', ['supplier_id' => $this->supplierId], $this->bearer($keeper['token'], $this->branches['BR1']))->assertCreated();
        $this->postJson('/api/v1/supplier-payments', ['supplier_id' => $this->supplierId, 'amount' => 100, 'method' => 'cash'], $this->bearer($keeper['token'], $this->branches['BR1']))->assertForbidden();
        $this->getJson('/api/v1/grns', $this->bearer($keeper['token'], $this->branches['BR2']))->assertForbidden();
    }
}
