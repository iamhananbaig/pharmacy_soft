<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cash closing: the notes counted (`denominations`: note value → how many), and the card check —
 * card payments the till took in the shift against the slips counted and the terminal's
 * settlement report total.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cash_closings', function (Blueprint $t) {
            $t->json('denominations')->nullable()->after('counted_cash');
            $t->unsignedInteger('card_count')->default(0)->after('non_cash_amount'); // card payments at the till
            $t->bigInteger('card_amount')->default(0)->after('card_count');
            $t->unsignedInteger('card_slips')->nullable()->after('card_amount'); // counted; null = not checked
            $t->bigInteger('card_settled')->nullable()->after('card_slips'); // terminal settlement report total
            $t->bigInteger('card_variance')->nullable()->after('card_settled'); // settled − card_amount
        });
    }

    public function down(): void
    {
        Schema::table('cash_closings', fn (Blueprint $t) => $t->dropColumn(['denominations', 'card_count', 'card_amount', 'card_slips', 'card_settled', 'card_variance']));
    }
};
