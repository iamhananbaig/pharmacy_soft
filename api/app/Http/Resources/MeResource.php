<?php

namespace App\Http\Resources;

use App\Models\Setting;
use App\Support\Permissions;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** The signed-in user (`/auth/me`, login): what the frontend needs to build the UI. @mixin \App\Models\User */
class MeResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'roles' => $this->getRoleNames()->values(),
            'permissions' => $this->isSuperAdmin()
                ? Permissions::all()
                : $this->getAllPermissions()->pluck('name')->sort()->values(),
            'all_branches' => $this->hasAllBranches(),
            // Shown at the top of the menu (Settings → Pharmacy name).
            'shop_name' => Setting::get('general')['pharmacy_name'],
            // Branches the user can switch to.
            'branches' => $this->availableBranches()
                ->map(fn ($b) => ['id' => $b->id, 'code' => $b->code, 'name' => $b->name, 'type' => $b->type, 'has_back_store' => (bool) $b->has_back_store])
                ->values(),
        ];
    }
}
