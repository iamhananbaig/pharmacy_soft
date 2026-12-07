<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Generic (salt / formula), manufacturer and category share one shape.
        foreach (['generics', 'manufacturers', 'categories'] as $name) {
            Schema::create($name, function (Blueprint $table) {
                $table->id();
                $table->string('name', 150)->unique();
                $table->boolean('is_active')->default(true);
                $table->timestamps();
            });
        }

        Schema::create('suppliers', function (Blueprint $table) {
            $table->id();
            $table->string('name', 150)->unique();
            $table->string('contact_person', 100)->nullable();
            $table->string('phone', 30)->nullable();
            $table->string('email', 191)->nullable();
            $table->string('address')->nullable();
            $table->string('ntn', 30)->nullable();
            $table->unsignedSmallInteger('payment_terms_days')->default(0);
            $table->string('notes', 500)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        // Named counters (product codes, internal barcodes; later invoice numbers).
        // Read and bumped under lockForUpdate — see App\Support\Sequence.
        Schema::create('sequences', function (Blueprint $table) {
            $table->string('name', 50)->primary();
            $table->unsignedBigInteger('value')->default(0);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sequences');
        Schema::dropIfExists('suppliers');
        foreach (['categories', 'manufacturers', 'generics'] as $name) {
            Schema::dropIfExists($name);
        }
    }
};
