<?php

namespace Tests\Feature;

use App\Models\Batch;
use App\Models\Grn;
use App\Models\JournalEntry;
use App\Models\PriceList;
use App\Models\Sale;
use App\Support\AccountsConfig;
use Illuminate\Support\Str;
use Tests\TestCase;

/** GRNs, returns and stock changes wait for the accountant: listed with their voucher, posted on the document's date. */
class VouchersToPostTest extends TestCase
{
    private array $units;

    private int $supplierId;

    private int $productId;

    protected function setUp(): void
    {
        parent::setUp();
        AccountsConfig::put(['stock_vouchers' => 'review', 'stock_vouchers_since' => now()->subMinute()->toDateTimeString()]);
        $p = $this->postJson('/api/v1/products', [
            'name' => 'Panadol', 'strength' => '500mg', 'dosage_form' => 'tablet', 'tax_rate' => 0,
            'units' => [['name' => 'Tablet', 'multiplier' => 1], ['name' => 'Box', 'multiplier' => 100, 'is_purchase_unit' => true]],
        ], $this->admin())->assertCreated()->json();
        $this->productId = $p['id'];
        $this->units = array_column($p['units'], 'id', 'name');
        $this->supplierId = $this->postJson('/api/v1/suppliers', ['name' => 'Muller & Phipps'], $this->admin())->json('id');
        $this->putJson('/api/v1/accounts/settings', ['start_date' => today()->subMonths(2)->startOfMonth()->toDateString()], $this->admin())->assertOk();
    }

    private function br1(): array
    {
        return $this->admin($this->branches['BR1']);
    }

    private function receive(int $boxes, int $cost, ?string $invoiceDate = null): int
    {
        $grn = $this->postJson('/api/v1/grns', ['supplier_id' => $this->supplierId, 'supplier_invoice_no' => Str::random(6),
            ...($invoiceDate ? ['invoice_date' => $invoiceDate] : [])], $this->br1())->json('id');
        $this->postJson("/api/v1/grns/{$grn}/items", ['product_id' => $this->productId, 'product_unit_id' => $this->units['Box'],
            'quantity' => $boxes, 'unit_cost' => $cost, 'batch_no' => Str::random(5), 'expiry' => today()->addYear()->format('m/Y')], $this->br1())->assertCreated();
        $this->postJson("/api/v1/grns/{$grn}/post", [], $this->br1())->assertOk();

        return $grn;
    }

    private function held(): array
    {
        return $this->getJson('/api/v1/accounts/held-vouchers', $this->admin())->assertOk()->json();
    }

    public function test_a_grn_and_its_reversal_wait_and_post_on_their_dates(): void
    {
        $lastMonth = today()->subMonth()->startOfMonth()->addDays(9)->toDateString();
        $grn = $this->receive(2, 20000, $lastMonth);

        // Stock is in, the books are not.
        $this->assertSame(0, JournalEntry::where('source_type', 'Grn')->count());
        $held = $this->held();
        $this->assertCount(1, $held);
        $this->assertSame("grn:{$grn}", $held[0]['key']);
        $this->assertSame($lastMonth, $held[0]['date']);
        $this->assertSame(40000, $held[0]['total']);
        $this->assertEqualsCanonicalizing([[40000, 0], [0, 40000]], array_map(fn ($l) => [$l['debit'], $l['credit']], $held[0]['lines']));
        $this->assertSame(1, $this->getJson('/api/v1/accounts/books-check', $this->admin())->json('pending.vouchers'));
        $todo = collect($this->getJson('/api/v1/todo', $this->br1())->json('items'))->keyBy('key');
        $this->assertSame(1, $todo['vouchers']['count']);

        // The month can't close with it waiting.
        $this->putJson('/api/v1/accounts/settings', ['locked_through' => today()->subMonth()->endOfMonth()->toDateString()], $this->admin())
            ->assertStatus(422)->assertJsonFragment(['message' => '1 voucher dated up to '.today()->subMonth()->endOfMonth()->toDateString().' still waiting to be posted (Accounts → Vouchers to post). Post them before closing the month.']);

        // Reversed before the accountant got to it: both vouchers wait; the reversal can't go first.
        $this->postJson("/api/v1/grns/{$grn}/reverse", ['reason' => 'Wrong supplier'], $this->br1())->assertOk();
        $held = $this->held();
        $this->assertSame(["grn:{$grn}", "grn-reversal:{$grn}"], array_column($held, 'key'));
        $this->assertSame(["grn:{$grn}"], $held[1]['after']);
        $this->postJson('/api/v1/accounts/held-vouchers/post', ['keys' => ["grn-reversal:{$grn}"]], $this->admin())->assertStatus(422);

        // A store keeper can't post them.
        $keeper = $this->makeUser(['store-keeper'], ['BR1']);
        $this->postJson('/api/v1/accounts/held-vouchers/post', ['keys' => ["grn:{$grn}"]], $this->bearer($keeper['token']))->assertForbidden();

        $posted = $this->postJson('/api/v1/accounts/held-vouchers/post', ['keys' => ["grn:{$grn}", "grn-reversal:{$grn}"], 'note' => 'Checked'], $this->admin())
            ->assertOk()->json('vouchers');
        $this->assertSame(['grn', 'grn-reversal'], array_column($posted, 'type'));
        $this->assertStringEndsWith('— Checked', $posted[0]['memo']);
        $entries = JournalEntry::where('source_type', 'Grn')->orderBy('id')->get();
        $this->assertSame([$lastMonth, today()->toDateString()], $entries->map(fn ($e) => $e->entry_date->toDateString())->all());
        $this->assertSame([], $this->held());

        // Posting again does nothing twice; the month now closes.
        $this->postJson('/api/v1/accounts/held-vouchers/post', ['keys' => ["grn:{$grn}"]], $this->admin())->assertOk()->assertJson(['vouchers' => []]);
        $this->putJson('/api/v1/accounts/settings', ['locked_through' => today()->subMonth()->endOfMonth()->toDateString()], $this->admin())->assertOk();

        // A GRN dated in the closed month is refused at once, not left waiting for a voucher that can't post.
        $this->postJson('/api/v1/grns', ['supplier_id' => $this->supplierId, 'supplier_invoice_no' => 'X1', 'invoice_date' => $lastMonth], $this->br1());
        $late = Grn::where('supplier_invoice_no', 'X1')->value('id');
        $this->postJson("/api/v1/grns/{$late}/items", ['product_id' => $this->productId, 'product_unit_id' => $this->units['Box'],
            'quantity' => 1, 'unit_cost' => 20000, 'batch_no' => 'L1', 'expiry' => today()->addYear()->format('m/Y')], $this->br1())->assertCreated();
        $this->postJson("/api/v1/grns/{$late}/post", [], $this->br1())->assertStatus(422);
    }

