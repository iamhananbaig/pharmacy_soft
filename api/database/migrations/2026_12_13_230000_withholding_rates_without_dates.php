<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Withholding rates have no start date any more: the accountant picks the rate when paying, the newest
 * one switched on for the party's entity type is suggested, and an old rate is switched off. Each
 * deduction remembers the rate it used.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('withholding_tax_rates', fn (Blueprint $t) => $t->date('effective_from')->nullable()->change());
        Schema::table('withholding_deductions', function (Blueprint $t) {
            $t->foreignId('withholding_tax_rate_id')->nullable()->after('withholding_tax_id')->constrained()->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('withholding_deductions', fn (Blueprint $t) => $t->dropConstrainedForeignId('withholding_tax_rate_id'));
    }
};
