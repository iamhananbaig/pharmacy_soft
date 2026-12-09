<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A product's reorder levels (base units) and rack in one branch. */
class BranchProduct extends Model
{
    protected $fillable = ['branch_id', 'product_id', 'min_stock', 'max_stock', 'rack', 'shelf_min'];

    protected $attributes = ['min_stock' => 0];

    protected function casts(): array
    {
        return ['min_stock' => 'integer', 'max_stock' => 'integer', 'shelf_min' => 'integer'];
    }
}
