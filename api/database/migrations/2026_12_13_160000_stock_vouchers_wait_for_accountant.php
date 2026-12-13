<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * GRNs, purchase returns, stock adjustments and opening stock now wait for the accountant to post
 * their vouchers (Accounts → Vouchers to post). Holding starts now: documents posted before this
 * are already in the books and are not listed.
 */
return new class extends Migration
{
    public function up(): void
    {
        $row = DB::table('settings')->where('key', 'accounts')->first();
        $value = $row ? (json_decode($row->value, true) ?: []) : [];
        $value['stock_vouchers'] = 'review';
        $value['stock_vouchers_since'] = now()->toDateTimeString();
        DB::table('settings')->updateOrInsert(['key' => 'accounts'], ['value' => json_encode($value), 'updated_at' => now()]);
    }

    public function down(): void
    {
        $row = DB::table('settings')->where('key', 'accounts')->first();
        if ($row) {
            $value = json_decode($row->value, true) ?: [];
            unset($value['stock_vouchers'], $value['stock_vouchers_since']);
            DB::table('settings')->where('key', 'accounts')->update(['value' => json_encode($value)]);
        }
    }
};
