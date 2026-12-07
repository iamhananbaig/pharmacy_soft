<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Branch extends Model
{
    protected $fillable = ['code', 'name', 'type', 'address', 'phone', 'licence_no', 'fbr_pos_id', 'fbr_enabled', 'is_active'];

    /** Same as the column defaults, so new models serialise them before a refresh. */
    protected $attributes = ['type' => 'store', 'fbr_enabled' => false, 'is_active' => true];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'fbr_enabled' => 'boolean'];
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'user_branches');
    }
}
