<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What each supplier sells us: their code, the last price paid, the preferred source.
        Schema::create('supplier_products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->string('supplier_sku', 50)->nullable();
            $table->decimal('last_cost', 14, 4)->nullable(); // trade price, paisa per BASE unit (before discount / bonus)
            $table->decimal('last_discount_percent', 5, 2)->nullable();
            $table->date('last_received_at')->nullable();
            $table->boolean('is_preferred')->default(false); // at most one per product (enforced in code)
            $table->timestamps();
            $table->unique(['supplier_id', 'product_id']);
            $table->index(['product_id', 'is_preferred']);
        });

        Schema::create('purchase_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('supplier_id')->constrained()->restrictOnDelete();
            $table->string('number', 30)->unique();
            $table->enum('status', ['draft', 'sent', 'partial', 'received', 'closed', 'cancelled'])->default('draft');
            $table->date('expected_date')->nullable();
            $table->string('notes', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
            $table->index(['branch_id', 'status']);
        });

        Schema::create('purchase_order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('purchase_order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->foreignId('product_unit_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('quantity'); // in product_unit
            $table->unsignedInteger('bonus_qty')->default(0); // free units agreed, in product_unit
            $table->unsignedBigInteger('unit_cost')->nullable(); // expected, paisa per product_unit
            $table->unsignedInteger('received_qty')->default(0); // BASE units received on posted GRNs (paid only)
            $table->timestamps();
        });

        // Goods received notes: draft (editable, survives reloads) → posted → (reversed).
        Schema::create('grns', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('supplier_id')->constrained()->restrictOnDelete();
            $table->foreignId('purchase_order_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('number', 30)->unique();
            $table->enum('status', ['draft', 'posted', 'reversed'])->default('draft');
            $table->string('supplier_invoice_no', 50)->nullable();
            $table->date('invoice_date')->nullable();
            $table->unsignedBigInteger('discount')->default(0); // invoice-level, spread over the lines' cost
            $table->unsignedBigInteger('other_charges')->default(0); // e.g. advance tax: payable, not stock cost
            $table->unsignedBigInteger('total')->default(0); // payable, set on post
            $table->string('notes', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('posted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('posted_at')->nullable();
            $table->foreignId('reversed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reversed_at')->nullable();
            $table->timestamps();
            $table->index(['branch_id', 'status']);
            $table->index(['supplier_id', 'supplier_invoice_no']);
        });

        Schema::create('grn_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('grn_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->foreignId('product_unit_id')->constrained()->restrictOnDelete();
            $table->foreignId('purchase_order_item_id')->nullable()->constrained()->nullOnDelete();
            $table->string('batch_no', 50)->default('');
            $table->date('expiry_date')->nullable();
            $table->unsignedInteger('quantity')->default(0); // paid, in product_unit
            $table->unsignedInteger('bonus_qty')->default(0); // free, in product_unit
            $table->unsignedBigInteger('unit_cost')->nullable(); // trade price, paisa per product_unit
            $table->decimal('discount_percent', 5, 2)->default(0);
            $table->unsignedBigInteger('mrp')->nullable(); // paisa per product_unit
            $table->decimal('base_cost', 14, 4)->nullable(); // set on post: what one base unit really cost
            $table->foreignId('batch_id')->nullable()->constrained()->restrictOnDelete(); // set on post
            $table->timestamps();
            $table->index(['product_id', 'batch_id']);
        });

        // Stock sent back to a supplier. Posted when created.
        Schema::create('purchase_returns', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('supplier_id')->constrained()->restrictOnDelete();
            $table->string('number', 30)->unique();
            $table->enum('reason', ['expired', 'near-expiry', 'damaged', 'wrong-item', 'excess', 'other']);
            $table->string('notes', 500)->nullable();
            $table->unsignedBigInteger('total'); // credit expected from the supplier, paisa
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['branch_id', 'created_at']);
        });

        Schema::create('purchase_return_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('purchase_return_id')->constrained()->cascadeOnDelete();
            $table->foreignId('batch_id')->constrained()->restrictOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->foreignId('product_unit_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('quantity'); // in product_unit
            $table->unsignedBigInteger('unit_price'); // credit, paisa per product_unit
            $table->unsignedBigInteger('amount');
            $table->timestamps();
        });

        Schema::create('supplier_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('supplier_id')->constrained()->restrictOnDelete();
            $table->string('number', 30)->unique();
            $table->date('payment_date');
            $table->unsignedBigInteger('amount');
            $table->enum('method', ['cash', 'cheque', 'bank', 'other']);
            $table->string('reference', 100)->nullable(); // cheque no., transfer id
            $table->string('notes', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('voided_at')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('void_reason', 255)->nullable();
            $table->timestamps();
            $table->index(['branch_id', 'supplier_id', 'payment_date']);
        });

        // What each branch owes each supplier. Append-only; + = we owe more.
        Schema::create('supplier_ledger_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('supplier_id')->constrained()->restrictOnDelete();
            $table->date('entry_date');
            $table->enum('type', ['opening', 'grn', 'grn-reversal', 'payment', 'payment-void', 'return', 'adjustment']);
            $table->bigInteger('amount'); // signed paisa
            $table->string('description', 255);
            $table->string('reference_type', 40)->nullable(); // Grn, SupplierPayment, PurchaseReturn
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();
            $table->index(['branch_id', 'supplier_id', 'entry_date']);
        });
    }

    public function down(): void
    {
        foreach (['supplier_ledger_entries', 'supplier_payments', 'purchase_return_items', 'purchase_returns', 'grn_items', 'grns', 'purchase_order_items', 'purchase_orders', 'supplier_products'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
