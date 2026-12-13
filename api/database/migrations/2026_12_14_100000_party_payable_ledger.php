<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A party's own payable ledger: expenses owed to it are credited there (null = Expenses payable). Each bill keeps
 * the ledger it was recorded in, so its payment debits the same account even if the party's ledger changes later.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('suppliers', fn (Blueprint $t) => $t->foreignId('payable_account_id')->nullable()->after('for_goods')->constrained('accounts')->restrictOnDelete());
        Schema::table('expense_bills', fn (Blueprint $t) => $t->foreignId('payable_account_id')->nullable()->after('account_id')->constrained('accounts')->restrictOnDelete());
        DB::table('expense_bills')->update(['payable_account_id' => DB::table('accounts')->where('system_key', 'expenses_payable')->value('id')]);
    }

    public function down(): void
    {
        Schema::table('expense_bills', fn (Blueprint $t) => $t->dropConstrainedForeignId('payable_account_id'));
        Schema::table('suppliers', fn (Blueprint $t) => $t->dropConstrainedForeignId('payable_account_id'));
    }
};
