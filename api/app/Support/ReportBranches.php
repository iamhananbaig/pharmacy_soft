<?php

namespace App\Support;

use App\Models\Branch;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Which branches a report covers. `?branches=` is `all` or branch ids (`3` or `1,3`); with
 * neither, the active branch 🏬. `?scope=all` is the older spelling of `branches=all`.
 *
 * A user can report on the branches they work in; `reports:all-branches` opens every active
 * branch. A phone locked to a branch only reports on that branch.
 */
class ReportBranches
{
    /** Branches the user may pick, by code. */
    public static function allowed(Request $request): Collection
    {
        $user = $request->user();
        $device = $request->attributes->get('device');
        if ($device?->branch_id) {
            return Branch::whereKey($device->branch_id)->where('is_active', true)->get();
        }

        return $user->can('reports:all-branches')
            ? Branch::where('is_active', true)->orderBy('code')->get()
            : collect($user->availableBranches())->values();
    }

    /** @return Collection<int, Branch> the chosen branches, by code (never empty) */
    public static function resolve(Request $request): Collection
    {
        $raw = trim((string) ($request->input('branches') ?? ($request->input('scope') === 'all' ? 'all' : '')));
        if ($raw === '' || $raw === 'branch') {
            return collect([$request->attributes->get('branch')]);
        }
        $allowed = self::allowed($request);
        if ($raw === 'all') {
            abort_unless($request->user()->can('reports:all-branches') || $allowed->count() > 1, 403, 'All-branch reports need the “reports for all branches” permission.');

            return $allowed;
        }
        $ids = collect(explode(',', $raw))->map(fn ($v) => trim($v))->filter()->unique();
        if ($ids->isEmpty() || $ids->contains(fn ($v) => ! ctype_digit($v))) {
            throw ValidationException::withMessages(['branches' => 'Branches must be “all” or branch ids, e.g. 1,3.']);
        }
        $chosen = $allowed->whereIn('id', $ids->map(fn ($v) => (int) $v)->all())->values();
        abort_if($chosen->count() !== $ids->count(), 403, 'You can’t see reports for one of those branches.');

        return $chosen;
    }
}
