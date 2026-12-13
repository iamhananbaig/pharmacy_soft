<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Advances are paid net: no tax at the advance — tax is withheld on the whole invoice when it is paid. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('supplier_advances', fn (Blueprint $t) => $t->dropColumn(['paid', 'tax_withheld']));
    }

    public function down(): void
    {
        Schema::table('supplier_advances', function (Blueprint $t) {
            $t->bigInteger('paid')->default(0)->after('amount');
            $t->bigInteger('tax_withheld')->default(0)->after('paid');
        });
    }
};
