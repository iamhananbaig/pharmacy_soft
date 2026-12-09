<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One line of an opening-stock import. Quantity and prices are in `product_unit` (e.g. boxes). */
class StockImportRow extends Model
{
    protected $fillable = [
        'stock_import_id', 'row_no', 'raw', 'product_id', 'product_unit_id', 'batch_no', 'expiry_date',
        'quantity', 'unit_cost', 'mrp', 'rack', 'in_reserve', 'errors', 'warnings', 'batch_id',
    ];

    protected $attributes = ['batch_no' => '', 'quantity' => 0];

    protected function casts(): array
    {
        return [
            'raw' => 'array',
            'errors' => 'array',
            'warnings' => 'array',
            'expiry_date' => 'date:Y-m-d',
            'in_reserve' => 'boolean',
            'quantity' => 'integer',
            'unit_cost' => 'integer',
            'mrp' => 'integer',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(ProductUnit::class, 'product_unit_id');
    }
}
