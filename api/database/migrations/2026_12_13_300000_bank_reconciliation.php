<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Bank reconciliation: the date a bank / wallet line showed on the statement (null = not cleared yet). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('journal_lines', function (Blueprint $t) {
            $t->date('cleared_on')->nullable()->after('memo');
            $t->index(['account_id', 'cleared_on']);
        });
    }

    public function down(): void
    {
        Schema::table('journal_lines', function (Blueprint $t) {
            $t->dropIndex(['account_id', 'cleared_on']);
            $t->dropColumn('cleared_on');
        });
    }
};
