<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Http\Resources\JournalEntryResource;
use App\Models\Account;
use App\Models\JournalEntry;
use App\Models\Sale;
use App\Models\SaleReturn;
use App\Services\JournalService;
use App\Support\AccountsAccess;
use App\Support\ChartOfAccounts;
use App\Support\PaymentAccounts;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The day book and the entries the accountant makes by hand: expenses, transfers, owner
 * capital / drawings, journal vouchers and the opening entry. Amounts are paisa.
 */
class JournalController extends Controller
{
    public function __construct(private readonly JournalService $journal) {}

    /** Day book, newest first: `?from&to&branch_id&type&account_id&search` (number, memo, payee, reference). */
    public function index(Request $request)
    {
        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'type' => ['nullable', 'string', 'max:30'],
            'account_id' => ['nullable', 'integer'],
            'search' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $branchIds = AccountsAccess::branchIds($request);
        $search = trim($data['search'] ?? '');

        return JournalEntry::with(['branch:id,code,name', 'lines.account:id,code,name,kind', 'creator:id,name', 'reversedBy:id,number,reversal_of_id', 'reversalOf:id,number'])
            // A voucher shows for a branch when any of its lines is that branch's (whole-business day vouchers).
            ->when($branchIds !== null, fn ($q) => $q->where(fn ($w) => $w->whereIn('branch_id', $branchIds)
                ->orWhereHas('lines', fn ($l) => $l->whereIn('branch_id', $branchIds))))
            ->when($data['from'] ?? null, fn ($q, $v) => $q->where('entry_date', '>=', $v))
            ->when($data['to'] ?? null, fn ($q, $v) => $q->where('entry_date', '<=', $v))
            ->when($data['type'] ?? null, fn ($q, $v) => $q->where('type', $v))
            ->when($data['account_id'] ?? null, fn ($q, $v) => $q->whereHas('lines', fn ($l) => $l->where('account_id', $v)))
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w->where('number', 'like', "%{$search}%")->orWhere('memo', 'like', "%{$search}%")
                ->orWhere('payee', 'like', "%{$search}%")->orWhere('reference', 'like', "%{$search}%")))
            ->orderByDesc('entry_date')->orderByDesc('id')
            ->paginate($data['per_page'] ?? 25)
            ->through(fn ($e) => (new JournalEntryResource($e))->resolve());
    }

    /** The voucher a document posted (e.g. `?type=SupplierPayment&id=5`) — to print it straight after posting. 404 if none yet. */
    public function forSource(Request $request): JournalEntryResource
    {
        $data = $request->validate(['type' => ['required', 'string', 'max:60'], 'id' => ['required', 'integer']]);
        $entry = JournalEntry::where('source_type', $data['type'])->where('source_id', $data['id'])->latest('id')->firstOrFail();

        return $this->show($request, $entry);
    }

    public function show(Request $request, JournalEntry $entry): JournalEntryResource
    {
        $this->canSee($request, $entry);

        return new JournalEntryResource($entry->load(['branch:id,code,name', 'lines.account:id,code,name,kind', 'creator:id,name', 'reversedBy:id,number,reversal_of_id', 'reversalOf:id,number', 'drawerUser:id,name']));
    }

    /**
     * `{ type, entry_date, branch_id, memo?, payee?, reference?, … }` then by type:
     * - expense (a payment): `account_id` (an expense, or a liability the accountant made — Salaries payable,
     *   Rent payable…: paying off what was booked as owed), `paid_from_id` (cash / bank / wallet), `amount`
     * - transfer: `from_id`, `to_id` (money accounts), `amount`
     * - capital / drawings: `account_id` (the money account it goes into / comes out of), `amount`
     * - journal / opening: `lines: [{ account_id, debit, credit, memo? }]`
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', Rule::in(JournalEntry::MANUAL_TYPES)],
            'entry_date' => ['required', 'date_format:Y-m-d'],
            'branch_id' => ['required', 'integer'],
            'memo' => ['nullable', 'string', 'max:255'],
            'payee' => ['nullable', 'string', 'max:120'],
            'reference' => ['nullable', 'string', 'max:60'],
            'drawer_user_id' => ['nullable', 'integer'],
            'amount' => ['required_unless:type,journal,opening', 'integer', 'min:1', 'max:100000000000'],
            'account_id' => ['required_if:type,expense,capital,drawings', 'integer', 'exists:accounts,id'],
            'paid_from_id' => ['required_if:type,expense', 'integer', 'exists:accounts,id'],
            'from_id' => ['required_if:type,transfer', 'integer', 'exists:accounts,id'],
            'to_id' => ['required_if:type,transfer', 'integer', 'exists:accounts,id', 'different:from_id'],
            'lines' => ['required_if:type,journal,opening', 'array', 'max:200'],
            'lines.*.account_id' => ['required', 'integer', 'exists:accounts,id'],
            'lines.*.debit' => ['nullable', 'integer', 'min:0', 'max:100000000000'],
            'lines.*.credit' => ['nullable', 'integer', 'min:0', 'max:100000000000'],
            'lines.*.memo' => ['nullable', 'string', 'max:255'],
        ]);
        $branch = AccountsAccess::branch($request, $data['branch_id']);
        $type = $data['type'];
        $amount = (int) ($data['amount'] ?? 0);
        $money = function (int $id, string $what): Account {
            $a = Account::findOrFail($id);
            if (! $a->isMoney()) {
                throw new BusinessRuleException("{$what} must be a cash, bank or wallet account.");
            }

            return $a;
        };

        [$memo, $lines] = match ($type) {
            'expense' => (function () use ($data, $money, $amount) {
                $expense = Account::findOrFail($data['account_id']);
                // A liability the app keeps itself (supplier payables, taxes, …) is settled by its own documents.
                $owed = $expense->type === 'liability' && ! $expense->system_key;
                if ($expense->type !== 'expense' && ! $owed) {
                    throw new BusinessRuleException("{$expense->label()} can’t be paid here — pick an expense, or an amount owed such as Salaries payable.");
                }
                $from = $money($data['paid_from_id'], 'Paid from');

                return [$expense->name, [['account' => $expense, 'debit' => $amount], ['account' => $from, 'credit' => $amount]]];
            })(),
            'transfer' => (function () use ($data, $money, $amount) {
                $from = $money($data['from_id'], 'From');
                $to = $money($data['to_id'], 'To');

                return ["{$from->name} → {$to->name}", [['account' => $to, 'debit' => $amount], ['account' => $from, 'credit' => $amount]]];
            })(),
            'capital' => (function () use ($data, $money, $amount) {
                $into = $money($data['account_id'], 'The account');

                return ['Capital put in by the owner', [['account' => $into, 'debit' => $amount], ['account' => ChartOfAccounts::system('capital'), 'credit' => $amount]]];
            })(),
            'drawings' => (function () use ($data, $money, $amount) {
                $from = $money($data['account_id'], 'The account');

                return ['Taken out by the owner', [['account' => ChartOfAccounts::system('drawings'), 'debit' => $amount], ['account' => $from, 'credit' => $amount]]];
            })(),
            default => [$type === 'opening' ? 'Opening balances' : null, collect($data['lines'])->map(fn ($l) => [
                'account' => Account::findOrFail($l['account_id']),
                'debit' => (int) ($l['debit'] ?? 0),
                'credit' => (int) ($l['credit'] ?? 0),
                'memo' => $l['memo'] ?? null,
            ])->all()],
        };
        $memo = trim((string) ($data['memo'] ?? '')) ?: $memo;
        // Cash out of a cashier's drawer: only when money leaves this branch's cash account (expense, drawings, transfer).
        $drawer = null;
        if (! empty($data['drawer_user_id'])) {
            $cash = ChartOfAccounts::cashFor($branch)->id;
            $outOfCash = collect($lines)->contains(fn ($l) => $l['account']->id === $cash && ($l['credit'] ?? 0) > 0);
            if (! in_array($type, ['expense', 'drawings', 'transfer'], true) || ! $outOfCash) {
                throw new BusinessRuleException('A drawer can be named only when cash leaves this branch’s cash account.');
            }
            $drawer = PaymentAccounts::drawer((int) $data['drawer_user_id'], 'cash', $branch);
        }
        if (! $memo) {
            throw new BusinessRuleException('Describe the entry (narration).', ['memo' => ['Describe the entry.']]);
        }

        $entry = $this->journal->post([
            'branch' => $branch, 'date' => $data['entry_date'], 'type' => $type, 'memo' => $memo,
            'payee' => $data['payee'] ?? null, 'reference' => $data['reference'] ?? null, 'manual' => true, 'drawer_user_id' => $drawer,
        ], $lines);

        return (new JournalEntryResource($entry->load(['branch:id,code,name', 'creator:id,name'])))->response()->setStatusCode(201);
    }

    /** `{ reason, date? }` → the reversing entry. */
    public function reverse(Request $request, JournalEntry $entry): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:150'],
            'date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
        ]);
        AccountsAccess::branch($request, $entry->branch_id);
        $reversal = $this->journal->reverse($entry, $data['date'] ?? today()->toDateString(), trim($data['reason']));

        return (new JournalEntryResource($reversal->load(['branch:id,code,name', 'creator:id,name', 'reversalOf:id,number'])))->response()->setStatusCode(201);
    }

    /**
     * The documents a daily voucher holds — bills (sales / voids) or returns (refunds) — with
     * their totals: `{ kind: sales|voids|returns|null, rows: [{ id, number, time, customer, total, methods }], total }`.
     */
    public function documents(Request $request, JournalEntry $entry): array
    {
        $this->canSee($request, $entry);
        // A whole-business day voucher: only the bills of the user's own branches.
        $mine = $request->user()->hasAllBranches() ? null : $request->user()->branches->pluck('id')->all();
        $kind = ['sales-day' => 'sales', 'voids-day' => 'voids', 'returns-day' => 'returns'][$entry->type] ?? null;
        if ($kind === 'returns') {
            $rows = SaleReturn::with('sale:id,number')->where('journal_entry_id', $entry->id)->when($mine !== null, fn ($q) => $q->whereIn('branch_id', $mine))->orderBy('id')->get()
                ->map(fn ($r) => ['id' => $r->id, 'number' => $r->number, 'sale_number' => $r->sale?->number, 'time' => $r->created_at->toIso8601String(), 'method' => $r->refund_method, 'total' => $r->total]);
        } elseif ($kind) {
            $rows = Sale::with(['payments:id,sale_id,method,amount', 'customer:id,name'])->where($kind === 'sales' ? 'journal_entry_id' : 'void_journal_entry_id', $entry->id)->when($mine !== null, fn ($q) => $q->whereIn('branch_id', $mine))->orderBy('id')->get()
                ->map(fn ($s) => [
                    'id' => $s->id, 'number' => $s->number, 'time' => $s->created_at->toIso8601String(), 'customer' => $s->customer?->name,
                    'methods' => $s->payments->map(fn ($p) => ['method' => $p->method, 'amount' => $p->amount])->values(), 'total' => $s->total,
                ]);
        } else {
            $rows = collect();
        }

        return ['kind' => $kind, 'rows' => $rows->values(), 'total' => (int) $rows->sum('total')];
    }

    /** Like the list: a voucher is the user's when its branch is, or any of its lines' branches is (whole-business day vouchers). */
    private function canSee(Request $request, JournalEntry $entry): void
    {
        $user = $request->user();
        if ($user->hasAllBranches()) {
            return;
        }
        $mine = $user->branches->pluck('id')->all();
        abort_unless(in_array($entry->branch_id, $mine, true) || $entry->lines()->whereIn('branch_id', $mine)->exists(), 403, 'You do not have access to this branch.');
    }
}
