<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Manufacturer;
use App\Models\PriceList;
use App\Models\Product;
use Tests\TestCase;

class CatalogImportTest extends TestCase
{
    private function rows(): array
    {
        return [
            ['row' => 2, 'name' => 'Tab. Panadol', 'strength' => '500mg', 'pack' => '10x10', 'manufacturer' => 'GSK', 'generic' => 'Paracetamol', 'barcode' => '4006381333931', 'price' => 28000],
            ['row' => 3, 'name' => 'Syp. Calpol', 'strength' => '120mg/5ml', 'pack' => '60ml', 'manufacturer' => 'gsk', 'price' => 9500],
            ['row' => 4, 'name' => 'PANADOL', 'strength' => '500 MG', 'pack' => '10 x 10', 'price' => 28000],   // same as row 2
            ['row' => 5, 'name' => '', 'price' => 100],                                                            // no name
            ['row' => 6, 'name' => 'Brufen', 'strength' => '400mg', 'pack' => '3x10', 'price' => 'abc'],          // bad price
        ];
    }

    public function test_preview_classifies_rows_without_writing(): void
    {
        $res = $this->postJson('/api/v1/catalog-import/preview', ['rows' => $this->rows()], $this->admin())->assertOk();
        $this->assertSame(['total' => 5, 'new' => 2, 'update' => 0, 'unchanged' => 0, 'duplicate' => 1, 'error' => 2], $res->json('summary'));
        $this->assertSame(['new', 'new', 'duplicate', 'error', 'error'], array_column($res->json('rows'), 'status'));
        $this->assertSame('tablet', $res->json('rows.0.units.0.name') === 'Tablet' ? 'tablet' : null);
        $this->assertSame(['Same product as row 2.'], $res->json('rows.2.errors'));
        $this->assertSame(0, Product::count());
    }

    public function test_commit_creates_products_lookups_and_prices_then_matches_on_reimport(): void
    {
        $this->postJson('/api/v1/catalog-import/commit', ['rows' => $this->rows()], $this->admin())
            ->assertOk()->assertJsonPath('summary.new', 2);

        $panadol = Product::with('units.barcodes', 'manufacturer', 'generic')->where('name', 'Tab. Panadol')->first();
        $this->assertSame('tablet', $panadol->dosage_form);
        $this->assertSame([1, 10, 100], $panadol->units->pluck('multiplier')->all());
        $this->assertSame('4006381333931', $panadol->units[2]->barcodes->first()->barcode);
        $this->assertSame(['GSK', 'Paracetamol'], [$panadol->manufacturer->name, $panadol->generic->name]);
        $this->assertSame(1, Manufacturer::count()); // "gsk" reused GSK
        $this->assertSame(1, ActivityLog::where('action', 'catalog.imported')->count());
        $this->assertSame(0, ActivityLog::where('action', 'product.created')->count());

        $mainId = PriceList::main()->id;
        $this->getJson("/api/v1/price-lists/{$mainId}/items?filter=priced", $this->admin())->assertJsonPath('total', 2);

        // New price list from the distributor: same products are matched, only prices change.
        $res = $this->postJson('/api/v1/catalog-import/preview', ['rows' => [
            ['row' => 2, 'name' => 'Panadol', 'strength' => '500mg', 'pack' => '10x10', 'price' => 30000],
            ['row' => 3, 'name' => 'Calpol Syrup', 'strength' => '120mg/5ml', 'pack' => '60ml', 'price' => 9500],
            ['row' => 4, 'name' => 'Panadol', 'strength' => '500mg', 'pack' => '20', 'price' => 6000], // different pack
            ['row' => 5, 'name' => 'Anything', 'barcode' => '04006381333931', 'price' => 30000],     // GTIN-14 of Panadol's box
        ]], $this->admin())->assertOk();
        $this->assertSame(['update', 'new', 'new', 'update'], array_column($res->json('rows'), 'status'));
        $this->assertSame([28000, 30000], [$res->json('rows.0.price_from'), $res->json('rows.0.price_to')]);
        $this->assertSame('Box ×100', $res->json('rows.0.unit'));
    }

