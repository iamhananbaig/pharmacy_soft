<?php

use App\Support\ChartOfAccounts;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Expenses recorded first and paid later: payees (landlord, K-Electric, staff…), expense bills
 * (Dr expense / Cr Expenses payable) and payments that settle chosen bills, withholding tax per bill.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payees', function (Blueprint $t) {
            $t->id();
            $t->string('name', 150)->unique();
            $t->string('phone', 30)->nullable();
            $t->string('ntn', 30)->nullable();
            $t->string('cnic', 20)->nullable();
            $t->enum('entity_type', ['aop', 'sole_proprietor', 'company'])->nullable();
            $t->boolean('income_tax_filer')->default(true);
            $t->string('notes', 500)->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        // The tax usually withheld when this expense is paid (rent u/s 155, services…); bills start from it.
        Schema::table('accounts', function (Blueprint $t) {
            $t->foreignId('withholding_tax_id')->nullable()->after('kind')->constrained()->nullOnDelete();
        });
        Schema::create('expense_bills', function (Blueprint $t) {
            $t->id();
            $t->foreignId('branch_id')->constrained()->restrictOnDelete();
            $t->foreignId('payee_id')->constrained()->restrictOnDelete();
            $t->foreignId('account_id')->constrained('accounts')->restrictOnDelete(); // the expense
            $t->string('number', 40)->unique();
            $t->string('bill_no', 60)->nullable(); // the payee's bill / invoice no.
            $t->date('bill_date');
            $t->bigInteger('amount');
            $t->foreignId('withholding_tax_id')->nullable()->constrained()->restrictOnDelete();
            $t->string('notes', 500)->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('voided_at')->nullable();
            $t->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $t->string('void_reason')->nullable();
            $t->timestamps();
            $t->index(['branch_id', 'payee_id']);
        });
        Schema::create('expense_payments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('branch_id')->constrained()->restrictOnDelete();
            $t->foreignId('payee_id')->constrained()->restrictOnDelete();
            $t->string('number', 40)->unique();
            $t->date('payment_date');
            $t->bigInteger('settled');       // taken off the bills
            $t->bigInteger('tax_withheld')->default(0);
            $t->bigInteger('amount');        // paid out = settled − tax
            $t->string('method', 20);
            $t->foreignId('account_id')->nullable()->constrained('accounts')->restrictOnDelete(); // null = the branch's cash
            $t->foreignId('drawer_user_id')->nullable()->constrained('users')->nullOnDelete();
            $t->string('reference', 100)->nullable();
            $t->string('notes', 500)->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('voided_at')->nullable();
            $t->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $t->string('void_reason')->nullable();
            $t->timestamps();
        });
        Schema::create('expense_payment_bills', function (Blueprint $t) {
            $t->id();
            $t->foreignId('expense_payment_id')->constrained()->restrictOnDelete();
            $t->foreignId('expense_bill_id')->constrained()->restrictOnDelete();
            $t->bigInteger('amount');
            $t->timestamps();
            $t->index('expense_bill_id');
        });
        // Tax withheld from a payee (not a supplier).
        Schema::table('withholding_deductions', function (Blueprint $t) {
            $t->foreignId('supplier_id')->nullable()->change();
            $t->foreignId('payee_id')->nullable()->after('supplier_id')->constrained()->restrictOnDelete();
        });

        if (DB::table('accounts')->exists()) {
            ChartOfAccounts::install(); // 2350 Expenses payable
        }
    }

    public function down(): void
    {
        Schema::table('withholding_deductions', fn (Blueprint $t) => $t->dropConstrainedForeignId('payee_id'));
        Schema::dropIfExists('expense_payment_bills');
        Schema::dropIfExists('expense_payments');
        Schema::dropIfExists('expense_bills');
        Schema::table('accounts', fn (Blueprint $t) => $t->dropConstrainedForeignId('withholding_tax_id'));
        Schema::dropIfExists('payees');
        DB::table('accounts')->where('system_key', 'expenses_payable')
            ->whereNotExists(fn ($q) => $q->from('journal_lines')->whereColumn('journal_lines.account_id', 'accounts.id'))->delete();
    }
};
