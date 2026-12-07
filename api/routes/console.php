<?php

use App\Models\RefreshToken;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('auth:prune-tokens', function () {
    // Revoked or expired refresh tokens are only kept a week for reuse detection.
    $deleted = RefreshToken::where('family_expires_at', '<', now()->subWeek())
        ->orWhere(fn ($q) => $q->where('expires_at', '<', now()->subWeek()))
        ->orWhere(fn ($q) => $q->whereNotNull('revoked_at')->where('revoked_at', '<', now()->subWeek()))
        ->delete();
    $this->info("Deleted {$deleted} old refresh tokens.");
})->purpose('Delete refresh tokens that expired or were revoked over a week ago');

Schedule::command('auth:prune-tokens')->dailyAt('03:30');
