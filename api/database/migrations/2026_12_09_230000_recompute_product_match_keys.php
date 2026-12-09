<?php

use App\Support\CatalogText;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Match keys now read abbreviated form words anywhere in a name ("Syp" = "Syrup"). */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('products')->select('id', 'name', 'strength', 'match_key')->orderBy('id')->chunkById(500, function ($products) {
            foreach ($products as $p) {
                $key = CatalogText::matchKey($p->name, $p->strength);
                if ($key !== $p->match_key) {
                    DB::table('products')->where('id', $p->id)->update(['match_key' => $key]);
                }
            }
        });
    }

    public function down(): void
    {
        // Keys from the new rule still match the same products; nothing to undo.
    }
};
