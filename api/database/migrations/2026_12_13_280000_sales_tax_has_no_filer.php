<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Filer / non-filer applies to income tax only: a sales tax deduction has none. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('withholding_deductions', fn (Blueprint $t) => $t->boolean('filer')->nullable()->change());
    }

    public function down(): void
    {
        Schema::table('withholding_deductions', fn (Blueprint $t) => $t->boolean('filer')->default(true)->change());
    }
};
