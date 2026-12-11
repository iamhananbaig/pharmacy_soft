<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sales, voids and returns post one summary voucher per branch per day (each), not one per bill.
 * Each bill / void / return keeps the voucher that holds it, so nothing posts twice and late ones
 * are picked up. Bills already posted one by one keep their vouchers.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales', function (Blueprint $t) {
            $t->foreignId('journal_entry_id')->nullable()->constrained()->restrictOnDelete();
            $t->foreignId('void_journal_entry_id')->nullable()->constrained('journal_entries')->restrictOnDelete();
        });
        Schema::table('sale_returns', fn (Blueprint $t) => $t->foreignId('journal_entry_id')->nullable()->constrained()->restrictOnDelete());

        foreach ([['sales', 'journal_entry_id', 'Sale', 'sale'], ['sales', 'void_journal_entry_id', 'Sale', 'sale-void'], ['sale_returns', 'journal_entry_id', 'SaleReturn', 'sale-return']] as [$table, $col, $source, $type]) {
            DB::table('journal_entries')->where('source_type', $source)->where('type', $type)->orderBy('id')
                ->each(fn ($e) => DB::table($table)->where('id', $e->source_id)->update([$col => $e->id]));
        }
    }

    public function down(): void
    {
        Schema::table('sale_returns', fn (Blueprint $t) => $t->dropConstrainedForeignId('journal_entry_id'));
        Schema::table('sales', function (Blueprint $t) {
            $t->dropConstrainedForeignId('void_journal_entry_id');
            $t->dropConstrainedForeignId('journal_entry_id');
        });
    }
};
