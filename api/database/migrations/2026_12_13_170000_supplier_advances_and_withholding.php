<?php

use App\Support\ChartOfAccounts;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Supplier invoices (posted by the accountant, one per GRN), supplier advances (general or against
 * a purchase order), payments against invoices, and withholding taxes: income tax and sales tax
 * withheld from supplier payments, with dated filer / non-filer rates, and their deposits to FBR.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('withholding_taxes', function (Blueprint $t) {
            $t->id();
            $t->string('name', 80);
            $t->enum('kind', ['income', 'sales']); // income: % of what is paid; sales: % of the sales tax on the invoices
            $t->foreignId('account_id')->constrained('accounts')->restrictOnDelete();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        Schema::create('withholding_tax_rates', function (Blueprint $t) {
            $t->id();
            $t->foreignId('withholding_tax_id')->constrained()->restrictOnDelete();
            $t->date('effective_from');
            $t->decimal('filer_rate', 6, 3);
            $t->decimal('non_filer_rate', 6, 3);
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->unique(['withholding_tax_id', 'effective_from']);
        });

        Schema::table('suppliers', function (Blueprint $t) {
            $t->string('strn', 30)->nullable()->after('ntn');
            $t->boolean('income_tax_filer')->default(true)->after('strn');
            $t->boolean('sales_tax_filer')->default(true)->after('income_tax_filer');
        });
        Schema::create('supplier_tax_exemptions', function (Blueprint $t) {
            $t->foreignId('supplier_id')->constrained()->cascadeOnDelete();
            $t->foreignId('withholding_tax_id')->constrained()->cascadeOnDelete();
            $t->primary(['supplier_id', 'withholding_tax_id']);
        });

        Schema::create('supplier_invoices', function (Blueprint $t) {
            $t->id();
            $t->foreignId('branch_id')->constrained()->restrictOnDelete();
            $t->foreignId('supplier_id')->constrained()->restrictOnDelete();
            $t->foreignId('grn_id')->constrained()->restrictOnDelete();
            $t->string('invoice_no', 50);
            $t->date('invoice_date');
            $t->bigInteger('amount');                 // as on the paper invoice
            $t->bigInteger('sales_tax')->default(0);  // on the paper invoice: the base for sales tax withheld
            $t->bigInteger('difference')->default(0); // amount − GRN total, accepted with a reason
            $t->string('difference_reason')->nullable();
            $t->string('notes', 500)->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('voided_at')->nullable();
            $t->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $t->string('void_reason')->nullable();
            $t->timestamps();
            $t->index(['supplier_id', 'invoice_no']);
            $t->index('grn_id');
        });

        Schema::create('supplier_advances', function (Blueprint $t) {
            $t->id();
            $t->foreignId('branch_id')->constrained()->restrictOnDelete();
            $t->foreignId('supplier_id')->constrained()->restrictOnDelete();
            $t->foreignId('purchase_order_id')->nullable()->constrained()->restrictOnDelete();
            $t->string('number', 40)->unique();
            $t->date('advance_date');
            $t->bigInteger('amount');   // gross: what it settles later (paid + tax withheld)
            $t->bigInteger('paid');     // out of the bank / cash
            $t->bigInteger('tax_withheld')->default(0);
            $t->string('method', 20);
            $t->foreignId('account_id')->nullable()->constrained('accounts')->restrictOnDelete();
            $t->string('reference', 100)->nullable();
            $t->string('notes', 500)->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('voided_at')->nullable();
            $t->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $t->string('void_reason')->nullable();
            $t->timestamps();
            $t->index(['branch_id', 'supplier_id']);
        });

        Schema::table('supplier_payments', function (Blueprint $t) {
            // amount = paid out; settled = taken off what the branch owes (amount + advance adjusted + tax withheld).
            $t->bigInteger('settled')->default(0)->after('amount');
            $t->bigInteger('advance_adjusted')->default(0)->after('settled');
            $t->bigInteger('tax_withheld')->default(0)->after('advance_adjusted');
        });
        DB::table('supplier_payments')->update(['settled' => DB::raw('amount')]);

        Schema::create('supplier_payment_invoices', function (Blueprint $t) {
            $t->id();
            $t->foreignId('supplier_payment_id')->constrained()->restrictOnDelete();
            $t->foreignId('supplier_invoice_id')->constrained()->restrictOnDelete();
            $t->bigInteger('amount');
            $t->timestamps();
            $t->index('supplier_invoice_id');
        });
        Schema::create('supplier_advance_adjustments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('supplier_payment_id')->constrained()->restrictOnDelete();
            $t->foreignId('supplier_advance_id')->constrained()->restrictOnDelete();
            $t->bigInteger('amount');
            $t->timestamps();
            $t->index('supplier_advance_id');
        });

        Schema::create('withholding_deposits', function (Blueprint $t) {
            $t->id();
            $t->foreignId('withholding_tax_id')->constrained()->restrictOnDelete();
            $t->string('number', 40)->unique();
            $t->date('deposit_date');
            $t->string('cpr_no', 60);
            $t->bigInteger('amount');
            $t->foreignId('account_id')->constrained('accounts')->restrictOnDelete();
            $t->string('notes', 500)->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('voided_at')->nullable();
            $t->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $t->string('void_reason')->nullable();
            $t->timestamps();
        });
        Schema::create('withholding_deductions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('branch_id')->constrained()->restrictOnDelete();
            $t->foreignId('supplier_id')->constrained()->restrictOnDelete();
            $t->foreignId('withholding_tax_id')->constrained()->restrictOnDelete();
            $t->string('source_type', 40); // SupplierPayment | SupplierAdvance
            $t->unsignedBigInteger('source_id');
            $t->date('deduction_date');
            $t->boolean('filer');
            $t->decimal('rate', 6, 3);
            $t->bigInteger('base');
            $t->bigInteger('amount');
            $t->string('reason')->nullable(); // why the amount differs from base × rate
            $t->timestamp('voided_at')->nullable(); // its payment / advance was voided
            $t->foreignId('withholding_deposit_id')->nullable()->constrained()->restrictOnDelete();
            $t->timestamps();
            $t->index(['source_type', 'source_id']);
            $t->index(['withholding_tax_id', 'deduction_date']);
        });

        DB::statement("ALTER TABLE supplier_ledger_entries MODIFY type ENUM('opening','grn','grn-reversal','payment','payment-void','return','adjustment','invoice-difference','invoice-difference-void') NOT NULL");

        // Accounts: advances to suppliers; the two withheld taxes owed to FBR; invoice differences.
        if (DB::table('accounts')->exists()) {
            ChartOfAccounts::install();
            // The two taxes, without rates: the accountant adds them (Accounts → Withholding taxes).
            foreach ([['Income tax withheld', 'income', 'wht_income'], ['Sales tax withheld', 'sales', 'wht_sales']] as [$name, $kind, $key]) {
                DB::table('withholding_taxes')->insert(['name' => $name, 'kind' => $kind, 'account_id' => DB::table('accounts')->where('system_key', $key)->value('id'),
                    'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    public function down(): void
    {
        DB::statement("ALTER TABLE supplier_ledger_entries MODIFY type ENUM('opening','grn','grn-reversal','payment','payment-void','return','adjustment') NOT NULL");
        Schema::dropIfExists('withholding_deductions');
        Schema::dropIfExists('withholding_deposits');
        Schema::dropIfExists('supplier_advance_adjustments');
        Schema::dropIfExists('supplier_payment_invoices');
        Schema::table('supplier_payments', fn (Blueprint $t) => $t->dropColumn(['settled', 'advance_adjusted', 'tax_withheld']));
        Schema::dropIfExists('supplier_advances');
        Schema::dropIfExists('supplier_invoices');
        Schema::dropIfExists('supplier_tax_exemptions');
        Schema::table('suppliers', fn (Blueprint $t) => $t->dropColumn(['strn', 'income_tax_filer', 'sales_tax_filer']));
        Schema::dropIfExists('withholding_tax_rates');
        Schema::dropIfExists('withholding_taxes');
        DB::table('accounts')->whereIn('system_key', ['supplier_advances', 'wht_income', 'wht_sales', 'invoice_differences'])
            ->whereNotExists(fn ($q) => $q->from('journal_lines')->whereColumn('journal_lines.account_id', 'accounts.id'))->delete();
    }
};
