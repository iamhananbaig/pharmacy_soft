<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Support\Activity;
use Illuminate\Http\Request;

class SettingController extends Controller
{
    /** Every key merged over its defaults. */
    public function index(): array
    {
        return Setting::allMerged();
    }

    /** What the till needs (`sales:create`, no settings permission): `{ sales, receipt }`. */
    public function till(): array
    {
        return ['sales' => Setting::get('sales'), 'receipt' => Setting::get('receipt')];
    }

    /** Partial update. Unknown fields are ignored; each value must have its default's type. */
    public function update(Request $request, string $key): array
    {
        if (! array_key_exists($key, Setting::DEFAULTS)) {
            throw new BusinessRuleException("Unknown setting: {$key}");
        }
        $defaults = Setting::DEFAULTS[$key];
        $errors = [];
        $clean = [];
        foreach ($request->all() as $field => $value) {
            if (! array_key_exists($field, $defaults)) {
                continue;
            }
            $expected = get_debug_type($defaults[$field]);
            // ConvertEmptyStringsToNull turns a cleared text field into null: store it as ''.
            if ($expected === 'string' && ($value === null || is_string($value))) {
                $value = trim((string) $value);
            }
            if (get_debug_type($value) !== $expected) {
                $errors[$field] = ["{$field} must be ".($expected === 'array' ? 'a list' : "a {$expected}").'.'];
            } elseif ($key === 'sales' && $field === 'invoice_prefix' && ! preg_match('/^[A-Z0-9]{1,10}$/', $value = strtoupper($value))) {
                $errors[$field] = ['The invoice prefix must be 1–10 letters or digits.'];
            } else {
                $clean[$field] = $value;
            }
        }
        if ($errors) {
            throw new BusinessRuleException(array_values($errors)[0][0], $errors);
        }

        $before = Setting::get($key);
        $value = array_merge($before, $clean);
        Setting::updateOrCreate(['key' => $key], ['value' => $value]);
        if ($changes = Activity::diff($before, $clean)) {
            Activity::log('settings.updated', "Changed {$key} settings", null, $changes);
        }

        return $value;
    }
}
