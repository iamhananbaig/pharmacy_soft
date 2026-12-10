<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A discount on the whole bill (% or Rs), spread over its lines (`sale_items.bill_discount`
 * is each line's share), and products that are never discounted (`is_discountable`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', fn (Blueprint $t) => $t->boolean('is_discountable')->default(true)->after('allow_loose_sale'));
        Schema::table('sales', function (Blueprint $t) {
            $t->string('bill_discount_type', 10)->nullable()->after('discount_total'); // percent | amount
            $t->decimal('bill_discount_value', 12, 2)->nullable()->after('bill_discount_type'); // % or paisa
        });
        Schema::table('sale_items', fn (Blueprint $t) => $t->bigInteger('bill_discount')->default(0)->after('deal_discount'));
        Schema::table('discount_requests', fn (Blueprint $t) => $t->json('bill_discount')->nullable()->after('items'));
    }

    public function down(): void
    {
        Schema::table('discount_requests', fn (Blueprint $t) => $t->dropColumn('bill_discount'));
        Schema::table('sale_items', fn (Blueprint $t) => $t->dropColumn('bill_discount'));
        Schema::table('sales', fn (Blueprint $t) => $t->dropColumn(['bill_discount_type', 'bill_discount_value']));
        Schema::table('products', fn (Blueprint $t) => $t->dropColumn('is_discountable'));
    }
};
