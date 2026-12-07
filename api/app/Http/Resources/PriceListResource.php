<?php

namespace App\Http\Resources;

use App\Models\PriceList;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin PriceList */
class PriceListResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'is_main' => $this->is_main,
            'discount_percent' => $this->discount_percent !== null ? (float) $this->discount_percent : null,
            'is_active' => $this->is_active,
            'items_count' => $this->whenCounted('items'),
            'branches' => $this->whenLoaded('branches', fn () => $this->branches
                ->map(fn ($b) => ['id' => $b->id, 'code' => $b->code, 'name' => $b->name])->values()),
            'updated_at' => $this->updated_at,
        ];
    }
}
