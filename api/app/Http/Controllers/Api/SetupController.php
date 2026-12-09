<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Batch;
use App\Models\Branch;
use App\Models\PriceList;
use App\Models\PriceListItem;
use App\Models\Product;
use App\Models\Setting;
use App\Models\StockImport;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * The Getting started checklist: how far setting up has got, read from the data itself
 * (products exist, opening stock posted…) so nobody has to tick anything. The till step is
 * per device and lives in the browser.
 */
class SetupController extends Controller
{
    /**
     * → `{ dismissed, shop: {done}, branches: {done, count, missing_details: [code]},
     * catalogue: {done, products, priced, no_barcode} (priced = products with a main-list price), opening_stock: [{ branch_id, code, name, posted,
     * drafts, has_stock, locked, done }], staff: {done, users} }`
     */
    public function status(Request $request): array
    {
        $setup = Setting::get('setup');
        $general = Setting::get('general');
        $branches = Branch::where('is_active', true)->orderBy('code')->get();
        $locked = array_map('intval', Setting::get('inventory')['opening_locked_branch_ids'] ?? []);
        $products = Product::where('is_active', true)->count();
        $mainList = PriceList::main()->id;
        $priced = Product::where('is_active', true)
            ->whereHas('units', fn ($u) => $u->where('is_active', true)->whereIn('id', PriceListItem::where('price_list_id', $mainList)->select('product_unit_id')))
            ->count();
        $noBarcode = Product::where('is_active', true)->whereDoesntHave('units', fn ($u) => $u->where('is_active', true)->whereHas('barcodes'))->count();
        $imports = StockImport::selectRaw('branch_id, SUM(status = "posted") as posted, SUM(status = "draft") as drafts')->groupBy('branch_id')->get()->keyBy('branch_id');
        $stocked = Batch::where('qty_on_hand', '>', 0)->distinct()->pluck('branch_id')->flip();
        $missing = $branches->filter(fn (Branch $b) => ! $b->address || ! $b->phone)->pluck('code')->values();

        $opening = $branches->map(function (Branch $b) use ($imports, $stocked, $locked) {
            $posted = (int) ($imports[$b->id]->posted ?? 0);

            return [
                'branch_id' => $b->id, 'code' => $b->code, 'name' => $b->name,
                'posted' => $posted,
                'drafts' => (int) ($imports[$b->id]->drafts ?? 0),
                'has_stock' => isset($stocked[$b->id]),
                'locked' => in_array($b->id, $locked, true),
                'done' => ($posted > 0 || isset($stocked[$b->id])) && in_array($b->id, $locked, true),
            ];
        })->values();
        $users = User::where('is_active', true)->count();

        return [
            'dismissed' => (bool) $setup['dismissed'],
            'shop' => ['done' => (bool) $setup['shop_done'] || ($general['pharmacy_name'] !== 'Pharmacy' && $general['phone'] !== '')],
            'branches' => ['done' => $branches->isNotEmpty() && $missing->isEmpty(), 'count' => $branches->count(), 'missing_details' => $missing],
            'catalogue' => ['done' => $products > 0 && $priced === $products, 'products' => $products, 'priced' => $priced, 'no_barcode' => $noBarcode],
            'opening_stock' => $opening,
            'staff' => ['done' => $users > 1, 'users' => $users],
        ];
    }
}
