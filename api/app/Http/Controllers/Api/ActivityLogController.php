<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use Illuminate\Http\Request;

class ActivityLogController extends Controller
{
    /** Newest first. `action` is a prefix match (e.g. `auth`, `user.updated`). */
    public function index(Request $request)
    {
        $request->validate([
            'user_id' => ['nullable', 'integer'],
            'branch_id' => ['nullable', 'integer'],
            'action' => ['nullable', 'string', 'max:60'],
            'search' => ['nullable', 'string', 'max:100'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        return ActivityLog::with(['user:id,name', 'branch:id,code'])
            ->when($request->filled('user_id'), fn ($q) => $q->where('user_id', $request->user_id))
            ->when($request->filled('branch_id'), fn ($q) => $q->where('branch_id', $request->branch_id))
            ->when($request->filled('action'), fn ($q) => $q->where('action', 'like', $request->action.'%'))
            ->when($request->filled('search'), fn ($q) => $q->where('description', 'like', '%'.$request->search.'%'))
            ->when($request->filled('from'), fn ($q) => $q->where('created_at', '>=', $request->date('from')->startOfDay()))
            ->when($request->filled('to'), fn ($q) => $q->where('created_at', '<=', $request->date('to')->endOfDay()))
            ->orderByDesc('id')
            ->paginate($request->integer('per_page', 25))
            ->through(fn (ActivityLog $l) => [
                'id' => $l->id,
                'action' => $l->action,
                'description' => $l->description,
                'subject_type' => $l->subject_type,
                'subject_id' => $l->subject_id,
                'changes' => $l->changes,
                'ip' => $l->ip,
                'user' => $l->user ? ['id' => $l->user->id, 'name' => $l->user->name] : null,
                'branch' => $l->branch ? ['id' => $l->branch->id, 'code' => $l->branch->code] : null,
                'created_at' => $l->created_at,
            ]);
    }
}
