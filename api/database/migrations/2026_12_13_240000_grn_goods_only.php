<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A GRN is goods only: its own date (`grn_date`); the supplier's invoice number, its date and the advance
 * tax belong to the supplier invoice (posted separately). Withholding rates carry no date.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('grns')->whereNull('invoice_date')->update(['invoice_date' => DB::raw('DATE(created_at)')]);
        Schema::table('grns', function (Blueprint $t) {
            $t->renameColumn('invoice_date', 'grn_date');
        });
        Schema::table('grns', function (Blueprint $t) {
            $t->dropColumn(['supplier_invoice_no', 'other_charges']);
        });
        Schema::table('withholding_tax_rates', fn (Blueprint $t) => $t->dropColumn('effective_from'));
    }

    public function down(): void
    {
        Schema::table('withholding_tax_rates', fn (Blueprint $t) => $t->date('effective_from')->nullable());
        Schema::table('grns', function (Blueprint $t) {
            $t->renameColumn('grn_date', 'invoice_date');
            $t->string('supplier_invoice_no', 50)->nullable();
            $t->bigInteger('other_charges')->default(0);
        });
    }
};
