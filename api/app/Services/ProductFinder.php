<?php

namespace App\Services;

use App\Models\Batch;
use App\Models\Product;
use App\Models\ProductBarcode;
use App\Models\ProductUnit;
use App\Support\Barcode;
use App\Support\Gs1;

/**
 * What a scanner or a typed code refers to: a barcode (any GTIN form), a GS1 DataMatrix
 * string (GTIN + batch + expiry), one of our batch stickers (`29…`) or a product code.
 * Only active products and units. A sticker gives its `batch` (any branch — callers check)
 * and the product's purchase pack, which is what stickers go on.
 */
class ProductFinder
{
    /** @return array{product: Product, unit: ?ProductUnit, gs1: ?array, batch: ?Batch}|null */
    public function find(string $code): ?array
    {
        $code = trim($code);
        if ($code === '') {
            return null;
        }
        if ($batchId = Barcode::batchId($code)) {
            $batch = Batch::with('product')->find($batchId);
            if (! $batch || ! $batch->product->is_active) {
                return null;
            }
            $units = $batch->product->units()->where('is_active', true)->get();
            $unit = $units->firstWhere('is_purchase_unit', true) ?? $units->sortByDesc('multiplier')->first();

            return ['product' => $batch->product, 'unit' => $unit, 'gs1' => null, 'batch' => $batch];
        }
        $gs1 = Gs1::parse($code);
        $barcode = $gs1 ? $gs1['gtin'] : Barcode::clean($code);

        $match = ProductBarcode::with(['product', 'unit'])
            ->whereIn('barcode', Barcode::candidates($barcode))
            ->whereHas('unit', fn ($u) => $u->where('is_active', true))
            ->whereHas('product', fn ($p) => $p->where('is_active', true))
            ->first();
        if ($match) {
            return ['product' => $match->product, 'unit' => $match->unit, 'gs1' => $gs1, 'batch' => null];
        }
        if ($gs1) {
            return null; // a GS1 code for a pack we don't know
        }
        $product = Product::where('code', $code)->where('is_active', true)->first();

        return $product ? ['product' => $product, 'unit' => null, 'gs1' => null, 'batch' => null] : null;
    }
}
