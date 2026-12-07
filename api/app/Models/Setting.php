<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Key/value JSON settings. Stored values are merged over DEFAULTS. */
class Setting extends Model
{
    public const CREATED_AT = null;

    protected $primaryKey = 'key';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $guarded = [];

    public const DEFAULTS = [
        'general' => [
            'pharmacy_name' => 'Pharmacy',
            'address' => '',
            'phone' => '',
            // Near-expiry warning windows in days (dashboard buckets, reports).
            'near_expiry_days' => [30, 60, 90],
        ],
        'inventory' => [
            // Branches where opening-stock import is closed (after go-live), so it can't slip stock in later.
            'opening_locked_branch_ids' => [],
        ],
    ];

    protected function casts(): array
    {
        return ['value' => 'array'];
    }

    public static function get(string $key): array
    {
        return array_merge(self::DEFAULTS[$key] ?? [], self::find($key)?->value ?? []);
    }

    public static function allMerged(): array
    {
        $stored = self::all()->keyBy('key');

        return collect(self::DEFAULTS)
            ->map(fn ($defaults, $key) => array_merge($defaults, $stored[$key]->value ?? []))
            ->all();
    }
}
