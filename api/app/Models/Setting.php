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
        'sales' => [
            // Payment methods offered at the till besides credit (credit needs a customer).
            'payment_methods' => ['cash', 'card', 'jazzcash', 'easypaisa', 'bank_transfer'],
            // Highest discount % with `sales:discount`; more needs `sales:discount-override`.
            'max_discount_percent' => 10,
            // A price above the batch MRP: 'warn' (sold, flagged) or 'block'.
            'above_mrp' => 'warn',
            // Round each bill to the whole rupee (loose tablets give paisa).
            'round_to_rupee' => true,
            // Sale invoice numbers: {prefix}-{branch code}-{YYMM}-{n}, n restarting monthly. A–Z / 0–9, up to 10.
            'invoice_prefix' => 'IW',
        ],
        'receipt' => [
            'header_lines' => '',
            'footer_text' => 'Medicines once sold are returnable within 7 days with this receipt.',
            'paper_width' => '80',
            'text_size' => 'large',
            'print_width_mm' => 64,
            'tear_feed_lines' => 4,
            'show_batch' => true,
            'auto_print' => true,
        ],
        'android' => [
            // The Android app: what it offers as an update, and the oldest version still let in.
            'latest_version' => '',   // e.g. "1.2"
            'download_url' => '',     // https link to the APK
            'sha256' => '',           // of that APK; the app checks it before installing
            'notes' => '',            // what's new
            'min_version' => '',      // older apps get 426 and must update ("" = no minimum)
        ],
        'inventory' => [
            // Branches where opening-stock import is closed (after go-live), so it can't slip stock in later.
            'opening_locked_branch_ids' => [],
        ],
        'setup' => [
            // The Getting started checklist on Home, hidden once someone dismisses it.
            'dismissed' => false,
            // Shop setup guide finished (its fields have defaults, so they can't tell).
            'shop_done' => false,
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
