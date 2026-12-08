<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Credit and corporate accounts (global: usable at every branch). Walk-in sales have no customer.
        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->string('code', 20)->unique(); // C00001, also printed on the account card
            $table->enum('type', ['credit', 'corporate'])->default('credit');
            $table->string('name', 150);
            $table->string('phone', 30)->nullable();
            $table->string('cnic', 20)->nullable();
            $table->string('ntn', 30)->nullable();
            $table->string('address')->nullable();
            $table->unsignedBigInteger('credit_limit')->nullable(); // paisa; null = no limit
            $table->unsignedSmallInteger('payment_terms_days')->default(30);
            $table->foreignId('price_list_id')->nullable()->constrained()->nullOnDelete(); // corporate rates
            $table->boolean('is_on_hold')->default(false);
            $table->string('notes', 500)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->index('name');
        });

        // People allowed to buy on a corporate account.
        Schema::create('customer_contacts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            $table->string('employee_no', 50)->nullable();
            $table->string('phone', 30)->nullable();
            $table->unsignedBigInteger('monthly_limit')->nullable(); // paisa; null = none
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('sales', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->string('number', 30)->unique();
            $table->uuid('client_ref'); // idempotency key from the till
            $table->foreignId('user_id')->constrained()->restrictOnDelete(); // cashier
            $table->foreignId('customer_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('customer_contact_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('price_list_id')->nullable()->constrained()->nullOnDelete(); // customer's list used
            $table->string('patient_name', 100)->nullable();
            $table->string('doctor_name', 100)->nullable();
            $table->string('reference', 50)->nullable(); // slip / employee no.
            $table->bigInteger('subtotal'); // Σ qty × price, before discounts
            $table->bigInteger('discount_total')->default(0);
            $table->bigInteger('tax_total')->default(0); // included in the prices
            $table->integer('rounding')->default(0); // to the whole rupee
            $table->bigInteger('total');
            $table->bigInteger('credit_amount')->default(0); // part put on the customer's account
            $table->bigInteger('amount_received')->nullable(); // cash tendered
            $table->bigInteger('change')->default(0);
            $table->string('notes', 255)->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            // FBR provision (§5): nothing is submitted while the provider is Noop.
            $table->string('fiscal_invoice_no', 100)->nullable();
            $table->enum('fiscal_status', ['not_required', 'pending', 'submitted', 'failed'])->default('not_required');
            $table->timestamp('fiscal_submitted_at')->nullable();
            $table->timestamps();
            $table->unique(['branch_id', 'client_ref']);
            $table->index(['branch_id', 'created_at']);
            $table->index(['user_id', 'created_at']);
            $table->index(['customer_id', 'created_at']);
        });

        Schema::create('sale_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sale_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->foreignId('product_unit_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('quantity'); // in product_unit
            $table->unsignedInteger('base_qty'); // quantity × multiplier
            $table->unsignedBigInteger('unit_price'); // paisa per product_unit, as resolved
            $table->foreignId('price_list_id')->nullable()->constrained()->nullOnDelete();
            $table->string('price_source', 10); // customer · branch · main
            $table->decimal('discount_percent', 5, 2)->default(0);
            $table->unsignedBigInteger('discount_amount')->default(0);
            $table->decimal('tax_rate', 5, 2)->default(0);
            $table->unsignedBigInteger('tax_amount')->default(0);
            $table->unsignedBigInteger('total'); // after discount, tax included
            $table->unsignedBigInteger('cost'); // at batch cost, paisa
            $table->boolean('above_mrp')->default(false);
            $table->unsignedInteger('returned_qty')->default(0); // base units
            $table->timestamps();
        });

        // Which batches a line came from (FEFO, or the scanned batch).
        Schema::create('sale_item_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sale_item_id')->constrained()->cascadeOnDelete();
            $table->foreignId('batch_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('qty'); // base units
            $table->unsignedInteger('returned_qty')->default(0);
            $table->decimal('unit_cost', 14, 4);
        });

        Schema::create('sale_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sale_id')->constrained()->cascadeOnDelete();
            $table->string('method', 20); // cash · card · jazzcash · easypaisa · bank_transfer · credit
            $table->unsignedBigInteger('amount');
            $table->string('reference', 100)->nullable();
            $table->index(['method']);
        });

        Schema::create('sale_returns', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('sale_id')->constrained()->restrictOnDelete();
            $table->string('number', 30)->unique();
            $table->uuid('client_ref')->nullable();
            $table->string('reason', 255)->nullable();
            $table->string('refund_method', 20); // cash · card · … · credit (to the account)
            $table->unsignedBigInteger('total');
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->timestamps();
            $table->unique(['branch_id', 'client_ref']);
            $table->index(['branch_id', 'created_at']);
        });

        Schema::create('sale_return_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sale_return_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sale_item_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('base_qty');
            $table->unsignedBigInteger('amount');
        });

        Schema::create('void_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sale_id')->constrained()->restrictOnDelete();
            $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $table->string('reason', 255);
            $table->enum('status', ['pending', 'approved', 'rejected'])->default('pending');
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('review_note', 255)->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'created_at']);
        });

        // What each customer owes (all branches together). Append-only; + = owes more.
        Schema::create('customer_ledger_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('customer_contact_id')->nullable()->constrained()->nullOnDelete();
            $table->date('entry_date');
            $table->enum('type', ['opening', 'sale', 'sale-void', 'return', 'payment', 'payment-void', 'adjustment']);
            $table->bigInteger('amount');
            $table->string('description', 255);
            $table->string('reference_type', 40)->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();
            $table->index(['customer_id', 'entry_date']);
        });

        Schema::create('customer_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->string('number', 30)->unique();
            $table->date('payment_date');
            $table->unsignedBigInteger('amount');
            $table->string('method', 20);
            $table->string('reference', 100)->nullable();
            $table->string('notes', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('voided_at')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('void_reason', 255)->nullable();
            $table->timestamps();
            $table->index(['branch_id', 'created_at']);
        });

        // One drawer (cashier × day × branch), counted and closed.
        Schema::create('cash_closings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->date('date');
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('sales_count');
            $table->bigInteger('gross_amount');
            $table->unsignedInteger('voided_count');
            $table->bigInteger('voided_amount');
            $table->bigInteger('refunds'); // cash paid back on returns
            $table->bigInteger('receipts'); // cash received on customer accounts
            $table->bigInteger('credit_amount'); // sold on account (not in the drawer)
            $table->bigInteger('non_cash_amount');
            $table->bigInteger('expected_cash');
            $table->bigInteger('opening_float')->default(0);
            $table->bigInteger('counted_cash');
            $table->bigInteger('variance');
            $table->string('note', 255)->nullable();
            $table->foreignId('closed_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['branch_id', 'date', 'user_id']);
        });

        // Outbox for a future FBR provider: one row per sale it should report.
        Schema::create('fiscal_submissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sale_id')->constrained()->restrictOnDelete();
            $table->string('provider', 30);
            $table->enum('status', ['pending', 'submitted', 'failed'])->default('pending');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->json('request')->nullable();
            $table->json('response')->nullable();
            $table->string('last_error', 500)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['fiscal_submissions', 'cash_closings', 'customer_payments', 'customer_ledger_entries', 'void_requests', 'sale_return_items',
            'sale_returns', 'sale_payments', 'sale_item_batches', 'sale_items', 'sales', 'customer_contacts', 'customers'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
