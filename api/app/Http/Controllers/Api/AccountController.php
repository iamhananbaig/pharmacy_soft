<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Http\Resources\AccountResource;
use App\Models\Account;
use App\Models\JournalEntry;
use App\Models\User;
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

    /** `{ start_date?, method_accounts? }` (`accounts:manage`). */
    public function updateSettings(Request $request): array
    {
        $data = $request->validate([
            'start_date' => ['sometimes', 'date_format:Y-m-d'],
            'method_accounts' => ['sometimes', 'array'],
            'method_accounts.*' => ['nullable', 'integer', 'exists:accounts,id'],
        ]);
        $clean = [];
        if (isset($data['start_date'])) {
            $first = JournalEntry::min('entry_date');
            if ($first && $data['start_date'] > $first) {
                throw new BusinessRuleException("Entries already start on {$first}; the books can’t start after that.");
            }
            $clean['start_date'] = $data['start_date'];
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
        $before = AccountsConfig::get();
        $after = AccountsConfig::put($clean);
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
            ['key' => 'till_suspense', 'label' => 'Till payments to sort out (set the account in Accounts settings, then move them with a journal voucher)', 'books' => $bal('till_suspense'), 'records' => 0],
        ];
        $rows = array_map(fn ($r) => [...$r, 'difference' => $r['books'] - $r['records']], $rows);
        $debit = $totals->sum('debit');

        return ['rows' => $rows, 'balanced' => $debit === $totals->sum('credit'), 'start_date' => AccountsConfig::startDate()];
    }
}
