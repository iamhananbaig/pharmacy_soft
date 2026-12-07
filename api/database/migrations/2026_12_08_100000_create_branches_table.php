<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('branches', function (Blueprint $table) {
            $table->id();
            $table->string('code', 10)->unique();
            $table->string('name', 100);
            // 'warehouse' is reserved for a future central store.
            $table->enum('type', ['store', 'warehouse'])->default('store');
            $table->string('address')->nullable();
            $table->string('phone', 30)->nullable();
            $table->string('licence_no', 50)->nullable();
            // FBR provision — unused until FBR integration is built.
            $table->string('fbr_pos_id', 50)->nullable();
            $table->boolean('fbr_enabled')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        // Branches a user works in (configuration, so it cascades).
        Schema::create('user_branches', function (Blueprint $table) {
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->primary(['user_id', 'branch_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_branches');
        Schema::dropIfExists('branches');
    }
};
