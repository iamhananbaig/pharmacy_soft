<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Off: the deal is a "package" the cashier picks at the till (search, or "deal available —
 * apply"); it never applies by itself. On (default): applied by itself, and can be taken off a bill.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('deals', fn (Blueprint $t) => $t->boolean('auto_apply')->default(true)->after('is_active'));
    }

    public function down(): void
    {
        Schema::table('deals', fn (Blueprint $t) => $t->dropColumn('auto_apply'));
    }
};
