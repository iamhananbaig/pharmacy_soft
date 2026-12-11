<?php

use App\Support\ChartOfAccounts;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Automatic entries: which bank / wallet a payment went through (`account_id`), cash a supplier
 * was paid from a cashier's drawer (`drawer_user_id`), what was paid out of a drawer at cash
 * closing (`payouts`), and two accounts the app posts to (till payments with no account set,
 * customer / supplier balance adjustments).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('supplier_payments', function (Blueprint $t) {
            $t->foreignId('account_id')->nullable()->after('method')->constrained()->restrictOnDelete();
            $t->foreignId('drawer_user_id')->nullable()->after('account_id')->constrained('users')->restrictOnDelete();
        });
        Schema::table('customer_payments', fn (Blueprint $t) => $t->foreignId('account_id')->nullable()->after('method')->constrained()->restrictOnDelete());
        Schema::table('cash_closings', fn (Blueprint $t) => $t->bigInteger('payouts')->default(0)->after('receipts'));
        ChartOfAccounts::install();
    }

    public function down(): void
    {
        Schema::table('cash_closings', fn (Blueprint $t) => $t->dropColumn('payouts'));
        Schema::table('customer_payments', fn (Blueprint $t) => $t->dropConstrainedForeignId('account_id'));
        Schema::table('supplier_payments', function (Blueprint $t) {
            $t->dropConstrainedForeignId('drawer_user_id');
            $t->dropConstrainedForeignId('account_id');
        });
        // The two accounts stay if anything posted to them; otherwise they go.
        foreach (['till_suspense', 'balance_adjustments'] as $key) {
            $id = DB::table('accounts')->where('system_key', $key)->value('id');
            if ($id && ! DB::table('journal_lines')->where('account_id', $id)->exists()) {
                DB::table('accounts')->where('id', $id)->delete();
            }
        }
    }
};
