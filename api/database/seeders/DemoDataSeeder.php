<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\Generic;
use App\Models\Manufacturer;
use App\Models\PriceList;
use App\Models\PriceListItem;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\User;
use App\Services\ProductService;
use Illuminate\Database\Seeder;

/** Three branches, a few staff and a small catalogue for local development. Never runs in production. */
class DemoDataSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->isProduction()) {
            return;
        }
        if (! Branch::exists()) {
            $this->branchesAndStaff();
        }
        if (! Product::exists()) {
            $this->catalogue();
        }
    }

    private function branchesAndStaff(): void
    {

        $branches = collect([
            ['code' => 'BR1', 'name' => 'Main Branch'],
            ['code' => 'BR2', 'name' => 'Branch 2'],
            ['code' => 'BR3', 'name' => 'Branch 3'],
        ])->map(fn ($b) => Branch::create($b));

        $staff = [
            ['Areeba Manager', 'manager@pharmacy.local', 'branch-manager', ['BR1']],
            ['Bilal Pharmacist', 'pharmacist@pharmacy.local', 'pharmacist', ['BR1', 'BR2']],
            ['Sana Cashier', 'cashier@pharmacy.local', 'cashier', ['BR3']],
        ];
        foreach ($staff as [$name, $email, $role, $codes]) {
            $user = User::create(['name' => $name, 'email' => $email, 'password' => 'password']);
            $user->assignRole($role);
            $user->branches()->sync($branches->whereIn('code', $codes)->pluck('id'));
        }
    }

    private function catalogue(): void
    {
        $makers = collect(['GSK', 'Getz Pharma', 'Abbott', 'Searle'])->mapWithKeys(fn ($n) => [$n => Manufacturer::create(['name' => $n])->id]);
        $generics = collect(['Paracetamol', 'Ibuprofen', 'Amoxicillin', 'Omeprazole', 'Esomeprazole'])->mapWithKeys(fn ($n) => [$n => Generic::create(['name' => $n])->id]);
        Supplier::create(['name' => 'Muller & Phipps', 'phone' => '021-111-000-111', 'payment_terms_days' => 30]);
        Supplier::create(['name' => 'Premier Agencies', 'payment_terms_days' => 15]);

        $tabs = fn (int $perStrip, int $strips) => array_values(array_filter([
            ['name' => 'Tablet', 'multiplier' => 1],
            ['name' => 'Strip', 'multiplier' => $perStrip],
            $strips > 1 ? ['name' => 'Box', 'multiplier' => $perStrip * $strips] : null,
        ]));
        // [name, strength, form, maker, generic, units, box price (paisa)]
        $products = [
            ['Panadol', '500mg', 'tablet', 'GSK', 'Paracetamol', $tabs(10, 20), 33000],
            ['Brufen', '400mg', 'tablet', 'Abbott', 'Ibuprofen', $tabs(10, 3), 15500],
            ['Augmentin', '625mg', 'tablet', 'GSK', 'Amoxicillin', $tabs(6, 1), 69800],
            ['Risek', '20mg', 'capsule', 'Getz Pharma', 'Omeprazole', [['name' => 'Capsule', 'multiplier' => 1], ['name' => 'Strip', 'multiplier' => 7], ['name' => 'Box', 'multiplier' => 14]], 42000],
            ['Nexum', '40mg', 'tablet', 'Getz Pharma', 'Esomeprazole', $tabs(7, 2), 50500],
            ['Calpol', '120mg/5ml', 'syrup', 'GSK', 'Paracetamol', [['name' => 'Bottle', 'multiplier' => 1]], 12500],
        ];
        $service = app(ProductService::class);
        $main = PriceList::main();
        foreach ($products as [$name, $strength, $form, $maker, $generic, $units, $price]) {
            $product = $service->save(null, [
                'name' => $name, 'strength' => $strength, 'dosage_form' => $form,
                'manufacturer_id' => $makers[$maker], 'generic_id' => $generics[$generic], 'units' => $units,
            ], log: false);
            $packId = $product->units()->where('is_purchase_unit', true)->value('id');
            PriceListItem::create(['price_list_id' => $main->id, 'product_unit_id' => $packId, 'price' => $price]);
        }
    }
}
