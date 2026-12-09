<?php

namespace Tests\Feature;

use App\Models\PriceList;
use Tests\TestCase;

/** Getting started: progress read from the data itself. */
class SetupTest extends TestCase
{
    public function test_status_follows_the_data(): void
    {
        $s = $this->getJson('/api/v1/setup/status', $this->admin())->assertOk();
        $this->assertSame([false, false, false, 0], [$s->json('dismissed'), $s->json('shop.done'), $s->json('catalogue.done'), $s->json('catalogue.products')]);
        $this->assertFalse($s->json('opening_stock.0.done'));

        $this->putJson('/api/v1/settings/setup', ['shop_done' => true], $this->admin())->assertOk();
        $p = $this->postJson('/api/v1/products', ['name' => 'Panadol', 'units' => [['name' => 'Tablet', 'multiplier' => 1], ['name' => 'Box', 'multiplier' => 100]]], $this->admin())->json();
        $this->getJson('/api/v1/setup/status', $this->admin())->assertJsonPath('catalogue.done', false)->assertJsonPath('catalogue.no_barcode', 1);
        $this->putJson('/api/v1/price-lists/'.PriceList::main()->id.'/items', ['items' => [['product_unit_id' => $p['units'][1]['id'], 'price' => 33000]]], $this->admin())->assertOk();

        $br1 = $this->admin($this->branches['BR1']);
        $id = $this->postJson('/api/v1/stock-imports', ['name' => 'Opening', 'rows' => [['code' => $p['code'], 'unit' => 'Box', 'quantity' => 2, 'expiry' => '12/2029', 'batch_no' => 'A']]], $br1)->json('id');
        $this->postJson("/api/v1/stock-imports/{$id}/post", [], $br1)->assertOk();
        $this->putJson('/api/v1/stock-imports/lock', ['locked' => true], $br1)->assertOk();

        $s = $this->getJson('/api/v1/setup/status', $this->admin())->assertOk();
        $this->assertSame([true, true, 1], [$s->json('shop.done'), $s->json('catalogue.done'), $s->json('catalogue.priced')]);
        $br1Row = collect($s->json('opening_stock'))->firstWhere('code', 'BR1');
        $this->assertSame([1, true, true], [$br1Row['posted'], $br1Row['locked'], $br1Row['done']]);

        $this->putJson('/api/v1/settings/setup', ['dismissed' => true], $this->admin())->assertOk();
        $this->getJson('/api/v1/setup/status', $this->admin())->assertJsonPath('dismissed', true);
        $cashier = $this->makeUser(['cashier'], ['BR1']);
        $this->getJson('/api/v1/setup/status', $this->bearer($cashier['token']))->assertForbidden();
    }
}
