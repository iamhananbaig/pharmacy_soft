<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Deals the till applies by itself (DealService):
 *   buy_get     — buy `buy_qty` get `get_qty` free (of the same products, or of the `get` items)
 *   product_off — `percent` off, or `amount` paisa off each item unit, of the listed products
 *   bundle      — the listed items together (each `quantity` of its unit) for `amount` paisa
 *   bill_off    — `percent` or `amount` off a bill of at least `min_total`
 * Item quantities count in the item's pack (`product_unit_id`); other packs of the product
 * count by their size. `branch_ids` null = every branch. Sales keep what each deal took off.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('deals', function (Blueprint $t) {
            $t->id();
            $t->string('name', 100);
            $t->string('type', 20);
            $t->boolean('is_active')->default(true);
            $t->date('starts_on')->nullable();
            $t->date('ends_on')->nullable();
            $t->json('branch_ids')->nullable();
            $t->unsignedInteger('buy_qty')->nullable();
            $t->unsignedInteger('get_qty')->nullable();
            $t->decimal('percent', 5, 2)->nullable();
            $t->bigInteger('amount')->nullable();
            $t->bigInteger('min_total')->nullable();
            $t->string('notes', 255)->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });
        Schema::create('deal_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('deal_id')->constrained()->cascadeOnDelete();
            $t->foreignId('product_id')->constrained()->restrictOnDelete();
            $t->foreignId('product_unit_id')->constrained()->restrictOnDelete();
            $t->unsignedInteger('quantity')->default(1);
            $t->string('role', 10)->default('buy'); // buy | get
        });
        Schema::table('sale_items', fn (Blueprint $t) => $t->bigInteger('deal_discount')->default(0)->after('discount_amount'));
        Schema::create('sale_deals', function (Blueprint $t) {
            $t->id();
            $t->foreignId('sale_id')->constrained()->cascadeOnDelete();
            $t->foreignId('deal_id')->constrained()->restrictOnDelete();
            $t->string('name', 100);
            $t->bigInteger('discount');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sale_deals');
        Schema::table('sale_items', fn (Blueprint $t) => $t->dropColumn('deal_discount'));
        Schema::dropIfExists('deal_items');
        Schema::dropIfExists('deals');
    }
};
