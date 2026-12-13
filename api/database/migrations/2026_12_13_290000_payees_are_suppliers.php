<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One list of parties: payees become suppliers. A party added for expenses (landlord, K-Electric, staff…)
 * is a supplier with `for_goods` = false — kept out of GRN and purchase order supplier lists. Expenses,
 * their payments and tax withheld point to the supplier (`payee_id` columns now name a supplier).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('suppliers', function (Blueprint $t) {
            $t->string('cnic', 20)->nullable()->after('strn');
            $t->boolean('for_goods')->default(true)->after('is_active');
        });

        $map = [];
        foreach (DB::table('payees')->get() as $p) {
            $same = DB::table('suppliers')->whereRaw('LOWER(name) = ?', [mb_strtolower($p->name)])->value('id');
            $map[$p->id] = $same ?? DB::table('suppliers')->insertGetId([
                'name' => $p->name, 'phone' => $p->phone, 'ntn' => $p->ntn, 'cnic' => $p->cnic, 'entity_type' => $p->entity_type, 'notes' => $p->notes,
                'is_active' => $p->is_active, 'for_goods' => false, 'payment_terms_days' => 0, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        foreach (['expense_bills', 'expense_payments'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->dropForeign(['payee_id']));
            $this->remap($table, $map);
            Schema::table($table, fn (Blueprint $t) => $t->foreign('payee_id')->references('id')->on('suppliers')->restrictOnDelete());
        }
        foreach ($map as $from => $to) {
            DB::table('withholding_deductions')->where('payee_id', $from)->update(['supplier_id' => $to]);
        }
        Schema::table('withholding_deductions', fn (Blueprint $t) => $t->dropConstrainedForeignId('payee_id'));
        Schema::drop('payees');
    }

    /** Every row moved in one statement: one row by row could move a row twice when old and new ids overlap. */
    private function remap(string $table, array $map): void
    {
        if (! $map) {
            return;
        }
        $case = 'CASE payee_id '.implode(' ', array_map(fn ($from, $to) => 'WHEN '.(int) $from.' THEN '.(int) $to, array_keys($map), $map)).' END';
        DB::table($table)->whereIn('payee_id', array_keys($map))->update(['payee_id' => DB::raw($case)]);
    }

    public function down(): void
    {
        Schema::create('payees', function (Blueprint $t) {
            $t->id();
            $t->string('name', 150)->unique();
            $t->string('phone', 30)->nullable();
            $t->string('ntn', 30)->nullable();
            $t->string('cnic', 20)->nullable();
            $t->enum('entity_type', ['aop', 'sole_proprietor', 'company'])->nullable();
            $t->string('notes', 500)->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        // Suppliers paid for expenses become payees again.
        $ids = DB::table('expense_bills')->pluck('payee_id')->merge(DB::table('expense_payments')->pluck('payee_id'))
            ->merge(DB::table('suppliers')->where('for_goods', false)->pluck('id'))->unique();
        $map = [];
        foreach (DB::table('suppliers')->whereIn('id', $ids)->get() as $s) {
            $map[$s->id] = DB::table('payees')->insertGetId(['name' => $s->name, 'phone' => $s->phone, 'ntn' => $s->ntn, 'cnic' => $s->cnic,
                'entity_type' => $s->entity_type, 'notes' => $s->notes, 'is_active' => $s->is_active, 'created_at' => now(), 'updated_at' => now()]);
        }
        foreach (['expense_bills', 'expense_payments'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->dropForeign(['payee_id']));
            $this->remap($table, $map);
            Schema::table($table, fn (Blueprint $t) => $t->foreign('payee_id')->references('id')->on('payees')->restrictOnDelete());
        }
        Schema::table('withholding_deductions', fn (Blueprint $t) => $t->foreignId('payee_id')->nullable()->after('supplier_id')->constrained()->restrictOnDelete());
        DB::table('suppliers')->where('for_goods', false)->whereNotExists(fn ($q) => $q->from('grns')->whereColumn('grns.supplier_id', 'suppliers.id'))
            ->whereNotExists(fn ($q) => $q->from('withholding_deductions')->whereColumn('withholding_deductions.supplier_id', 'suppliers.id'))->delete();
        Schema::table('suppliers', fn (Blueprint $t) => $t->dropColumn(['cnic', 'for_goods']));
    }
};
