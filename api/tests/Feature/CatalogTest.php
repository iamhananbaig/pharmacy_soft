<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\ProductUnit;
use Tests\TestCase;

class CatalogTest extends TestCase
{
    private function panadol(array $overrides = []): array
    {
        return [
            'name' => 'Panadol',
            'strength' => '500mg',
            'dosage_form' => 'tablet',
            'units' => [
                ['name' => 'Tablet', 'multiplier' => 1],
                ['name' => 'Strip', 'multiplier' => 10, 'barcodes' => ['4006381333931']],
                ['name' => 'Box', 'multiplier' => 200, 'is_purchase_unit' => true],
            ],
            ...$overrides,
        ];
    }

    public function test_creates_a_product_with_units_barcodes_and_a_generated_code(): void
    {
        $generic = $this->postJson('/api/v1/generics', ['name' => 'Paracetamol'], $this->admin())->assertCreated()->json('id');
        $res = $this->postJson('/api/v1/products', $this->panadol(['generic_id' => $generic]), $this->admin())
            ->assertCreated()
            ->assertJsonPath('code', 'P00001')
            ->assertJsonPath('display_name', 'Panadol 500mg')
            ->assertJsonPath('generic.name', 'Paracetamol')
            ->assertJsonPath('units.1.barcodes.0', ['barcode' => '4006381333931', 'type' => 'manufacturer'])
            ->assertJsonPath('units.2.is_purchase_unit', true);
        $this->assertSame([1, 10, 200], array_column($res->json('units'), 'multiplier'));
        $this->postJson('/api/v1/products', ['name' => 'Calpol', 'units' => [['name' => 'Bottle', 'multiplier' => 1]]], $this->admin())
            ->assertCreated()->assertJsonPath('code', 'P00002')->assertJsonPath('units.0.is_purchase_unit', true);
    }

    public function test_barcodes_are_unique_across_products(): void
    {
        $this->postJson('/api/v1/products', $this->panadol(), $this->admin())->assertCreated();
        $this->postJson('/api/v1/products', $this->panadol(['name' => 'Calpol']), $this->admin())
            ->assertStatus(422)
            ->assertJsonPath('message', 'Barcode 4006381333931 already belongs to Panadol 500mg (P00001).');
    }

    public function test_units_need_a_base_unit_and_distinct_multipliers(): void
    {
        $this->postJson('/api/v1/products', $this->panadol(['units' => [['name' => 'Strip', 'multiplier' => 10]]]), $this->admin())
            ->assertStatus(422)->assertJsonPath('message', 'A product needs a base unit (multiplier 1).');
        $this->postJson('/api/v1/products', $this->panadol(['units' => [
            ['name' => 'Tablet', 'multiplier' => 1], ['name' => 'Strip', 'multiplier' => 1],
        ]]), $this->admin())->assertStatus(422)->assertJsonPath('message', 'Two units have the same multiplier.');
    }

    public function test_updating_units_deactivates_removed_ones_and_reuses_by_multiplier(): void
    {
        $product = $this->postJson('/api/v1/products', $this->panadol(), $this->admin())->json();
        [$tablet, $strip] = $product['units'];

        // Drop the box; rename the strip; move its barcode to the tablet.
        $this->putJson("/api/v1/products/{$product['id']}", ['units' => [
            ['id' => $tablet['id'], 'name' => 'Tablet', 'multiplier' => 1, 'barcodes' => ['4006381333931']],
            ['id' => $strip['id'], 'name' => 'Strip of 10', 'multiplier' => 10],
        ]], $this->admin())->assertOk()
            ->assertJsonPath('units.0.barcodes.0.barcode', '4006381333931')
            ->assertJsonPath('units.1.name', 'Strip of 10')
            ->assertJsonPath('units.1.is_purchase_unit', true)
            ->assertJsonPath('units.2.is_active', false);

        // Adding a ×200 unit again brings back the same row.
        $boxId = $product['units'][2]['id'];
        $this->putJson("/api/v1/products/{$product['id']}", $this->panadol(), $this->admin())->assertOk()
            ->assertJsonPath('units.2.id', $boxId)->assertJsonPath('units.2.is_active', true);
        $this->assertSame(3, ProductUnit::where('product_id', $product['id'])->count());

        $log = ActivityLog::where('action', 'product.updated')->first();
        $this->assertSame('Tablet×1, Strip×10 [4006381333931], Box×200*', $log->changes['units']['from']);
    }

