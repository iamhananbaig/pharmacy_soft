<?php

namespace App\Http\Resources;

use App\Models\Account;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Account */
class AccountResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'name' => $this->name,
            'type' => $this->type,
            'parent_id' => $this->parent_id,
            'is_group' => $this->is_group,
            'system_key' => $this->system_key,
            'kind' => $this->kind,
            'withholding_tax_id' => $this->withholding_tax_id,
            'branch' => $this->branch_id ? ['id' => $this->branch_id, 'name' => $this->branch?->name, 'code' => $this->branch?->code] : null,
            'bank_name' => $this->bank_name,
            'account_number' => $this->account_number,
            'description' => $this->description,
            'is_active' => $this->is_active,
        ];
    }
}
