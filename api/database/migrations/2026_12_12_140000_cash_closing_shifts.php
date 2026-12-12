<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Shift closings: a cashier's drawer can be counted several times a day. Each closing covers
 * what happened after the previous one (`period_from`, exclusive) up to `period_to`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cash_closings', function (Blueprint $t) {
            $t->unsignedSmallInteger('shift')->default(1)->after('user_id');
            $t->dateTime('period_from')->nullable()->after('shift'); // null = start of the day
            $t->dateTime('period_to')->nullable()->after('period_from');
        });
        DB::table('cash_closings')->update(['period_to' => DB::raw('created_at')]);
        Schema::table('cash_closings', function (Blueprint $t) {
            $t->dateTime('period_to')->nullable(false)->change();
            // Add the new key first: the branch foreign key needs an index starting with branch_id.
            $t->unique(['branch_id', 'date', 'user_id', 'shift']);
            $t->dropUnique(['branch_id', 'date', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::table('cash_closings', function (Blueprint $t) {
            $t->unique(['branch_id', 'date', 'user_id']);
            $t->dropUnique(['branch_id', 'date', 'user_id', 'shift']);
            $t->dropColumn(['shift', 'period_from', 'period_to']);
        });
    }
};
