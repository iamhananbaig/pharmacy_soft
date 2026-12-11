<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Card / wallet settlements. Each till payment keeps the bank's fee (its method's % at the time
 * of the sale); a settlement is money the bank / provider paid out, covering one or more days of
 * takings (clubbed after holidays) — in full or short. Bank charges becomes an account the app posts to.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sale_payments', fn (Blueprint $t) => $t->unsignedBigInteger('fee')->default(0)->after('amount'));

        Schema::create('settlements', function (Blueprint $t) {
            $t->id();
            $t->string('number', 30)->unique();
            $t->string('method', 20);
            $t->foreignId('clearing_account_id')->constrained('accounts')->restrictOnDelete();
            $t->foreignId('bank_account_id')->constrained('accounts')->restrictOnDelete();
            $t->date('settlement_date');
            $t->unsignedBigInteger('received');
            $t->unsignedBigInteger('written_off')->default(0);
            $t->string('reference', 60)->nullable();
            $t->string('notes', 255)->nullable();
            $t->foreignId('journal_entry_id')->nullable()->constrained()->restrictOnDelete();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('reversed_at')->nullable();
            $t->foreignId('reversed_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->index(['method', 'settlement_date']);
        });

        Schema::create('settlement_days', function (Blueprint $t) {
            $t->id();
            $t->foreignId('settlement_id')->constrained()->cascadeOnDelete();
            $t->foreignId('branch_id')->constrained()->restrictOnDelete();
            $t->date('date');
            $t->unsignedBigInteger('amount');
            $t->index(['branch_id', 'date']);
        });

        DB::table('accounts')->where('code', '6160')->whereNull('system_key')->update(['system_key' => 'bank_charges']);
    }

    public function down(): void
    {
        DB::table('accounts')->where('system_key', 'bank_charges')->update(['system_key' => null]);
        Schema::dropIfExists('settlement_days');
        Schema::dropIfExists('settlements');
        Schema::table('sale_payments', fn (Blueprint $t) => $t->dropColumn('fee'));
    }
};
