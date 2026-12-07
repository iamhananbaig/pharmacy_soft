<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('price_lists', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100)->unique();
            // Exactly one main list (created below). Others are overrides for a branch or a customer.
            $table->boolean('is_main')->default(false);
            // Override lists only: % off the resolved price for products the list doesn't price.
            $table->decimal('discount_percent', 5, 2)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('price_list_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('price_list_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_unit_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('price'); // paisa
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['price_list_id', 'product_unit_id']);
        });

        Schema::table('branches', function (Blueprint $table) {
            $table->foreignId('price_list_id')->nullable()->after('licence_no')->constrained()->restrictOnDelete();
        });

        $now = now();
        DB::table('price_lists')->insert([
            'name' => 'Main price list', 'is_main' => true, 'is_active' => true,
            'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    public function down(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            $table->dropConstrainedForeignId('price_list_id');
        });
        Schema::dropIfExists('price_list_items');
        Schema::dropIfExists('price_lists');
    }
};
