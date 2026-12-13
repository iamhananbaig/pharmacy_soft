<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\PriceListItem;
use App\Models\Product;
use App\Models\User;
use App\Services\StockService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Data for recording the guide videos (frontend/scripts/guide-videos): after DemoDataSeeder, stock
 * at the main branch (two batches each, bought at about 80% of the price) and the cashier working
 * there. Only on the throwaway copy (pharmacy_test) — never in production.
 */
class GuideVideoSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->isProduction()) {
            return;
        }
        $branch = Branch::where('code', 'BR1')->firstOrFail();
        User::where('email', 'cashier@pharmacy.local')->first()?->branches()->sync([$branch->id]); // the cashier works at the main branch

        DB::transaction(function () use ($branch) {
            $stock = app(StockService::class);
            foreach (Product::with('units')->get() as $i => $product) {
                $pack = $product->units->firstWhere('is_purchase_unit', true) ?? $product->units->sortByDesc('multiplier')->first();
                $price = (int) PriceListItem::where('product_unit_id', $pack->id)->value('price');
                $cost = round($price * 0.8 / max(1, $pack->multiplier), 4);
                foreach ([[8, 'A'], [20, 'B']] as [$months, $suffix]) {
                    $stock->receive($branch, $product->id, [
                        'batch_no' => strtoupper(substr($product->name, 0, 3)).'-'.(240 + $i).$suffix,
                        'expiry_date' => now()->addMonths($months)->toDateString(),
                        'unit_cost' => $cost,
                    ], $pack->multiplier * 10, 'opening');
                }
            }
        });
    }
}
