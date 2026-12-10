<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Discount limit per branch (null = the shop-wide `sales.max_discount_percent`), and requests
 * to a manager for a bill whose discount goes over it. An approved request is used once, by
 * the bill it was asked for (`client_ref`), and the sale keeps a link to it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branches', fn (Blueprint $t) => $t->decimal('max_discount_percent', 5, 2)->nullable()->after('has_back_store'));

        Schema::create('discount_requests', function (Blueprint $t) {
            $t->id();
            $t->foreignId('branch_id')->constrained()->restrictOnDelete();
            $t->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $t->uuid('client_ref');
            $t->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            // What the till asked: [{ product_unit_id, quantity, discount_percent }] and how it looked: lines for the manager.
            $t->json('items');
            $t->json('lines');
            $t->bigInteger('gross')->default(0);
            $t->bigInteger('discount')->default(0);
            $t->decimal('limit_percent', 5, 2);
            $t->string('note', 255)->nullable();
            $t->string('status', 20)->default('pending'); // pending | approved | rejected | used | cancelled
            $t->foreignId('reviewed_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->string('review_note', 255)->nullable();
            $t->timestamp('reviewed_at')->nullable();
            $t->foreignId('sale_id')->nullable()->constrained()->nullOnDelete();
            $t->timestamps();
            $t->index(['branch_id', 'status']);
            $t->index('client_ref');
        });

        Schema::table('sales', fn (Blueprint $t) => $t->foreignId('discount_request_id')->nullable()->after('price_list_id')->constrained()->nullOnDelete());
    }

    public function down(): void
    {
        Schema::table('sales', fn (Blueprint $t) => $t->dropConstrainedForeignId('discount_request_id'));
        Schema::dropIfExists('discount_requests');
        Schema::table('branches', fn (Blueprint $t) => $t->dropColumn('max_discount_percent'));
    }
};
