<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** Staff list / detail. @mixin \App\Models\User */
class UserResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'is_active' => $this->is_active,
            'last_login_at' => $this->last_login_at,
            'roles' => $this->roles->pluck('name')->values(),
            'branches' => $this->branches->map(fn ($b) => ['id' => $b->id, 'code' => $b->code, 'name' => $b->name])->values(),
            'created_at' => $this->created_at,
        ];
    }
}
