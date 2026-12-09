<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Batch stickers: a sale line remembers the sticker scanned when the system had no stock
 * left of that batch (it was sold earlier as another batch) — evidence for a shelf count.
 * Shelf counts post their differences as stock adjustments with reason `count`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sale_items', function (Blueprint $table) {
            $table->foreignId('scanned_batch_id')->nullable()->after('above_mrp')->constrained('batches')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE stock_adjustments MODIFY reason ENUM('damaged', 'lost', 'found', 'correction', 'expired', 'count', 'other') NOT NULL");
    }

    public function down(): void
    {
        DB::table('stock_adjustments')->where('reason', 'count')->update(['reason' => 'correction']);
        DB::statement("ALTER TABLE stock_adjustments MODIFY reason ENUM('damaged', 'lost', 'found', 'correction', 'expired', 'other') NOT NULL");
        Schema::table('sale_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('scanned_batch_id');
        });
    }
};
