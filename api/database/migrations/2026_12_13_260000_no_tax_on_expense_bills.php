<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The accountant picks the withholding rate when paying: expense bills and accounts no longer carry a tax. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('expense_bills', fn (Blueprint $t) => $t->dropConstrainedForeignId('withholding_tax_id'));
        Schema::table('accounts', fn (Blueprint $t) => $t->dropConstrainedForeignId('withholding_tax_id'));
    }

    public function down(): void
    {
        Schema::table('accounts', fn (Blueprint $t) => $t->foreignId('withholding_tax_id')->nullable()->after('kind')->constrained()->nullOnDelete());
        Schema::table('expense_bills', fn (Blueprint $t) => $t->foreignId('withholding_tax_id')->nullable()->after('amount')->constrained()->restrictOnDelete());
    }
};