    public function test_a_unit_can_take_the_multiplier_of_one_removed_in_the_same_save(): void
    {
        $product = $this->postJson('/api/v1/products', $this->panadol(), $this->admin())->json();
        [$tablet, $strip, $box] = $product['units'];

        // Remove the strip (×10) and change the box from ×200 to ×10: the ×10 row is reused.
        $res = $this->putJson("/api/v1/products/{$product['id']}", ['units' => [
            ['id' => $tablet['id'], 'name' => 'Bottle', 'multiplier' => 1],
            ['id' => $box['id'], 'name' => 'Box', 'multiplier' => 10, 'is_purchase_unit' => true],
        ]], $this->admin())->assertOk();
        $active = collect($res->json('units'))->where('is_active', true)->values();
        $this->assertSame([[1, 'Bottle'], [10, 'Box']], $active->map(fn ($u) => [$u['multiplier'], $u['name']])->all());
        $this->assertSame($strip['id'], $active[1]['id']);
        $this->assertTrue($active[1]['is_purchase_unit']);
        $this->assertFalse(ProductUnit::find($box['id'])->is_active);
        $this->assertSame(200, ProductUnit::find($box['id'])->multiplier);

        // Two kept units trading multipliers is still refused.
        $this->putJson("/api/v1/products/{$product['id']}", ['units' => [
            ['id' => $tablet['id'], 'name' => 'Bottle', 'multiplier' => 10],
            ['id' => $strip['id'], 'name' => 'Box', 'multiplier' => 1],
        ]], $this->admin())->assertStatus(422);
    }

    public function test_lookup_by_barcode_in_any_gtin_form_or_by_code(): void
    {
        $product = $this->postJson('/api/v1/products', $this->panadol(), $this->admin())->json();
        $stripId = $product['units'][1]['id'];

        $this->getJson('/api/v1/products/lookup?code=04006381333931', $this->admin())
            ->assertOk()->assertJsonPath('product.id', $product['id'])->assertJsonPath('product_unit_id', $stripId);
        $this->getJson('/api/v1/products/lookup?code=P00001', $this->admin())
            ->assertOk()->assertJsonPath('product_unit_id', null);
        $this->getJson('/api/v1/products/lookup?code=999', $this->admin())->assertNotFound();
        $this->getJson('/api/v1/products?search=4006381333931', $this->admin())->assertJsonPath('total', 1);
    }

    public function test_generates_internal_ean13_barcodes_only_where_missing(): void
    {
        $product = $this->postJson('/api/v1/products', $this->panadol(), $this->admin())->json();
        $ids = array_column($product['units'], 'id');

        $codes = collect($this->postJson('/api/v1/barcodes/generate', ['product_unit_ids' => $ids], $this->admin())
            ->assertOk()->json())->pluck('barcode', 'product_unit_id');
        $this->assertSame('2000000000015', $codes[$ids[0]]);
        $this->assertSame('4006381333931', $codes[$ids[1]]);
        $this->assertSame('2000000000022', $codes[$ids[2]]);

        $this->getJson("/api/v1/products/{$product['id']}", $this->admin())
            ->assertJsonPath('units.0.barcodes.0.type', 'internal');
    }

    public function test_permissions(): void
    {
        $cashier = $this->makeUser(['cashier'], ['BR1']);
        $this->getJson('/api/v1/products', $this->bearer($cashier['token']))->assertOk();
        $this->postJson('/api/v1/products', $this->panadol(), $this->bearer($cashier['token']))->assertForbidden();
        $this->getJson('/api/v1/suppliers', $this->bearer($cashier['token']))->assertForbidden();

        $keeper = $this->makeUser(['store-keeper'], ['BR1']);
        $this->postJson('/api/v1/products', $this->panadol(), $this->bearer($keeper['token']))->assertCreated();
        $this->postJson('/api/v1/manufacturers', ['name' => 'GSK'], $this->bearer($keeper['token']))->assertCreated();
        $this->putJson('/api/v1/price-lists/1/items', ['items' => []], $this->bearer($keeper['token']))->assertForbidden();
    }

    public function test_lookups_and_suppliers(): void
    {
        $id = $this->postJson('/api/v1/manufacturers', ['name' => 'GSK'], $this->admin())->assertCreated()->json('id');
        $this->postJson('/api/v1/manufacturers', ['name' => 'GSK'], $this->admin())->assertStatus(422);
        $this->putJson("/api/v1/manufacturers/{$id}", ['is_active' => false], $this->admin())->assertOk();
        $this->getJson('/api/v1/manufacturers', $this->admin())->assertJsonPath('total', 0);
        $this->getJson('/api/v1/manufacturers?status=all', $this->admin())
            ->assertJsonPath('data.0.name', 'GSK')->assertJsonPath('data.0.products_count', 0);
        $this->getJson('/api/v1/categories', $this->admin())->assertOk();

        $supplier = $this->postJson('/api/v1/suppliers', ['name' => 'Muller & Phipps', 'payment_terms_days' => 30], $this->admin())
            ->assertCreated()->assertJsonPath('is_active', true)->json('id');
        $this->putJson("/api/v1/suppliers/{$supplier}", ['phone' => '021-111'], $this->admin())->assertJsonPath('phone', '021-111');
        $this->getJson('/api/v1/suppliers?search=muller', $this->admin())->assertJsonPath('total', 1);
    }
}
