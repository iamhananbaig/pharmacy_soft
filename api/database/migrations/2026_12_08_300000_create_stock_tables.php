<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Stock on hand, per branch, per batch, in base units.
        Schema::create('batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->string('batch_no', 50)->default('');
            $table->date('expiry_date')->nullable(); // null = doesn't expire (devices)
            $table->date('mfg_date')->nullable();
            $table->unsignedInteger('qty_on_hand')->default(0);
            // Paisa per BASE unit, so fractions of a paisa are kept (box Rs 285.50 / 100 tablets).
            $table->decimal('unit_cost', 14, 4)->default(0);
            $table->decimal('mrp', 14, 4)->nullable();
            $table->foreignId('supplier_id')->nullable()->constrained()->restrictOnDelete();
            $table->timestamps();
            $table->unique(['branch_id', 'product_id', 'batch_no', 'expiry_date']);
            $table->index(['branch_id', 'expiry_date']);
        });

        // Every stock change, one row per batch. Never updated or deleted.
        Schema::create('stock_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('batch_id')->constrained()->restrictOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->enum('source', [
                'opening', 'grn', 'sale', 'sale-return', 'void', 'adjustment', 'expiry',
                'purchase-return', 'count', 'transfer-out', 'transfer-in',
            ]);
            $table->integer('qty'); // signed, base units
            $table->unsignedInteger('balance_after'); // batch qty after this movement
            $table->decimal('unit_cost', 14, 4)->default(0); // paisa per base unit at the time
            $table->string('reference_type', 40)->nullable(); // StockImport, StockAdjustment, Sale…
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->string('note', 255)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('created_at')->nullable();
            $table->index(['branch_id', 'product_id', 'created_at']);
            $table->index(['reference_type', 'reference_id']);
        });

        // Per-branch settings for a product: reorder levels and shelf location.
        Schema::create('branch_products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('min_stock')->default(0); // base units; 0 = no alert
            $table->unsignedInteger('max_stock')->nullable();
            $table->string('rack', 30)->nullable();
            $table->timestamps();
            $table->unique(['branch_id', 'product_id']);
        });

        Schema::create('stock_adjustments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->enum('reason', ['damaged', 'lost', 'found', 'correction', 'expired', 'other']);
            $table->string('note', 500)->nullable();
            $table->bigInteger('value'); // signed paisa: what the change was worth at cost
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
            $table->index(['branch_id', 'created_at']);
        });

        // Opening stock uploads: draft (editable) → posted → (reversed).
        Schema::create('stock_imports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->enum('status', ['draft', 'posted', 'reversed'])->default('draft');
            $table->string('name', 150);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('posted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('posted_at')->nullable();
            $table->foreignId('reversed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reversed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('stock_import_rows', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_import_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('row_no');
            $table->json('raw')->nullable(); // what the file said, for the error list
            $table->foreignId('product_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('product_unit_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('batch_no', 50)->default('');
            $table->date('expiry_date')->nullable();
            $table->unsignedInteger('quantity')->default(0); // in product_unit
            $table->unsignedBigInteger('unit_cost')->nullable(); // paisa per product_unit
            $table->unsignedBigInteger('mrp')->nullable(); // paisa per product_unit
            $table->string('rack', 30)->nullable();
            $table->json('errors')->nullable();
            $table->json('warnings')->nullable();
            $table->foreignId('batch_id')->nullable()->constrained()->restrictOnDelete(); // set on post
            $table->timestamps();
            $table->index(['stock_import_id', 'row_no']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_import_rows');
        Schema::dropIfExists('stock_imports');
        Schema::dropIfExists('stock_adjustments');
        Schema::dropIfExists('branch_products');
        Schema::dropIfExists('stock_movements');
        Schema::dropIfExists('batches');
    }
};
