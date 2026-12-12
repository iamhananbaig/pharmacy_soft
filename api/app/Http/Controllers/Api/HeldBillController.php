<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\HeldBill;
use App\Support\Activity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Bills on hold at the active branch 🏬. Any till of the branch sees them all (a customer
 * parked on one counter can pay at another). Resuming = `DELETE` (it returns the bill).
 */
class HeldBillController extends Controller
{
    /** `[{ id, label, item_count, total, held_by, created_at, payload }]`, oldest first. */
    public function index(Request $request): array
    {
        $branch = $this->branch($request);
        $this->prune($branch);

        return HeldBill::with('user:id,name')->where('branch_id', $branch->id)->orderBy('id')->get()
            ->map(fn (HeldBill $h) => $this->row($h))->all();
    }

    /** `{ label?, payload (the till's draft), item_count, total (paisa, as last priced) }` → 201 */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'label' => ['nullable', 'string', 'max:100'],
            'payload' => ['required', 'array'],
            'payload.lines' => ['required', 'array', 'min:1', 'max:200'],
            'item_count' => ['required', 'integer', 'min:1', 'max:200'],
            'total' => ['required', 'integer', 'min:0'],
        ]);
        $data['payload'] = $request->input('payload'); // the till's draft as it is
        $branch = $this->branch($request);
        $this->prune($branch);
        if (HeldBill::where('branch_id', $branch->id)->count() >= HeldBill::MAX_PER_BRANCH) {
            throw new BusinessRuleException('Too many bills on hold — finish or clear some first.');
        }
        if (strlen(json_encode($data['payload'])) > 200_000) {
            throw new BusinessRuleException('This bill is too big to hold.');
        }
        $held = HeldBill::create([...$data, 'branch_id' => $branch->id, 'user_id' => $request->user()->id]);
        Activity::log('held-bill.held', 'Put a bill on hold: '.$this->describe($held), $held);

        return response()->json($this->row($held->load('user:id,name')), 201);
    }

    /** Take the bill back to a till (or throw it away): it leaves the list. → the bill. */
    public function destroy(Request $request, HeldBill $heldBill): array
    {
        abort_if($heldBill->branch_id !== $this->branch($request)->id, 404);
        $row = $this->row($heldBill->load('user:id,name'));
        // Taken back to a till, or thrown away (`?discard=1`).
        $resumed = ! $request->boolean('discard');
        Activity::log($resumed ? 'held-bill.resumed' : 'held-bill.discarded', ($resumed ? 'Took back' : 'Threw away').' a held bill: '.$this->describe($heldBill)
            .($heldBill->user_id !== $request->user()->id ? " (held by {$heldBill->user?->name})" : ''));
        $heldBill->delete();

        return $row;
    }

    private function describe(HeldBill $h): string
    {
        return ($h->label ? "“{$h->label}”, " : '')."{$h->item_count} item".($h->item_count === 1 ? '' : 's').', Rs '.number_format($h->total / 100, 2);
    }

    private function row(HeldBill $h): array
    {
        return [
            'id' => $h->id,
            'label' => $h->label,
            'item_count' => $h->item_count,
            'total' => $h->total,
            'held_by' => $h->user?->name,
            'created_at' => $h->created_at,
            'payload' => $h->payload,
        ];
    }

    private function prune(Branch $branch): void
    {
        HeldBill::where('branch_id', $branch->id)->where('created_at', '<', now()->subDays(HeldBill::KEEP_DAYS))->delete();
    }

    private function branch(Request $request): Branch
    {
        return $request->attributes->get('branch');
    }
}
