<?php

namespace App\Http\Resources;

use App\Models\Supplier;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Supplier */
class SupplierResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'contact_person' => $this->contact_person,
            'phone' => $this->phone,
            'email' => $this->email,
            'address' => $this->address,
            'ntn' => $this->ntn,
            'strn' => $this->strn,
            'cnic' => $this->cnic,
            'for_goods' => (bool) ($this->for_goods ?? true),
            'entity_type' => $this->entity_type,
            'exempt_tax_ids' => $this->taxExemptions()->pluck('withholding_taxes.id')->all(),
            'payment_terms_days' => $this->payment_terms_days,
            'notes' => $this->notes,
            'is_active' => $this->is_active,
        ];
    }
}
