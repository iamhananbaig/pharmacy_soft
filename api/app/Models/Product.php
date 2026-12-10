<?php

namespace App\Models;

use App\Support\CatalogText;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Product extends Model
{
    protected $fillable = [
        'code', 'name', 'strength', 'dosage_form', 'generic_id', 'manufacturer_id', 'category_id',
        'allow_loose_sale', 'is_discountable', 'is_prescription', 'tax_rate', 'pct_code', 'notes', 'is_active',
    ];

    protected $attributes = ['allow_loose_sale' => true, 'is_discountable' => true, 'is_prescription' => false, 'tax_rate' => 0, 'is_active' => true];

    /** Dosage forms offered in the UI; free text is refused so filters stay useful. */
    public const DOSAGE_FORMS = [
        'tablet', 'capsule', 'syrup', 'suspension', 'drops', 'injection', 'infusion', 'cream',
        'ointment', 'gel', 'lotion', 'inhaler', 'spray', 'sachet', 'powder', 'suppository',
        'solution', 'device', 'other',
    ];

    protected static function booted(): void
    {
        static::saving(function (Product $product) {
            $product->match_key = CatalogText::matchKey($product->name, $product->strength);
        });
    }

    protected function casts(): array
    {
        return [
            'allow_loose_sale' => 'boolean',
            'is_discountable' => 'boolean',
            'is_prescription' => 'boolean',
            'is_active' => 'boolean',
            'tax_rate' => 'decimal:2',
        ];
    }

    public function generic(): BelongsTo
    {
        return $this->belongsTo(Generic::class);
    }

    public function manufacturer(): BelongsTo
    {
        return $this->belongsTo(Manufacturer::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /** All units, smallest first. */
    public function units(): HasMany
    {
        return $this->hasMany(ProductUnit::class)->orderBy('multiplier');
    }

    public function barcodes(): HasMany
    {
        return $this->hasMany(ProductBarcode::class);
    }

    /** "Panadol 500mg" */
    public function displayName(): string
    {
        return trim($this->name.' '.($this->strength ?? ''));
    }
}
