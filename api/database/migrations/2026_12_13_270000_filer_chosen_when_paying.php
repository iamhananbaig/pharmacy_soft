<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Filer or non-filer is chosen on each tax row when paying (no default) — not kept on suppliers or payees. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('suppliers', fn (Blueprint $t) => $t->dropColumn(['income_tax_filer', 'sales_tax_filer']));
        Schema::table('payees', fn (Blueprint $t) => $t->dropColumn('income_tax_filer'));
    }

    public function down(): void
    {
        Schema::table('suppliers', function (Blueprint $t) {
            $t->boolean('income_tax_filer')->default(true);
            $t->boolean('sales_tax_filer')->default(true);
        });
        Schema::table('payees', fn (Blueprint $t) => $t->boolean('income_tax_filer')->default(true));
    }
};
