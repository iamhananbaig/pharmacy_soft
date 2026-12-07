<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable
{
    use HasRoles;

    public const SUPER_ADMIN = 'super-admin';

    protected $fillable = ['name', 'email', 'password', 'is_active', 'token_version', 'last_login_at'];

    protected $hidden = ['password'];

    protected $attributes = ['is_active' => true, 'token_version' => 0];

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'is_active' => 'boolean',
            'token_version' => 'integer',
            'last_login_at' => 'datetime',
        ];
    }

    public function branches(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'user_branches');
    }

    public function refreshTokens(): HasMany
    {
        return $this->hasMany(RefreshToken::class);
    }

    public function isSuperAdmin(): bool
    {
        return $this->hasRole(self::SUPER_ADMIN);
    }

    /** Super-admins and `branches:all` holders may work in every branch. */
    public function hasAllBranches(): bool
    {
        return $this->isSuperAdmin() || $this->hasPermissionTo('branches:all');
    }

    public function canUseBranch(Branch $branch): bool
    {
        return $branch->is_active
            && ($this->hasAllBranches() || $this->branches->contains('id', $branch->id));
    }

    /** Branches the user can switch to. */
    public function availableBranches()
    {
        return $this->hasAllBranches()
            ? Branch::where('is_active', true)->orderBy('code')->get()
            : $this->branches->where('is_active', true)->sortBy('code')->values();
    }

    /** Invalidates every access token at once and revokes all refresh tokens. */
    public function signOutEverywhere(): void
    {
        $this->increment('token_version');
        $this->refreshTokens()->whereNull('revoked_at')->update(['revoked_at' => now()]);
    }
}
