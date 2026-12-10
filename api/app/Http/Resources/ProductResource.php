<?php

namespace App\Http\Resources;

use App\Models\Product;
use App\Models\ProductUnit;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Product
 *
 * Units carry `price` (main list, paisa) when the controller set the `main_price` attribute.
 */
class ProductResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $ref = fn ($m) => $m ? ['id' => $m->id, 'name' => $m->name] : null;

        return [
            'id' => $this->id,
            'code' => $this->code,
            'name' => $this->name,
            'strength' => $this->strength,
            'display_name' => $this->displayName(),
            'dosage_form' => $this->dosage_form,
            'generic' => $ref($this->generic),
            'manufacturer' => $ref($this->manufacturer),
            'category' => $ref($this->category),
            'allow_loose_sale' => $this->allow_loose_sale,
            'is_discountable' => $this->is_discountable,
            'is_prescription' => $this->is_prescription,
            'tax_rate' => (float) $this->tax_rate,
            'pct_code' => $this->pct_code,
            'notes' => $this->notes,
            'is_active' => $this->is_active,
            'units' => $this->whenLoaded('units', fn () => $this->units->map(fn (ProductUnit $u) => [
                'id' => $u->id,
                'name' => $u->name,
                'multiplier' => $u->multiplier,
                'is_purchase_unit' => $u->is_purchase_unit,
                'is_sale_unit' => $u->is_sale_unit,
                'is_active' => $u->is_active,
                'barcodes' => $u->relationLoaded('barcodes')
                    ? $u->barcodes->map(fn ($b) => ['barcode' => $b->barcode, 'type' => $b->type])->values()
                    : [],
                'price' => $u->hasAttribute('main_price') ? $u->main_price : null,
            ])->values()),
            'created_at' => $this->created_at,
        ];
    }
}