    public function test_stock_adjustments_wait_too_and_auto_mode_posts_at_once(): void
    {
        $this->receive(1, 20000);
        $batch = Batch::value('id');
        $this->postJson('/api/v1/stock/adjustments', ['reason' => 'damaged', 'items' => [['batch_id' => $batch, 'qty' => -10]]], $this->br1())->assertCreated();
        $held = $this->held();
        $this->assertSame(['grn', 'stock-adjustment'], array_column($held, 'type'));
        $this->assertSame(2000, $held[1]['total']);

        $this->postJson('/api/v1/accounts/held-vouchers/post', ['keys' => array_column($held, 'key')], $this->admin())->assertOk();
        $this->assertSame([], $this->held());

        // Switched to automatic: documents post themselves again.
        $this->putJson('/api/v1/accounts/settings', ['stock_vouchers' => 'auto'], $this->admin())->assertOk()->assertJson(['stock_vouchers' => 'auto']);
        $this->receive(1, 20000);
        $this->assertSame([], $this->held());
        $this->assertSame(2, JournalEntry::where('type', 'grn')->count());
    }

    public function test_daily_sales_voids_and_refunds_wait_per_branch_and_day(): void
    {
        $this->receive(1, 20000);
        $this->putJson('/api/v1/price-lists/'.PriceList::main()->id.'/items', ['items' => [['product_unit_id' => $this->units['Box'], 'price' => 33000]]], $this->admin())->assertOk();
        $this->postJson('/api/v1/accounts/held-vouchers/post', ['keys' => array_column($this->held(), 'key')], $this->admin())->assertOk();
        $sale = $this->postJson('/api/v1/sales', ['client_ref' => (string) Str::uuid(), 'items' => [['product_unit_id' => $this->units['Tablet'], 'quantity' => 10]]], $this->br1())->assertCreated()->json('id');
        $this->postJson('/api/v1/sales', ['client_ref' => (string) Str::uuid(), 'items' => [['product_unit_id' => $this->units['Tablet'], 'quantity' => 5]]], $this->br1())->assertCreated();
        Sale::whereKey($sale)->update(['voided_at' => now()]);

        // Nothing posts by itself overnight.
        $this->artisan('accounts:post-sales', ['--until' => today()->toDateString()])->assertOk();
        $this->assertSame(0, JournalEntry::where('type', 'sales-day')->count());

        $held = $this->held();
        $br = $this->branches['BR1']->id;
        $day = today()->toDateString();
        $this->assertSame(["sales-day:{$br}:{$day}", "voids-day:{$br}:{$day}"], array_column($held, 'key'));
        $this->assertSame(["sales-day:{$br}:{$day}"], $held[1]['after']);
        $this->assertGreaterThan(0, $held[0]['total']);

        // The voids can't go in before the day's sales.
        $this->postJson('/api/v1/accounts/held-vouchers/post', ['keys' => ["voids-day:{$br}:{$day}"]], $this->admin())->assertStatus(422);
        $posted = $this->postJson('/api/v1/accounts/held-vouchers/post', ['keys' => array_column($held, 'key')], $this->admin())->assertOk()->json('vouchers');
        $this->assertSame(['sales-day', 'voids-day'], array_column($posted, 'type'));
        $this->assertSame([], $this->held());
        $this->assertNotNull(Sale::find($sale)->journal_entry_id);
    }
}
