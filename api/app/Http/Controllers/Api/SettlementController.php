<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Settlement;
use App\Services\SettlementService;
use App\Support\AccountsAccess;
use App\Support\PaymentMethods;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Card / wallet payouts from the bank: what is still owed per day, and the payouts that settle it. */
class SettlementController extends Controller
{
    public function __construct(private readonly SettlementService $settlements) {}

    /**
     * `?method&branch_id&all` → `{ methods: [{ method, label, account, fee_percent }], days: [{ branch, date,
     * takings, refunds, settled, open, age_days }], total_open }` — only days with something open unless `all`.
     */
    public function open(Request $request): array
    {
        $data = $request->validate(['method' => ['nullable', 'string', 'max:20'], 'all' => ['nullable', 'boolean']]);
        $methods = $this->settlements->methods();
        $method = $data['method'] ?? ($methods[0]['method'] ?? null);
        $days = $method ? $this->settlements->days($method, AccountsAccess::branchIds($request), ! ($data['all'] ?? false)) : collect();

        return ['methods' => $methods, 'method' => $method, 'days' => $days->values(), 'total_open' => (int) $days->sum('open')];
    }

    /** Payouts, newest first: `?method` → paginated `{ id, number, method, label, settlement_date, received, written_off, bank_account, reference, days, reversed_at, created_by }`. */
    public function index(Request $request)
    {
        $method = $request->validate(['method' => ['nullable', 'string', 'max:20']])['method'] ?? null;
        $ids = AccountsAccess::branchIds($request);

        return Settlement::with(['days.branch:id,code,name', 'bankAccount:id,code,name', 'creator:id,name'])
            ->when($method, fn ($q) => $q->where('method', $method))
            ->when($ids !== null, fn ($q) => $q->whereHas('days', fn ($d) => $d->whereIn('branch_id', $ids)))
            ->orderByDesc('settlement_date')->orderByDesc('id')->paginate(20)
            ->through(fn (Settlement $s) => $this->row($s));
    }

    /** `{ method, bank_account_id, settlement_date, received, written_off?, reference?, notes?, days: [{ branch_id, date, amount }] }` (paisa) → 201 */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'method' => ['required', 'string', 'max:20'],
            'bank_account_id' => ['required', 'integer', 'exists:accounts,id'],
            'settlement_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'received' => ['required', 'integer', 'min:0'],
            'written_off' => ['nullable', 'integer', 'min:0'],
            'reference' => ['nullable', 'string', 'max:60'],
            'notes' => ['nullable', 'string', 'max:255'],
            'days' => ['required', 'array', 'min:1', 'max:400'],
            'days.*.branch_id' => ['required', 'integer'],
            'days.*.date' => ['required', 'date_format:Y-m-d'],
            'days.*.amount' => ['required', 'integer', 'min:0'],
        ]);
        foreach (array_unique(array_column($data['days'], 'branch_id')) as $branchId) {
            AccountsAccess::branch($request, (int) $branchId);
        }
        $settlement = $this->settlements->create($data, AccountsAccess::branchIds($request));

        return response()->json($this->row($settlement->load(['days.branch:id,code,name', 'bankAccount:id,code,name', 'creator:id,name'])), 201);
    }

    /** `{ reason }` → the days it covered are open again. */
    public function reverse(Request $request, Settlement $settlement): array
    {
        $reason = trim($request->validate(['reason' => ['required', 'string', 'min:3', 'max:150']])['reason']);
        foreach ($settlement->days()->pluck('branch_id')->unique() as $branchId) {
            AccountsAccess::branch($request, (int) $branchId);
        }

        return $this->row($this->settlements->reverse($settlement, $reason)->load(['days.branch:id,code,name', 'bankAccount:id,code,name', 'creator:id,name']));
    }

    private function row(Settlement $s): array
    {
        return [
            'id' => $s->id, 'number' => $s->number, 'method' => $s->method, 'label' => PaymentMethods::label($s->method),
            'settlement_date' => $s->settlement_date->toDateString(), 'received' => $s->received, 'written_off' => $s->written_off,
            'bank_account' => ['id' => $s->bankAccount->id, 'code' => $s->bankAccount->code, 'name' => $s->bankAccount->name],
            'reference' => $s->reference, 'notes' => $s->notes, 'journal_entry_id' => $s->journal_entry_id,
            'days' => $s->days->map(fn ($d) => ['branch' => ['id' => $d->branch->id, 'code' => $d->branch->code], 'date' => $d->date->toDateString(), 'amount' => $d->amount])->values(),
            'reversed_at' => $s->reversed_at?->toIso8601String(), 'created_by' => $s->creator?->name,
        ];
    }
}