    public function test_discountable_column_sets_new_and_existing_products(): void
    {
        $this->postJson('/api/v1/catalog-import/commit', ['rows' => [
            ['row' => 2, 'name' => 'Vitamin C', 'pack' => '30', 'price' => 50000, 'discountable' => 'No'],
            ['row' => 3, 'name' => 'Omega 3', 'pack' => '60', 'price' => 90000],
        ]], $this->admin())->assertOk()->assertJsonPath('summary.new', 2);
        $this->assertSame([false, true], [Product::where('name', 'Vitamin C')->value('is_discountable'), Product::where('name', 'Omega 3')->value('is_discountable')]);

        // Same prices: only the flag changes (an update); blank leaves it; nonsense is an error.
        $res = $this->postJson('/api/v1/catalog-import/preview', ['rows' => [
            ['row' => 2, 'name' => 'Vitamin C', 'pack' => '30', 'price' => 50000, 'discountable' => 'yes'],
            ['row' => 3, 'name' => 'Omega 3', 'pack' => '60', 'price' => 90000, 'discountable' => ''],
            ['row' => 4, 'name' => 'Zinc', 'pack' => '30', 'discountable' => 'maybe'],
        ]], $this->admin())->assertOk();
        $this->assertSame(['update', 'unchanged', 'error'], array_column($res->json('rows'), 'status'));
        $this->assertSame([true, null], [$res->json('rows.0.discountable_to'), $res->json('rows.1.discountable_to')]);
        $this->assertSame(['Discountable “maybe” should be Yes or No.'], $res->json('rows.2.errors'));
        $this->postJson('/api/v1/catalog-import/commit', ['rows' => [['row' => 2, 'name' => 'Vitamin C', 'pack' => '30', 'price' => 50000, 'discountable' => 'Y']]], $this->admin())->assertOk();
        $this->assertTrue(Product::where('name', 'Vitamin C')->value('is_discountable'));
    }

    public function test_import_into_an_override_list_and_permission(): void
    {
        $listId = $this->postJson('/api/v1/price-lists', ['name' => 'BR2 rates'], $this->admin())->json('id');
        $this->postJson('/api/v1/catalog-import/commit', ['price_list_id' => $listId, 'rows' => array_slice($this->rows(), 0, 2)], $this->admin())->assertOk();
        $this->getJson("/api/v1/price-lists/{$listId}/items", $this->admin())->assertJsonPath('total', 2);
        $this->getJson('/api/v1/price-lists/'.PriceList::main()->id.'/items?filter=priced', $this->admin())->assertJsonPath('total', 0);

        $keeper = $this->makeUser(['store-keeper'], ['BR1']);
        $this->postJson('/api/v1/catalog-import/preview', ['rows' => $this->rows()], $this->bearer($keeper['token']))->assertForbidden();
    }

    public function test_supplement_lists_with_counted_packs_and_forms_at_the_end_of_names(): void
    {
        $rows = [
            ['row' => 2, 'name' => 'Trifolic Women', 'pack' => '30 Tablets', 'price' => 199000],
            ['row' => 3, 'name' => 'Trifolic Women', 'pack' => '60 Tablets', 'price' => 350000],
            ['row' => 4, 'name' => 'Apifocus Syrup', 'pack' => '120 mL', 'price' => 59500],
            ['row' => 5, 'name' => 'Nu Creatine', 'pack' => '200 g', 'price' => 'N/A'],
        ];
        $res = $this->postJson('/api/v1/catalog-import/preview', ['rows' => $rows], $this->admin())->assertOk();
        $this->assertSame(['new', 'new', 'new', 'error'], array_column($res->json('rows'), 'status'));
        $this->assertSame('Pack', $res->json('rows.1.units.1.name'));
        $this->assertSame(60, $res->json('rows.1.units.1.multiplier'));
        $this->assertSame('Bottle', $res->json('rows.2.units.0.name'));
        $this->assertSame(['Price “N/A” is not an amount.'], $res->json('rows.3.errors'));

        // Next month's list writes the syrup as "Syp": still the same product.
        $this->postJson('/api/v1/catalog-import/commit', ['rows' => $rows], $this->admin())->assertOk();
        $again = $this->postJson('/api/v1/catalog-import/preview', ['rows' => [
            ['row' => 2, 'name' => 'Apifocus Syp', 'pack' => '120ml', 'price' => 62000],
        ]], $this->admin())->assertOk();
        $this->assertSame('update', $again->json('rows.0.status'));
    }
}
