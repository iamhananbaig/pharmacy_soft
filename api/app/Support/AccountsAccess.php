<?php

namespace App\Support;

use App\Models\Branch;
use Illuminate\Http\Request;

/**
 * Accounts work across branches (the accountant isn't "in" one), so the branch comes from
 * the request — checked against the branches the user may use.
 */
final class AccountsAccess
{
    /** The branch named by `$id`, if the user may use it (else 403). */
    public static function branch(Request $request, int $id): Branch
    {
        $branch = Branch::find($id);
        abort_unless($branch && $request->user()->canUseBranch($branch), 403, 'You do not have access to this branch.');

        return $branch;
    }

    /**
     * Branches a report covers: `?branch_id=` (one), otherwise every branch the user may use
     * (null = all of them).
     *
     * @return int[]|null
     */
    public static function branchIds(Request $request): ?array
    {
        $id = (int) $request->query('branch_id');
        if ($id > 0) {
            return [self::branch($request, $id)->id];
        }
        $user = $request->user();

        return $user->hasAllBranches() ? null : $user->branches->pluck('id')->all();
    }
}
