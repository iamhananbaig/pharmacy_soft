<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A cash refund is rounded to the rupee like a bill: `total` is what was paid out, `rounding` the difference to the items. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sale_returns', fn (Blueprint $t) => $t->integer('rounding')->default(0)->after('total'));
    }

    public function down(): void
    {
        Schema::table('sale_returns', fn (Blueprint $t) => $t->dropColumn('rounding'));
    }
};
