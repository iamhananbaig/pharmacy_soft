<?php

namespace App\Http\Middleware;

use App\Models\Branch;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `branch` middleware for routes that work inside a branch: reads `X-Branch-Id`,
 * checks the branch is active and the user may use it, and puts it on the request
 * (`$request->attributes->get('branch')`, or the `branch()` helper on controllers).
 */
class EnsureBranchAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        $id = (int) $request->header('X-Branch-Id');
        if ($id <= 0) {
            return response()->json(['message' => 'Select a branch first.'], 422);
        }

        $branch = Branch::find($id);
        if (! $branch || ! $branch->is_active) {
            return response()->json(['message' => 'That branch does not exist or is inactive.'], 422);
        }
        if (! $request->user()->canUseBranch($branch)) {
            return response()->json(['message' => 'You do not have access to this branch.'], 403);
        }

        $device = $request->attributes->get('device');
        if ($device?->branch_id && $device->branch_id !== $branch->id) {
            return response()->json(['message' => 'This device is kept for another branch.'], 403);
        }

        $request->attributes->set('branch', $branch);

        return $next($request);
    }
}
