<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bills parked at the till ("hold"): the customer steps aside, the next one is served, then the
 * bill is picked up again — on any till of the branch. `payload` is the till's draft as is
 * (lines, customer, patient…); nothing is priced or taken from stock until it is sold.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('held_bills', function (Blueprint $t) {
            $t->id();
            $t->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('label', 100)->nullable();
            $t->json('payload');
            $t->unsignedInteger('item_count')->default(0);
            $t->bigInteger('total')->default(0);
            $t->timestamps();
            $t->index(['branch_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('held_bills');
    }
};
