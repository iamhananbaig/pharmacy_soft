<?php

namespace App\Http\Resources;

use App\Models\Branch;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Branch */
class BranchResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'name' => $this->name,
            'type' => $this->type,
            'has_back_store' => (bool) $this->has_back_store,
            // null = the shop-wide limit (Till settings).
            'max_discount_percent' => $this->max_discount_percent,
            'address' => $this->address,
            'latitude' => $this->latitude,
            'longitude' => $this->longitude,
            'phone' => $this->phone,
            'licence_no' => $this->licence_no,
            'opening_date' => $this->opening_date?->toDateString(),
            'price_list_id' => $this->price_list_id,
            'is_active' => $this->is_active,
        ];
    }
}
