<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Advance income tax (236H) is entered on the supplier invoice, not the GRN: the invoice must equal
 * the GRN total + its advance tax; posting it adds the tax to what is owed (Dr Advance income tax).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('supplier_invoices', function (Blueprint $t) {
            $t->bigInteger('advance_tax')->default(0)->after('sales_tax');
        });
        DB::statement("ALTER TABLE supplier_ledger_entries MODIFY type ENUM('opening','grn','grn-reversal','payment','payment-void','return','adjustment','invoice-difference','invoice-difference-void','invoice-advance-tax','invoice-advance-tax-void') NOT NULL");
    }

    public function down(): void
    {
        DB::statement("ALTER TABLE supplier_ledger_entries MODIFY type ENUM('opening','grn','grn-reversal','payment','payment-void','return','adjustment','invoice-difference','invoice-difference-void') NOT NULL");
        Schema::table('supplier_invoices', fn (Blueprint $t) => $t->dropColumn('advance_tax'));
    }
};
