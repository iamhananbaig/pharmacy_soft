<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A phone / handheld running the Android app (see the devices migration). */
class Device extends Model
{
    protected $guarded = ['id'];

    protected $attributes = ['platform' => 'android', 'is_active' => true];

    protected function casts(): array
    {
        return ['last_seen_at' => 'datetime', 'is_active' => 'boolean'];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function lastUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'last_user_id');
    }

    public function refreshTokens(): HasMany
    {
        return $this->hasMany(RefreshToken::class);
    }

    /** Signs out every session on this device (refresh tokens; access tokens are refused by the `client` middleware). */
    public function signOut(): void
    {
        $this->refreshTokens()->whereNull('revoked_at')->update(['revoked_at' => now()]);
    }
}
