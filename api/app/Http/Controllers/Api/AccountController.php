<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Http\Resources\AccountResource;
use App\Models\Account;
use App\Models\Branch;
use App\Models\JournalEntry;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Bookkeeper;
use App\Support\AccountsAccess;
use App\Support\AccountsConfig;
use App\Support\Activity;
use App\Support\Books;
use App\Support\ChartOfAccounts;
use App\Support\PaymentMethods;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Chart of accounts, accounts settings, an account's statement and the trial balance. */
class AccountController extends Controller
{
    /** Every account in code order with its balance (`?branch_id`, `?to` = as of). Groups add up their children. */
    public function index(Request $request): array
    {
        $data = $request->validate(['to' => ['nullable', 'date_format:Y-m-d']]);
        $branchIds = AccountsAccess::branchIds($request);

        return Books::chart($branchIds, $data['to'] ?? null)
            ->map(fn ($r) => [...(new AccountResource($r['account']))->resolve(), 'debit' => $r['debit'], 'credit' => $r['credit'], 'balance' => $r['balance']])
            ->values()->all();
    }

    /** `{ code, name, parent_id, is_group?, kind? (general|bank|wallet), bank_name?, account_number?, description? }` — the type comes from the parent group. */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:20', 'regex:/^[0-9A-Za-z-]+$/', 'unique:accounts,code'],
            'name' => ['required', 'string', 'max:120'],
            'parent_id' => ['required', 'integer', 'exists:accounts,id'],
            'is_group' => ['boolean'],
            'kind' => ['nullable', Rule::in(['general', 'bank', 'wallet'])],
            'bank_name' => ['nullable', 'string', 'max:80'],
            'account_number' => ['nullable', 'string', 'max:40'],
            'description' => ['nullable', 'string', 'max:255'],
        ]);
        $parent = Account::findOrFail($data['parent_id']);
        if (! $parent->is_group) {
            throw new BusinessRuleException("{$parent->label()} is not a group — put the new account inside a group.");
        }
        $kind = $data['kind'] ?? 'general';
        if (($data['is_group'] ?? false) && $kind !== 'general') {
            throw new BusinessRuleException('A group can’t be a bank or wallet account.');
        }
        if ($kind !== 'general' && $parent->type !== 'asset') {
            throw new BusinessRuleException('Bank and wallet accounts are assets — put them under Assets.');
        }
        $account = Account::create([
            ...$data, 'name' => trim($data['name']), 'type' => $parent->type, 'kind' => $kind, 'is_group' => $data['is_group'] ?? false,
        ]);
        Activity::log('account.created', "Added account {$account->label()}", $account);

        return (new AccountResource($account))->response()->setStatusCode(201);
    }

    /** `{ code?, name?, parent_id?, bank_name?, account_number?, description?, is_active? }` */
    public function update(Request $request, Account $account): AccountResource
    {
        $data = $request->validate([
            'code' => ['sometimes', 'string', 'max:20', 'regex:/^[0-9A-Za-z-]+$/', Rule::unique('accounts', 'code')->ignore($account->id)],
            'name' => ['sometimes', 'string', 'max:120'],
            'parent_id' => ['sometimes', 'integer', 'exists:accounts,id'],
            'bank_name' => ['nullable', 'string', 'max:80'],
            'account_number' => ['nullable', 'string', 'max:40'],
            'description' => ['nullable', 'string', 'max:255'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
        if (isset($data['parent_id']) && $data['parent_id'] !== $account->parent_id) {
            $parent = Account::findOrFail($data['parent_id']);
            if ($account->system_key || $account->kind === 'cash') {
                throw new BusinessRuleException('This account is used by the app and stays where it is.');
            }
            if (! $parent->is_group || $parent->type !== $account->type) {
                throw new BusinessRuleException('Move it to a group of the same type ('.$account->type.').');
            }
            for ($node = $parent; $node; $node = $node->parent) {
                if ($node->id === $account->id) {
                    throw new BusinessRuleException('A group can’t be moved inside itself.');
                }
            }
        }
        if (array_key_exists('is_active', $data) && ! $data['is_active'] && $account->is_active) {
            if ($account->system_key || $account->kind === 'cash') {
                throw new BusinessRuleException('This account is used by the app and can’t be deactivated.');
            }
            if ($account->is_group && $account->children()->where('is_active', true)->exists()) {
                throw new BusinessRuleException('Deactivate the accounts inside this group first.');
            }
            // A party's payable ledger: its next expense would have nowhere to go.
            $parties = Supplier::where('payable_account_id', $account->id)->orderBy('name')->pluck('name');
            if ($parties->isNotEmpty()) {
                throw new BusinessRuleException('It is the payable ledger of '.$parties->take(3)->implode(', ').($parties->count() > 3 ? ' and '.($parties->count() - 3).' more' : '')
                    .'. Pick another ledger for '.($parties->count() > 1 ? 'them' : 'it').' in Expenses → Payees first.');
            }
            $t = Books::totals(null)->get($account->id);
            if ($t && $t->debit !== $t->credit) {
                throw new BusinessRuleException('The account still has a balance. Move it to another account first.');
            }
            if (in_array($account->id, array_map('intval', AccountsConfig::get()['method_accounts']), true)) {
                throw new BusinessRuleException('A till payment method posts to this account. Pick another one in Accounts settings first.');
            }
        }
        $before = $account->only(array_keys($data));
        $account->update($data);
        if ($changes = Activity::diff($before, $account->only(array_keys($data)))) {
            Activity::log('account.updated', "Updated account {$account->label()}", $account, $changes);
        }

        return new AccountResource($account);
    }

    /** `{ start_date, locked_through, method_accounts: { method: id }, methods: [{ method, label }] }` */
    public function settings(): array
    {
        return [
            ...AccountsConfig::get(),
            'methods' => array_map(fn ($m) => ['method' => $m, 'label' => PaymentMethods::label($m)], AccountsConfig::METHODS),
            'has_entries' => JournalEntry::exists(),
        ];
    }

    /** `{ start_date?, locked_through? (last day of a past month, null = reopen everything), method_accounts?, method_fees? (method => % kept by the bank, 0–20) }` (`accounts:manage`). */
    public function updateSettings(Request $request): array
    {
        $data = $request->validate([
            'start_date' => ['sometimes', 'date_format:Y-m-d'],
            'locked_through' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'method_accounts' => ['sometimes', 'array'],
            'method_accounts.*' => ['nullable', 'integer', 'exists:accounts,id'],
            'method_fees' => ['sometimes', 'array'],
            'method_fees.*' => ['nullable', 'numeric', 'min:0', 'max:20'],
            'stock_vouchers' => ['sometimes', Rule::in(['review', 'auto'])],
        ]);
        $clean = [];
        if (isset($data['start_date'])) {
            $first = JournalEntry::min('entry_date');
            if ($first && $data['start_date'] > $first) {
                throw new BusinessRuleException("Entries already start on {$first}; the books can’t start after that.");
            }
            $clean['start_date'] = $data['start_date'];
        }
        if (array_key_exists('locked_through', $data)) {
            $lock = $data['locked_through'];
            if ($lock !== null && ($lock !== date('Y-m-t', strtotime($lock)) || $lock >= today()->startOfMonth()->toDateString())) {
                throw new BusinessRuleException('Close whole months that have ended: pick the last day of a past month.');
            }
            // Sales, voids and refunds of those days go into the books before they close; stock vouchers
            // waiting for the accountant must be posted by them first.
            if ($lock !== null && $lock > (AccountsConfig::lockedThrough() ?? '')) {
                $waiting = app(Bookkeeper::class)->held(null, $lock);
                if ($waiting) {
                    throw new BusinessRuleException(count($waiting).' voucher'.(count($waiting) === 1 ? '' : 's').' dated up to '.$lock.' still waiting to be posted (Accounts → Vouchers to post). Post them before closing the month.');
                }
                if (! Bookkeeper::reviewed()) {
                    app(Bookkeeper::class)->postPending($lock);
                }
            }
            $clean['locked_through'] = $lock ?? '';
        }
        if (isset($data['method_accounts'])) {
            $map = [];
            foreach ($data['method_accounts'] as $method => $id) {
                if (! in_array($method, AccountsConfig::METHODS, true)) {
                    throw new BusinessRuleException("Unknown payment method: {$method}");
                }
                if ($id === null) {
                    continue;
                }
                $account = Account::find($id);
                if ($account->is_group || ! $account->is_active || $account->type !== 'asset' || $account->kind === 'cash' || $account->system_key) {
                    throw new BusinessRuleException(PaymentMethods::label($method).': pick an active asset account such as a bank, a wallet or “Card payments to receive”.');
                }
                $map[$method] = (int) $id;
            }
            $clean['method_accounts'] = $map;
        }
        if (isset($data['method_fees'])) {
            $fees = [];
            foreach ($data['method_fees'] as $method => $pct) {
                if (! in_array($method, AccountsConfig::METHODS, true)) {
                    throw new BusinessRuleException("Unknown payment method: {$method}");
                }
                if ($pct !== null && (float) $pct > 0) {
                    $fees[$method] = round((float) $pct, 2);
                }
            }
            $clean['method_fees'] = $fees;
        }
        if (isset($data['stock_vouchers'])) {
            $clean['stock_vouchers'] = $data['stock_vouchers'];
            // Holding starts now: older documents were posted (or belong to the opening entry).
            if ($data['stock_vouchers'] === 'review' && AccountsConfig::get()['stock_vouchers'] !== 'review') {
                $clean['stock_vouchers_since'] = now()->toDateTimeString();
            }
        }
        $before = AccountsConfig::get();
        AccountsConfig::put($clean);
        if ($changes = Activity::diff(array_intersect_key($before, $clean), $clean)) {
            Activity::log('accounts.settings', 'Changed accounts settings', null, $changes);
        }

        return $this->settings();
    }

    /**
     * Figures to type the opening entry from, as the app knows them now — for a branch: stock
     * at cost, what customers owe it, what it owes suppliers, and the accounts they go to.
     */
    public function openingReference(Request $request): array
    {
        $branch = AccountsAccess::branch($request, (int) $request->validate(['branch_id' => ['required', 'integer']])['branch_id']);
        $start = AccountsConfig::startDate();

        return [
            'branch' => ['id' => $branch->id, 'name' => $branch->name],
            'stock_value' => (int) round((float) DB::table('batches')->where('branch_id', $branch->id)->sum(DB::raw('qty_on_hand * unit_cost'))),
            // Party balances before the books start: what happens from the start date on posts by itself.
            'receivables' => (int) DB::table('customer_ledger_entries')->where('branch_id', $branch->id)->when($start, fn ($q) => $q->where('entry_date', '<', $start))->sum('amount'),
            'payables' => (int) DB::table('supplier_ledger_entries')->where('branch_id', $branch->id)->when($start, fn ($q) => $q->where('entry_date', '<', $start))->sum('amount'),
            'before' => $start,
            'cash_account' => (new AccountResource(ChartOfAccounts::cashFor($branch)))->resolve(),
            'accounts' => collect(['receivables', 'payables', 'inventory', 'opening_balances'])
                ->mapWithKeys(fn ($k) => [$k => (new AccountResource(ChartOfAccounts::system($k)))->resolve()]),
        ];
    }

    /** An account's statement: `?from&to&branch_id` → `{ account, opening, lines: [...], total_debit, total_credit, closing }`. */
    public function ledger(Request $request, Account $account): array
    {
        $data = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        if ($account->is_group) {
            throw new BusinessRuleException('Pick an account, not a group.');
        }

        return ['account' => (new AccountResource($account))->resolve(), ...Books::ledger($account, AccountsAccess::branchIds($request), $data['from'], $data['to'])];
    }

    /**
     * Trial balance as of `?to` (default today), `?branch_id`: each account with a balance on
     * its debit or credit side → `{ to, rows: [{ account, debit, credit }], total_debit, total_credit }`.
     */
    public function trialBalance(Request $request): array
    {
        $to = $request->validate(['to' => ['nullable', 'date_format:Y-m-d']])['to'] ?? today()->toDateString();
        $totals = Books::totals(AccountsAccess::branchIds($request), null, $to);
        $rows = Account::whereIn('id', $totals->keys())->orderBy('code')->get()
            ->map(function (Account $a) use ($totals) {
                $net = $totals[$a->id]->debit - $totals[$a->id]->credit;

                return ['account' => (new AccountResource($a))->resolve(), 'debit' => max($net, 0), 'credit' => max(-$net, 0)];
            })
            ->filter(fn ($r) => $r['debit'] || $r['credit'])->values();

        return ['to' => $to, 'rows' => $rows, 'total_debit' => $rows->sum('debit'), 'total_credit' => $rows->sum('credit')];
    }

    /**
     * Accounts a payment can go through (for the payment forms of staff without the books):
     * banks, wallets and other money accounts, plus each branch's cash → `[{ id, code, name, kind, branch_id }]`.
     */
    public function money(): array
    {
        return Account::where('is_active', true)->where('is_group', false)->where('type', 'asset')
            ->where(fn ($q) => $q->whereIn('kind', ['cash', 'bank', 'wallet'])->orWhere(fn ($w) => $w->where('kind', 'general')->whereNull('system_key')))
            ->orderBy('code')->get(['id', 'code', 'name', 'kind', 'branch_id'])
            ->map(fn ($a) => ['id' => $a->id, 'code' => $a->code, 'name' => $a->name, 'kind' => $a->kind, 'branch_id' => $a->branch_id])->all();
    }

    /** Cashiers whose drawer cash can come out of at a branch (`?branch_id`) → `[{ id, name }]`. */
    public function drawers(Request $request): array
    {
        $branch = AccountsAccess::branch($request, (int) $request->validate(['branch_id' => ['required', 'integer']])['branch_id']);

        return User::where('is_active', true)->orderBy('name')->get()
            ->filter(fn (User $u) => $u->canUseBranch($branch) && $u->can('sales:create'))
            ->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name])->values()->all();
    }

    /**
     * The books against the app's own records (`?branch_id`): Accounts receivable vs customer
     * balances, Accounts payable vs supplier balances, Inventory vs stock at cost, and anything
     * left in "Till payments to sort out" → `{ rows: [{ key, label, books, records, difference }], balanced }`.
     */
    public function booksCheck(Request $request): array
    {
        $ids = AccountsAccess::branchIds($request);
        $totals = Books::totals($ids);
        $bal = function (string $key) use ($totals) {
            $a = ChartOfAccounts::system($key);
            $t = $totals[$a->id] ?? (object) ['debit' => 0, 'credit' => 0];

            return Books::signed($a, $t->debit, $t->credit);
        };
        $scope = fn ($q, string $col = 'branch_id') => $ids === null ? $q : $q->whereIn($col, $ids);
        $rows = [
            ['key' => 'receivables', 'label' => 'Customers owe (Accounts receivable)', 'books' => $bal('receivables'),
                'records' => (int) $scope(DB::table('customer_ledger_entries'))->sum('amount')],
            ['key' => 'payables', 'label' => 'Owed to suppliers (Accounts payable)', 'books' => $bal('payables'),
                'records' => (int) $scope(DB::table('supplier_ledger_entries'))->sum('amount')],
            ['key' => 'inventory', 'label' => 'Stock at cost (Inventory)', 'books' => $bal('inventory'),
                'records' => (int) round((float) $scope(DB::table('batches'))->sum(DB::raw('qty_on_hand * unit_cost')))],
            ['key' => 'expenses_payable', 'label' => 'Expenses recorded, not paid (Expenses payable)', 'books' => $bal('expenses_payable'),
                // Bills owed in Expenses payable (a party with its own ledger is owed there instead).
                'records' => (int) $scope(DB::table('expense_bills'))->whereNull('voided_at')->where('payable_account_id', ChartOfAccounts::system('expenses_payable')->id)->sum(DB::raw('amount + advance_tax'))
                    - (int) DB::table('expense_payment_bills')->join('expense_payments', 'expense_payments.id', '=', 'expense_payment_bills.expense_payment_id')
                        ->join('expense_bills', 'expense_bills.id', '=', 'expense_payment_bills.expense_bill_id')->where('expense_bills.payable_account_id', ChartOfAccounts::system('expenses_payable')->id)
                        ->whereNull('expense_payments.voided_at')->when($ids !== null, fn ($q) => $q->whereIn('expense_payments.branch_id', $ids))->sum('expense_payment_bills.amount')],
            ['key' => 'till_suspense', 'label' => 'Till payments to sort out (set the account in Accounts settings, then move them with a journal voucher)', 'books' => $bal('till_suspense'), 'records' => 0],
        ];
        $rows = array_map(fn ($r) => [...$r, 'difference' => $r['books'] - $r['records']], $rows);
        $debit = $totals->sum('debit');

        $pending = Bookkeeper::pending($ids);
        $held = app(Bookkeeper::class)->held($ids);

        return [
            'rows' => $rows, 'balanced' => $debit === $totals->sum('credit'), 'start_date' => AccountsConfig::startDate(),
            // Bills, voids and returns not yet in the books: customers, stock and cash differ by them until they post.
            'pending' => ['days' => count($pending), 'sales' => array_sum(array_column($pending, 'sales')), 'voids' => array_sum(array_column($pending, 'voids')), 'returns' => array_sum(array_column($pending, 'returns')),
                // Vouchers waiting for the accountant (stock documents; daily sales too when `review`).
                'vouchers' => count($held), 'review' => Bookkeeper::reviewed()],
        ];
    }

    /**
     * Profit & loss for `?from&to` (`branch_id`; `by=month` adds a figure per month):
     * `{ from, to, months, sections: [{ key: income|cost_of_sales|expenses, label, rows: [{ account, depth, amount, months }], total }], gross_profit, net_profit }`.
     * Income counts credits, costs debits; groups add up their children.
     */
    public function profitLoss(Request $request): array
    {
        $data = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'by' => ['nullable', Rule::in(['month'])],
        ]);
        $ids = AccountsAccess::branchIds($request);
        $months = [];
        if (($data['by'] ?? null) === 'month') {
            for ($m = substr($data['from'], 0, 7); $m <= substr($data['to'], 0, 7); $m = date('Y-m', strtotime("{$m}-01 +1 month"))) {
                $months[] = $m;
            }
            if (count($months) > 24) {
                throw new BusinessRuleException('Month by month covers at most 24 months.');
            }
        }
        $accounts = Account::whereIn('type', ['income', 'expense'])->orderBy('code')->get();
        $byId = $accounts->keyBy('id');
        $amounts = $this->periodAmounts($accounts, $ids, $data['from'], $data['to']);
        $perMonth = [];
        foreach ($months as $m) {
            $first = max("{$m}-01", $data['from']);
            $last = min(date('Y-m-t', strtotime("{$m}-01")), $data['to']);
            $perMonth[$m] = $this->periodAmounts($accounts, $ids, $first, $last);
        }

        // Cost of sales = the top group holding Cost of goods sold; the other expense groups are running costs.
        $root = fn (Account $a) => (function () use ($a, $byId) {
            for ($n = $a; $n->parent_id && isset($byId[$n->parent_id]); $n = $byId[$n->parent_id]);

            return $n;
        })();
        $costRoot = $root(ChartOfAccounts::system('cogs'))->id;
        $section = fn (Account $a) => $a->type === 'income' ? 'income' : ($root($a)->id === $costRoot ? 'cost_of_sales' : 'expenses');
        $depth = function (Account $a) use ($byId) {
            $d = 0;
            for ($n = $a; $n->parent_id && isset($byId[$n->parent_id]); $n = $byId[$n->parent_id]) {
                $d++;
            }

            return $d;
        };

        $sections = ['income' => 'Income', 'cost_of_sales' => 'Cost of sales', 'expenses' => 'Expenses'];
        $out = [];
        foreach ($sections as $key => $label) {
            $rows = $accounts->filter(fn ($a) => $section($a) === $key && ($amounts[$a->id] ?? 0) !== 0)
                ->map(fn ($a) => [
                    'account' => ['id' => $a->id, 'code' => $a->code, 'name' => $a->name, 'is_group' => $a->is_group],
                    'depth' => $depth($a),
                    'amount' => $amounts[$a->id],
                    'months' => array_map(fn ($m) => $perMonth[$m][$a->id] ?? 0, $months),
                ])->values();
            $tops = $accounts->filter(fn ($a) => $section($a) === $key && ! $a->parent_id);
            $out[] = [
                'key' => $key, 'label' => $label, 'rows' => $rows,
                'total' => (int) $tops->sum(fn ($a) => $amounts[$a->id] ?? 0),
                'months' => array_map(fn ($m) => (int) $tops->sum(fn ($a) => $perMonth[$m][$a->id] ?? 0), $months),
            ];
        }
        [$income, $cost, $expenses] = array_column($out, 'total');
        $monthly = fn (int $i) => array_map(fn ($k) => $out[$i]['months'][$k], array_keys($months));

        return [
            'from' => $data['from'], 'to' => $data['to'], 'months' => $months, 'sections' => $out,
            'gross_profit' => $income - $cost,
            'net_profit' => $income - $cost - $expenses,
            'net_months' => array_map(fn ($k) => $out[0]['months'][$k] - $out[1]['months'][$k] - $out[2]['months'][$k], array_keys($months)),
        ];
    }

    /**
     * Balance sheet as of `?to` (`branch_id`): assets, liabilities and equity as trees, with the
     * year's profit (July–June) and profit of earlier years shown in equity — there are no
     * closing entries. → `{ to, year_start, sections: [{ key, label, rows: [{ account, depth, amount }], total }], profit_this_year, profit_earlier, balanced }`
     */
    public function balanceSheet(Request $request): array
    {
        $to = $request->validate(['to' => ['nullable', 'date_format:Y-m-d']])['to'] ?? today()->toDateString();
        $ids = AccountsAccess::branchIds($request);
        $yearStart = AccountsConfig::yearStart($to);
        $chart = Books::chart($ids, $to);
        $byId = $chart->keyBy(fn ($r) => $r['account']->id);
        $depth = function (Account $a) use ($byId) {
            $d = 0;
            for ($n = $a; $n->parent_id && isset($byId[$n->parent_id]); $n = $byId[$n->parent_id]['account']) {
                $d++;
            }

            return $d;
        };
        $pl = fn (?string $from, string $until) => (function () use ($ids, $from, $until) {
            $t = Books::totals($ids, $from, $until);
            $types = Account::whereIn('id', $t->keys())->pluck('type', 'id');

            return (int) $t->sum(fn ($x, $id) => match ($types[$id] ?? null) {
                'income' => $x->credit - $x->debit,
                'expense' => -($x->debit - $x->credit),
                default => 0,
            });
        })();
        $thisYear = $pl($yearStart, $to);
        $earlier = $pl(null, date('Y-m-d', strtotime("{$yearStart} -1 day")));

        $sections = [];
        foreach (['asset' => 'Assets', 'liability' => 'Liabilities', 'equity' => 'Equity'] as $type => $label) {
            $rows = $chart->filter(fn ($r) => $r['account']->type === $type && ($r['balance'] !== 0 || ($r['account']->is_group && ! $r['account']->parent_id)))
                ->map(fn ($r) => [
                    'account' => ['id' => $r['account']->id, 'code' => $r['account']->code, 'name' => $r['account']->name, 'is_group' => $r['account']->is_group],
                    'depth' => $depth($r['account']),
                    'amount' => $r['balance'],
                ])->values()->all();
            $total = (int) $chart->filter(fn ($r) => $r['account']->type === $type && ! $r['account']->parent_id)->sum('balance');
            if ($type === 'equity') {
                $rows[] = ['account' => ['id' => null, 'code' => '', 'name' => 'Profit of earlier years (not yet moved to Retained earnings)', 'is_group' => false], 'depth' => 1, 'amount' => $earlier];
                $rows[] = ['account' => ['id' => null, 'code' => '', 'name' => 'Profit this year (since '.date('j M Y', strtotime($yearStart)).')', 'is_group' => false], 'depth' => 1, 'amount' => $thisYear];
                $total += $earlier + $thisYear;
            }
            $sections[] = ['key' => $type, 'label' => $label, 'rows' => $rows, 'total' => $total];
        }

        return [
            'to' => $to, 'year_start' => $yearStart, 'sections' => $sections,
            'profit_this_year' => $thisYear, 'profit_earlier' => $earlier,
            'balanced' => $sections[0]['total'] === $sections[1]['total'] + $sections[2]['total'],
        ];
    }

    /**
     * Cash & bank: each money account for `?from&to` (`branch_id`) → `{ rows: [{ account, opening, in, out, closing }], totals }`.
     */
    public function cashBook(Request $request): array
    {
        $data = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $ids = AccountsAccess::branchIds($request);
        $before = Books::totals($ids, null, date('Y-m-d', strtotime("{$data['from']} -1 day")));
        $during = Books::totals($ids, $data['from'], $data['to']);
        $rows = Account::with('branch:id,name,code')->whereIn('kind', ['cash', 'bank', 'wallet'])->where('is_group', false)->orderBy('code')->get()
            ->map(function (Account $a) use ($before, $during) {
                $b = $before[$a->id] ?? (object) ['debit' => 0, 'credit' => 0];
                $d = $during[$a->id] ?? (object) ['debit' => 0, 'credit' => 0];
                $opening = $b->debit - $b->credit;

                return ['account' => (new AccountResource($a))->resolve(), 'opening' => $opening, 'in' => $d->debit, 'out' => $d->credit, 'closing' => $opening + $d->debit - $d->credit];
            })
            ->filter(fn ($r) => $r['account']['is_active'] || $r['opening'] || $r['in'] || $r['out'])
            ->values();

        return ['rows' => $rows, 'totals' => collect(['opening', 'in', 'out', 'closing'])->mapWithKeys(fn ($k) => [$k => (int) $rows->sum($k)])];
    }

    /** Income (credit − debit) and costs (debit − credit) per account id for a period, rolled up into groups. */
    private function periodAmounts($accounts, ?array $ids, string $from, string $to): array
    {
        $totals = Books::totals($ids, $from, $to);
        $byId = $accounts->keyBy('id');
        $sum = [];
        foreach ($accounts as $a) {
            $t = $totals[$a->id] ?? null;
            if (! $t) {
                continue;
            }
            $v = $a->type === 'income' ? $t->credit - $t->debit : $t->debit - $t->credit;
            for ($n = $a; $n; $n = $n->parent_id ? ($byId[$n->parent_id] ?? null) : null) {
                $sum[$n->id] = ($sum[$n->id] ?? 0) + $v;
            }
        }

        return $sum;
    }

    /** Days whose sales, voids or refunds aren't in the books yet (`?branch_id`) → `[{ branch_id, date, sales, voids, returns }]`. */
    public function pendingSales(Request $request): array
    {
        return Bookkeeper::pending(AccountsAccess::branchIds($request));
    }

    /** Vouchers waiting for the accountant (GRNs, purchase returns, adjustments, opening stock; `?branch_id`) — see Bookkeeper::held. */
    public function heldVouchers(Request $request, Bookkeeper $books): array
    {
        return $books->held(AccountsAccess::branchIds($request));
    }

    /** `{ keys: [..], note? }` → posts those waiting vouchers → `{ vouchers: [{ id, number, type, memo, total }] }` (`accounts:post`). */
    public function postHeldVouchers(Request $request, Bookkeeper $books): array
    {
        $data = $request->validate([
            'keys' => ['required', 'array', 'min:1', 'max:500'],
            'keys.*' => ['string', 'max:60'],
            'note' => ['nullable', 'string', 'max:120'],
        ]);
        $posted = $books->postHeld($data['keys'], AccountsAccess::branchIds($request), $data['note'] ?? null);

        return ['vouchers' => array_map(fn ($e) => ['id' => $e->id, 'number' => $e->number, 'type' => $e->type, 'memo' => $e->memo, 'total' => $e->total], $posted)];
    }

    /** Posts them now, up to `until` (default today — the rest of today follows tonight) → `{ vouchers: [{ id, number, type, memo, total }] }`. */
    public function postSales(Request $request, Bookkeeper $books): array
    {
        $until = $request->validate(['until' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today']])['until'] ?? today()->toDateString();
        $ids = AccountsAccess::branchIds($request);
        $posted = [];
        // A day's vouchers cover the whole business (lines by branch).
        foreach (array_unique(array_column(Bookkeeper::pending($ids, $until), 'date')) as $date) {
            $posted = [...$posted, ...$books->postDay($date)];
        }
        if ($posted) {
            Activity::log('accounts.sales-posted', 'Posted '.count($posted).' daily sales / void / refund voucher(s) up to '.$until, null);
        }

        return ['vouchers' => array_map(fn ($e) => ['id' => $e->id, 'number' => $e->number, 'type' => $e->type, 'memo' => $e->memo, 'total' => $e->total], $posted)];
    }
}
