<?php

use App\Models\RefreshToken;
use App\Services\Bookkeeper;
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

Artisan::command('accounts:post-sales {--until= : Last day to post (Y-m-d); default yesterday}', function (Bookkeeper $books) {
    // Each branch's day: one voucher for its sales, one for its voids, one for its refunds — unless the
    // accountant posts them (Accounts settings): then they wait in Vouchers to post.
    if (Bookkeeper::reviewed()) {
        $this->info('The accountant posts the day vouchers (Vouchers to post) — nothing posted.');

        return;
    }
    $posted = $books->postPending($this->option('until') ?: null);
    $this->info('Posted '.count($posted).' daily sales / void / refund voucher(s).');
})->purpose('Post the daily sales, void and refund vouchers of days not yet in the books');

Schedule::command('auth:prune-tokens')->dailyAt('03:30');
Schedule::command('accounts:post-sales')->dailyAt('00:15');
