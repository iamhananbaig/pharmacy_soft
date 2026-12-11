<?php

use App\Support\ChartOfAccounts;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Double-entry books: the chart of accounts (one tree for every branch; a cash account per
 * branch), journal entries and their debit / credit lines (each line carries its branch).
 * Entries are never edited or deleted — a mistake is reversed by another entry.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('accounts', function (Blueprint $t) {
            $t->id();
            $t->string('code', 20)->unique();
            $t->string('name', 120);
            $t->enum('type', ['asset', 'liability', 'equity', 'income', 'expense']);
            $t->foreignId('parent_id')->nullable()->constrained('accounts')->restrictOnDelete();
            $t->boolean('is_group')->default(false);
            $t->string('system_key', 40)->nullable()->unique();
            $t->enum('kind', ['general', 'cash', 'bank', 'wallet'])->default('general');
            $t->foreignId('branch_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $t->string('bank_name', 80)->nullable();
            $t->string('account_number', 40)->nullable();
            $t->string('description', 255)->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        Schema::create('journal_entries', function (Blueprint $t) {
            $t->id();
            $t->string('number', 30)->unique();
            $t->date('entry_date');
            $t->foreignId('branch_id')->constrained()->restrictOnDelete();
            $t->string('type', 30);
            $t->string('memo', 255);
            $t->string('payee', 120)->nullable();
            $t->string('reference', 60)->nullable();
            $t->string('source_type', 40)->nullable();
            $t->unsignedBigInteger('source_id')->nullable();
            $t->foreignId('reversal_of_id')->nullable()->unique()->constrained('journal_entries')->restrictOnDelete();
            $t->foreignId('drawer_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $t->unsignedBigInteger('total');
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->index(['branch_id', 'entry_date']);
            $t->index(['type', 'entry_date']);
            $t->index(['source_type', 'source_id']);
        });

        Schema::create('journal_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('journal_entry_id')->constrained()->cascadeOnDelete();
            $t->foreignId('account_id')->constrained()->restrictOnDelete();
            $t->foreignId('branch_id')->constrained()->restrictOnDelete();
            $t->date('entry_date');
            $t->unsignedBigInteger('debit')->default(0);
            $t->unsignedBigInteger('credit')->default(0);
            $t->string('memo', 255)->nullable();
            $t->index(['account_id', 'entry_date']);
            $t->index(['branch_id', 'account_id', 'entry_date']);
        });

        ChartOfAccounts::install();
    }

    public function down(): void
    {
        Schema::dropIfExists('journal_lines');
        Schema::dropIfExists('journal_entries');
        Schema::dropIfExists('accounts');
    }
};
