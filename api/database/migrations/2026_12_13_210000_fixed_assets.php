<?php

use App\Support\ChartOfAccounts;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fixed assets: received on their own kind of GRN (typed lines, no stock), kept in a register by
 * category, depreciated monthly (straight line) into each category's accumulated depreciation, and
 * disposed of with the gain or loss posted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('asset_categories', function (Blueprint $t) {
            $t->id();
            $t->string('name', 80)->unique();
            $t->foreignId('asset_account_id')->constrained('accounts')->restrictOnDelete();
            $t->foreignId('accumulated_account_id')->constrained('accounts')->restrictOnDelete();
            $t->foreignId('expense_account_id')->constrained('accounts')->restrictOnDelete();
            $t->decimal('rate', 6, 3);                // % of cost per year, straight line
            $t->boolean('from_next_month')->default(false); // depreciation starts the month after it is bought
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        Schema::table('grns', function (Blueprint $t) {
            $t->enum('kind', ['stock', 'asset'])->default('stock')->after('number');
        });
        Schema::create('grn_asset_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('grn_id')->constrained()->cascadeOnDelete();
            $t->string('description', 200);
            $t->foreignId('asset_category_id')->constrained()->restrictOnDelete();
            $t->unsignedInteger('quantity');
            $t->bigInteger('unit_cost');
            $t->string('serial_no', 100)->nullable();
            $t->string('location', 100)->nullable();
            $t->timestamps();
        });

        Schema::create('fixed_assets', function (Blueprint $t) {
            $t->id();
            $t->foreignId('branch_id')->constrained()->restrictOnDelete();
            $t->foreignId('asset_category_id')->constrained()->restrictOnDelete();
            $t->string('tag', 30)->unique();
            $t->string('description', 200);
            $t->string('serial_no', 100)->nullable();
            $t->string('location', 100)->nullable();
            $t->foreignId('grn_id')->nullable()->constrained()->restrictOnDelete();
            $t->foreignId('supplier_id')->nullable()->constrained()->restrictOnDelete();
            $t->date('acquired_on');
            $t->bigInteger('cost');
            $t->bigInteger('opening_depreciation')->default(0); // depreciated before the app (in the opening entry)
            $t->date('depreciate_from');                      // first day of the first month depreciated
            $t->date('disposed_on')->nullable();
            $t->bigInteger('disposal_amount')->nullable();
            $t->foreignId('disposal_account_id')->nullable()->constrained('accounts')->restrictOnDelete();
            $t->string('disposal_reason')->nullable();
            $t->string('notes', 500)->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('voided_at')->nullable(); // its GRN was reversed
            $t->timestamps();
            $t->index(['branch_id', 'asset_category_id']);
        });

        Schema::create('depreciation_runs', function (Blueprint $t) {
            $t->id();
            $t->date('month')->unique(); // first day of the month depreciated
            $t->bigInteger('total');
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });
        Schema::create('depreciation_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('depreciation_run_id')->constrained()->cascadeOnDelete();
            $t->foreignId('fixed_asset_id')->constrained()->restrictOnDelete();
            $t->bigInteger('amount');
            $t->index('fixed_asset_id');
        });

        if (DB::table('accounts')->exists()) {
            ChartOfAccounts::install();
            $id = fn (string $code) => DB::table('accounts')->where('code', $code)->value('id');
            foreach ([
                ['Furniture & fixtures', '1710', '1711', 10],
                ['Equipment & appliances', '1720', '1721', 15],
                ['Computers & IT', '1730', '1731', 30],
                ['Vehicles', '1740', '1741', 20],
            ] as [$name, $cost, $acc, $rate]) {
                DB::table('asset_categories')->insert(['name' => $name, 'asset_account_id' => $id($cost), 'accumulated_account_id' => $id($acc),
                    'expense_account_id' => $id('6300'), 'rate' => $rate, 'from_next_month' => false, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('depreciation_lines');
        Schema::dropIfExists('depreciation_runs');
        Schema::dropIfExists('fixed_assets');
        Schema::dropIfExists('grn_asset_items');
        Schema::table('grns', fn (Blueprint $t) => $t->dropColumn('kind'));
        Schema::dropIfExists('asset_categories');
    }
};
