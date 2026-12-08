<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\VoidRequest;
use App\Services\VoidService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Void requests of the active branch 🏬. Approvers see all; others see their own. */
class VoidRequestController extends Controller
{
    public function __construct(private readonly VoidService $voids) {}

    /** Paginated, newest first. `?status=pending|approved|rejected`. */
    public function index(Request $request)
    {
        $request->validate(['status' => ['nullable', Rule::in([VoidRequest::PENDING, VoidRequest::APPROVED, VoidRequest::REJECTED])]]);
        $user = $request->user();

        return VoidRequest::with(['sale.cashier:id,name', 'requester:id,name', 'reviewer:id,name'])
            ->whereHas('sale', fn ($q) => $q->where('branch_id', $this->branch($request)->id))
            ->when(! $user->can('sales:void-approve'), fn ($q) => $q->where('requested_by', $user->id))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->status))
            ->orderByDesc('id')
            ->paginate(25)
            ->through(fn (VoidRequest $v) => $this->row($v));
    }

    /** `{ note? }` */
    public function approve(Request $request, VoidRequest $voidRequest): array
    {
        $this->own($request, $voidRequest);
        $note = $request->validate(['note' => ['nullable', 'string', 'max:255']])['note'] ?? null;

        return $this->row($this->voids->approve($voidRequest, $request->user(), $note)->refresh());
    }

    /** `{ note? }` */
    public function reject(Request $request, VoidRequest $voidRequest): array
    {
        $this->own($request, $voidRequest);
        $note = $request->validate(['note' => ['nullable', 'string', 'max:255']])['note'] ?? null;

        return $this->row($this->voids->reject($voidRequest, $request->user(), $note)->refresh());
    }

    private function row(VoidRequest $v): array
    {
        $v->loadMissing(['sale.cashier:id,name', 'requester:id,name', 'reviewer:id,name']);

        return [
            'id' => $v->id,
            'status' => $v->status,
            'reason' => $v->reason,
            'sale' => ['id' => $v->sale->id, 'number' => $v->sale->number, 'total' => $v->sale->total, 'cashier' => $v->sale->cashier?->name, 'created_at' => $v->sale->created_at],
            'requested_by' => $v->requester->name,
            'reviewed_by' => $v->reviewer?->name,
            'review_note' => $v->review_note,
            'created_at' => $v->created_at,
            'reviewed_at' => $v->reviewed_at,
        ];
    }

    private function own(Request $request, VoidRequest $v): void
    {
        abort_if($v->sale->branch_id !== $this->branch($request)->id, 404);
    }

    private function branch(Request $request): Branch
    {
        return $request->attributes->get('branch');
    }
}
