<?php

namespace App\Support;

use App\Models\ActivityLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;

/**
 * Audit trail for changes that matter to the business (staff, roles, branches,
 * settings, sign-ins; later prices, stock, sales…). Same helper as mess_soft, plus
 * the active branch.
 *
 * Inside DB::transaction() the row commits or rolls back with the change it describes.
 */
final class Activity
{
    public static function log(
        string $action,
        string $description,
        ?Model $subject = null,
        array $changes = [],
        ?int $userId = null,
        bool $anonymous = false,
    ): void {
        try {
            $request = request();
            ActivityLog::create([
                'user_id' => $anonymous ? null : ($userId ?? auth()->id()),
                'branch_id' => $request?->attributes->get('branch')?->id,
                'action' => $action,
                'subject_type' => $subject ? class_basename($subject) : null,
                'subject_id' => $subject?->getKey(),
                'description' => mb_substr($description, 0, 255),
                'changes' => $changes ?: null,
                'ip' => $request?->ip(),
            ]);
        } catch (\Throwable $e) {
            // Never let auditing break the action itself.
            Log::warning('Activity log failed: '.$e->getMessage());
        }
    }

    /** Field-level diff `{field: {from, to}}` of the keys present in $after. */
    public static function diff(array $before, array $after): array
    {
        $changes = [];
        foreach ($after as $field => $to) {
            $from = $before[$field] ?? null;
            if (self::normalize($from) !== self::normalize($to)) {
                $changes[$field] = ['from' => $from, 'to' => $to];
            }
        }

        return $changes;
    }

    private static function normalize(mixed $value): ?string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        if (is_numeric($value)) {
            return rtrim(rtrim(number_format((float) $value, 4, '.', ''), '0'), '.');
        }
        if (is_array($value)) {
            $sorted = $value;
            if (array_is_list($sorted)) {
                sort($sorted);
            }

            return json_encode($sorted);
        }

        return $value === null ? null : (string) $value;
    }
}
