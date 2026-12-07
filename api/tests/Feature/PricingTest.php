<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\PriceList;
use Tests\TestCase;

class PricingTest extends TestCase
{
    private int $mainId;

    /** @var array<string, int> unit name → id */
    private array $units;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mainId = PriceList::main()->id;
        $product = $this->postJson('/api/v1/products', [
            'name' => 'Panadol', 'strength' => '500mg',
            'units' => [['name' => 'Tablet', 'multiplier' => 1], ['name' => 'Strip', 'multiplier' => 10], ['name' => 'Box', 'multiplier' => 100]],
        ], $this->admin())->assertCreated()->json();
        $this->units = array_column($product['units'], 'id', 'name');
        $this->setPrices($this->mainId, ['Strip' => 3000, 'Box' => 28000]);
    }

    private function setPrices(int $listId, array $prices): void
    {
        $items = array_map(fn ($unit, $price) => ['product_unit_id' => $this->units[$unit], 'price' => $price], array_keys($prices), $prices);
        $this->putJson("/api/v1/price-lists/{$listId}/items", ['items' => $items], $this->admin())->assertOk();
    }

    /** @return array<string, array> unit name → resolution */
    private function resolve(string $branch, ?int $customerList = null): array
    {
        $query = http_build_query(['product_unit_ids' => array_values($this->units), 'price_list_id' => $customerList]);
        $rows = $this->getJson("/api/v1/prices/resolve?{$query}", $this->admin($this->branches[$branch]))->assertOk()->json();
        $byId = array_column($rows, null, 'product_unit_id');

        return array_map(fn ($id) => $byId[$id], $this->units);
    }

    public function test_main_list_prices_and_derived_unit_prices(): void
    {
        $prices = $this->resolve('BR1');
        $this->assertSame(['price' => 3000, 'source' => 'main', 'derived' => false], array_intersect_key($prices['Strip'], array_flip(['price', 'source', 'derived'])));
        $this->assertSame(28000, $prices['Box']['price']);
        // Tablet isn't priced: derived from the smallest priced pack (strip ÷ 10).
        $this->assertSame(300, $prices['Tablet']['price']);
        $this->assertTrue($prices['Tablet']['derived']);
    }

    public function test_branch_override_list_wins_and_derives_within_itself(): void
    {
        $listId = $this->postJson('/api/v1/price-lists', ['name' => 'Branch 2 rates'], $this->admin())->assertCreated()->json('id');
        $this->setPrices($listId, ['Box' => 30000]);
        $this->putJson("/api/v1/branches/{$this->branches['BR2']->id}", ['price_list_id' => $listId], $this->admin())
            ->assertOk()->assertJsonPath('price_list_id', $listId);

        $br2 = $this->resolve('BR2');
        $this->assertSame([30000, 'branch'], [$br2['Box']['price'], $br2['Box']['source']]);
        // The override list only has the box: strip comes from it pro rata, not from main.
        $this->assertSame([3000, 'branch', true], [$br2['Strip']['price'], $br2['Strip']['source'], $br2['Strip']['derived']]);
        $this->assertSame(28000, $this->resolve('BR1')['Box']['price']);

        // A deactivated override list is ignored.
        $this->putJson("/api/v1/price-lists/{$listId}", ['is_active' => false], $this->admin())->assertOk();
        $this->assertSame(28000, $this->resolve('BR2')['Box']['price']);
    }

    public function test_customer_list_items_and_discount_percent(): void
    {
        $listId = $this->postJson('/api/v1/price-lists', ['name' => 'Corporate A', 'discount_percent' => 10], $this->admin())->json('id');

        $prices = $this->resolve('BR1', $listId);
        $this->assertSame([2700, 'main', 10], [$prices['Strip']['price'], $prices['Strip']['source'], $prices['Strip']['discount_percent']]);

        $this->setPrices($listId, ['Strip' => 2500]);
        $prices = $this->resolve('BR1', $listId);
        $this->assertSame([2500, 'customer', null], [$prices['Strip']['price'], $prices['Strip']['source'], $prices['Strip']['discount_percent']]);
    }

    public function test_main_list_rules(): void
    {
        $this->putJson("/api/v1/branches/{$this->branches['BR1']->id}", ['price_list_id' => $this->mainId], $this->admin())
            ->assertStatus(422)->assertJsonValidationErrors('price_list_id');
        $this->putJson("/api/v1/price-lists/{$this->mainId}", ['is_active' => false], $this->admin())->assertStatus(422);
        $this->putJson("/api/v1/price-lists/{$this->mainId}", ['discount_percent' => 5], $this->admin())->assertStatus(422);
    }

    public function test_price_list_items_listing_removal_and_audit(): void
    {
        $this->getJson("/api/v1/price-lists/{$this->mainId}/items?filter=missing", $this->admin())
            ->assertJsonPath('total', 1)->assertJsonPath('data.0.unit_name', 'Tablet');
        $this->getJson("/api/v1/price-lists/{$this->mainId}/items", $this->admin())->assertJsonPath('total', 3);

        $this->setPrices($this->mainId, ['Strip' => null, 'Box' => 29000]);
        $this->getJson("/api/v1/price-lists/{$this->mainId}/items?filter=priced", $this->admin())
            ->assertJsonPath('total', 1)->assertJsonPath('data.0.price', 29000);
        $this->getJson('/api/v1/price-lists', $this->admin())->assertJsonPath('0.items_count', 1)->assertJsonPath('0.is_main', true);

        $log = ActivityLog::where('action', 'price-list.prices-changed')->latest('id')->first();
        $this->assertSame('Changed 2 price(s) in Main price list', $log->description);
        $this->assertEquals(['from' => 28000, 'to' => 29000], $log->changes['P00001 Panadol 500mg (Box)']);

        // Unchanged prices are not counted.
        $this->putJson("/api/v1/price-lists/{$this->mainId}/items", ['items' => [['product_unit_id' => $this->units['Box'], 'price' => 29000]]], $this->admin())
            ->assertJsonPath('changed', 0);
    }

    public function test_labels_use_the_branch_price_and_ean13_barcodes(): void
    {
        $this->postJson('/api/v1/barcodes/generate', ['product_unit_ids' => [$this->units['Strip']]], $this->admin())->assertOk();
        $this->getJson('/api/v1/labels?product_unit_ids[]='.$this->units['Strip'], $this->admin($this->branches['BR1']))
            ->assertOk()
            ->assertJsonPath('0.name', 'Panadol 500mg')
            ->assertJsonPath('0.price', 3000)
            ->assertJsonPath('0.barcode', '2000000000015')
            ->assertJsonPath('0.barcode_is_ean13', true);
    }
}
