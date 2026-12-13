<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Withholding rates carry their law section, tax code, description and the entity types they apply
 * to (AOP, sole proprietor, company — none = all); several rates of a tax can start on the same day
 * for different entity types. Suppliers get an (optional) entity type; deductions keep the section and code.
 */
return new class extends Migration
{
    public function up(): void
    {
        // The new index first: the foreign key needs one while the unique one goes.
        Schema::table('withholding_tax_rates', fn (Blueprint $t) => $t->index(['withholding_tax_id', 'effective_from']));
        Schema::table('withholding_tax_rates', function (Blueprint $t) {
            $t->dropUnique(['withholding_tax_id', 'effective_from']);
            $t->string('section', 40)->nullable()->after('effective_from');
            $t->string('tax_code', 30)->nullable()->after('section');
            $t->string('description', 255)->nullable()->after('tax_code');
            $t->json('entities')->nullable()->after('description'); // ['aop','sole_proprietor','company']; null = all
        });
        Schema::table('suppliers', function (Blueprint $t) {
            $t->enum('entity_type', ['aop', 'sole_proprietor', 'company'])->nullable()->after('strn');
        });
        Schema::table('withholding_deductions', function (Blueprint $t) {
            $t->string('section', 40)->nullable()->after('rate');
            $t->string('tax_code', 30)->nullable()->after('section');
        });
    }

    public function down(): void
    {
        Schema::table('withholding_deductions', fn (Blueprint $t) => $t->dropColumn(['section', 'tax_code']));
        Schema::table('suppliers', fn (Blueprint $t) => $t->dropColumn('entity_type'));
        Schema::table('withholding_tax_rates', function (Blueprint $t) {
            $t->dropColumn(['section', 'tax_code', 'description', 'entities']);
            $t->unique(['withholding_tax_id', 'effective_from']);
        });
        Schema::table('withholding_tax_rates', fn (Blueprint $t) => $t->dropIndex(['withholding_tax_id', 'effective_from']));
    }
};
