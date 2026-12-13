<?php

use App\Support\ChartOfAccounts;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Adjustments chosen when paying (tax withheld at a picked rate on picked invoices, discount received,
 * advance tax, other): kept on the payment; withholding rates can be switched off; expense bills can
 * carry advance tax and be for capital work (an asset account).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('withholding_tax_rates', fn (Blueprint $t) => $t->boolean('is_active')->default(true)->after('non_filer_rate'));
        Schema::table('supplier_payments', fn (Blueprint $t) => $t->json('adjustments')->nullable()->after('tax_withheld'));
        Schema::table('expense_payments', fn (Blueprint $t) => $t->json('adjustments')->nullable()->after('tax_withheld'));
        Schema::table('expense_bills', fn (Blueprint $t) => $t->bigInteger('advance_tax')->default(0)->after('amount'));
        if (DB::table('accounts')->exists()) {
            ChartOfAccounts::install(); // 4920 Discount received
        }
    }

    public function down(): void
    {
        Schema::table('expense_bills', fn (Blueprint $t) => $t->dropColumn('advance_tax'));
        Schema::table('expense_payments', fn (Blueprint $t) => $t->dropColumn('adjustments'));
        Schema::table('supplier_payments', fn (Blueprint $t) => $t->dropColumn('adjustments'));
        Schema::table('withholding_tax_rates', fn (Blueprint $t) => $t->dropColumn('is_active'));
    }
};
