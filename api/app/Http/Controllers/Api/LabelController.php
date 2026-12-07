<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ProductUnit;
use App\Services\PricingService;
use App\Support\Barcode;
use Illuminate\Http\Request;

class LabelController extends Controller
{
    /**
     * What to print on shelf / item labels at the active branch 🏬:
     * `?product_unit_ids[]=` → `[{ product_unit_id, code, name, unit_name, barcode, barcode_is_ean13, price }]`.
     * `barcode` prefers an EAN-13 (printable by the label generator); null if the unit has none
     * (call POST /barcodes/generate first).
     */
    public function index(Request $request, PricingService $pricing): array
    {
        $ids = $request->validate([
            'product_unit_ids' => ['required', 'array', 'min:1', 'max:500'],
            'product_unit_ids.*' => ['integer'],
        ])['product_unit_ids'];

        $units = ProductUnit::with(['product', 'barcodes'])->whereIn('id', $ids)->get();
        $prices = $pricing->resolveMany($units, $request->attributes->get('branch'));

        return $units->map(function (ProductUnit $u) use ($prices) {
            $codes = $u->barcodes->pluck('barcode');
            $barcode = $codes->first(fn ($c) => Barcode::isEan13($c)) ?? $codes->first();

            return [
                'product_unit_id' => $u->id,
                'code' => $u->product->code,
                'name' => $u->product->displayName(),
                'unit_name' => $u->name,
                'barcode' => $barcode,
                'barcode_is_ean13' => $barcode !== null && Barcode::isEan13($barcode),
                'price' => $prices[$u->id]['price'] ?? null,
            ];
        })->values()->all();
    }
}
