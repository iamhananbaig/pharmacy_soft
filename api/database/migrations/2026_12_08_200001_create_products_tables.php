<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->string('code', 20)->unique();
            $table->string('name', 150);
            $table->string('strength', 50)->nullable();
            $table->string('dosage_form', 30)->nullable();
            // Lowercased "name strength" without punctuation: duplicate detection on import.
            $table->string('match_key', 200)->index();
            $table->foreignId('generic_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('manufacturer_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('category_id')->nullable()->constrained()->restrictOnDelete();
            $table->boolean('allow_loose_sale')->default(true);
            $table->boolean('is_prescription')->default(false);
            // FBR provision: sales tax rate (%) and PCT/HS code. 0 = no tax.
            $table->decimal('tax_rate', 5, 2)->default(0);
            $table->string('pct_code', 20)->nullable();
            $table->string('notes', 500)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->index('name');
        });

        // Pack hierarchy. Stock is held in base units (multiplier 1).
        Schema::create('product_units', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->string('name', 30);
            $table->unsignedInteger('multiplier');
            $table->boolean('is_purchase_unit')->default(false);
            $table->boolean('is_sale_unit')->default(true);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['product_id', 'multiplier']);
        });

        Schema::create('product_barcodes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->foreignId('product_unit_id')->constrained()->cascadeOnDelete();
            $table->string('barcode', 64)->unique();
            $table->enum('type', ['manufacturer', 'gs1', 'internal'])->default('manufacturer');
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_barcodes');
        Schema::dropIfExists('product_units');
        Schema::dropIfExists('products');
    }
};
