<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Back store: a branch can keep reserve stock away from the counter. A batch's total stays in
 * `qty_on_hand`; `reserve_qty` of it is in the back store, the rest on the shelf. Movements
 * say how much of their change was in the back store; moving between the two is a movement
 * with `source = move`, qty 0.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branches', fn (Blueprint $t) => $t->boolean('has_back_store')->default(false)->after('type'));
        Schema::table('batches', fn (Blueprint $t) => $t->unsignedInteger('reserve_qty')->default(0)->after('qty_on_hand'));
        Schema::table('stock_movements', function (Blueprint $t) {
            $t->integer('reserve_change')->default(0)->after('qty'); // signed, base units
            $t->unsignedInteger('reserve_after')->default(0)->after('balance_after');
        });
        DB::statement("ALTER TABLE stock_movements MODIFY source ENUM('opening', 'grn', 'sale', 'sale-return', 'void', 'adjustment', 'expiry', 'purchase-return', 'count', 'transfer-out', 'transfer-in', 'move') NOT NULL");
        Schema::table('branch_products', fn (Blueprint $t) => $t->unsignedInteger('shelf_min')->nullable()->after('max_stock')); // base units
        Schema::table('grns', fn (Blueprint $t) => $t->boolean('to_shelf')->default(false)->after('status'));
        Schema::table('stock_import_rows', fn (Blueprint $t) => $t->boolean('in_reserve')->default(false)->after('rack'));
    }

    public function down(): void
    {
        Schema::table('stock_import_rows', fn (Blueprint $t) => $t->dropColumn('in_reserve'));
        Schema::table('grns', fn (Blueprint $t) => $t->dropColumn('to_shelf'));
        Schema::table('branch_products', fn (Blueprint $t) => $t->dropColumn('shelf_min'));
        DB::table('stock_movements')->where('source', 'move')->delete();
        DB::statement("ALTER TABLE stock_movements MODIFY source ENUM('opening', 'grn', 'sale', 'sale-return', 'void', 'adjustment', 'expiry', 'purchase-return', 'count', 'transfer-out', 'transfer-in') NOT NULL");
        Schema::table('stock_movements', fn (Blueprint $t) => $t->dropColumn(['reserve_change', 'reserve_after']));
        Schema::table('batches', fn (Blueprint $t) => $t->dropColumn('reserve_qty'));
        Schema::table('branches', fn (Blueprint $t) => $t->dropColumn('has_back_store'));
    }
};
