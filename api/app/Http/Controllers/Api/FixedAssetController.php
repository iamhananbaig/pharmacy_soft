<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\AssetCategory;
use App\Models\Branch;
use App\Models\DepreciationRun;
use App\Models\FixedAsset;
use App\Services\FixedAssets;
use App\Support\AccountsAccess;
use App\Support\Activity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The fixed asset register, its categories, monthly depreciation and disposals (accounts). */
class FixedAssetController extends Controller
{
    public function __construct(private readonly FixedAssets $assets) {}

    /**
     * `?branch_id&category_id&status=in_use|disposed|all&search` → `{ rows: [{ id, tag, description, serial_no, location, branch, category,
     * acquired_on, cost, depreciated, book_value, grn, supplier, disposed_on, disposal_amount, disposal_reason }], totals: { cost, depreciated, book_value } }`
     */
    public function index(Request $request): array
    {
        $request->validate(['category_id' => ['nullable', 'integer'], 'status' => ['nullable', 'in:in_use,disposed,all'], 'search' => ['nullable', 'string', 'max:80']]);
        $ids = AccountsAccess::branchIds($request);
        $status = $request->input('status', 'in_use');
        $rows = FixedAsset::with(['category:id,name', 'grn:id,number', 'supplier:id,name'])->whereNull('voided_at')
            ->when($ids !== null, fn ($q) => $q->whereIn('branch_id', $ids))
            ->when($request->filled('category_id'), fn ($q) => $q->where('asset_category_id', $request->integer('category_id')))
            ->when($status === 'in_use', fn ($q) => $q->whereNull('disposed_on'))
            ->when($status === 'disposed', fn ($q) => $q->whereNotNull('disposed_on'))
            ->when($request->filled('search'), fn ($q) => $q->where(fn ($w) => $w->where('tag', 'like', "%{$request->search}%")
                ->orWhere('description', 'like', "%{$request->search}%")->orWhere('serial_no', 'like', "%{$request->search}%")->orWhere('location', 'like', "%{$request->search}%")))
            ->orderBy('tag')->limit(2000)->get();
        $done = $this->assets->depreciated($rows);
        $branches = Branch::pluck('code', 'id');
        $out = $rows->map(fn (FixedAsset $a) => [
            'id' => $a->id, 'tag' => $a->tag, 'description' => $a->description, 'serial_no' => $a->serial_no, 'location' => $a->location,
            'branch' => $branches[$a->branch_id] ?? null, 'category' => ['id' => $a->asset_category_id, 'name' => $a->category?->name],
            'acquired_on' => $a->acquired_on->toDateString(), 'cost' => $a->cost, 'depreciated' => $done[$a->id], 'book_value' => $a->cost - $done[$a->id],
            'grn' => $a->grn ? ['id' => $a->grn->id, 'number' => $a->grn->number] : null, 'supplier' => $a->supplier?->name,
            'disposed_on' => $a->disposed_on?->toDateString(), 'disposal_amount' => $a->disposal_amount, 'disposal_reason' => $a->disposal_reason, 'notes' => $a->notes,
        ]);

        return ['rows' => $out->values()->all(), 'totals' => ['cost' => (int) $out->sum('cost'), 'depreciated' => (int) $out->sum('depreciated'), 'book_value' => (int) $out->sum('book_value')]];
    }

    /** `{ branch_id, asset_category_id, description, acquired_on, cost, opening_depreciation?, serial_no?, location?, notes? }` — owned before the books → 201 */
    public function storeExisting(Request $request): JsonResponse
    {
        $data = $request->validate([
            'branch_id' => ['required', 'integer'],
            'asset_category_id' => ['required', 'integer', 'exists:asset_categories,id'],
            'description' => ['required', 'string', 'min:2', 'max:200'],
            'acquired_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'cost' => ['required', 'integer', 'min:1'],
            'opening_depreciation' => ['nullable', 'integer', 'min:0'],
            'serial_no' => ['nullable', 'string', 'max:100'],
            'location' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);
        AccountsAccess::branch($request, (int) $data['branch_id']);
        $a = $this->assets->addExisting($data);

        return response()->json(['id' => $a->id, 'tag' => $a->tag], 201);
    }

    public function update(Request $request, FixedAsset $asset): array
    {
        AccountsAccess::branch($request, $asset->branch_id);
        $data = $request->validate(['description' => ['sometimes', 'string', 'min:2', 'max:200'], 'serial_no' => ['sometimes', 'nullable', 'string', 'max:100'],
            'location' => ['sometimes', 'nullable', 'string', 'max:100'], 'notes' => ['sometimes', 'nullable', 'string', 'max:500']]);
        $before = $asset->only(array_keys($data));
        $asset->update($data);
        if ($changes = Activity::diff($before, $asset->only(array_keys($data)))) {
            Activity::log('asset.updated', "Updated {$asset->tag}", $asset, $changes);
        }

        return ['id' => $asset->id];
    }

    /** `{ disposed_on, amount, account_id?, reason }` */
    public function dispose(Request $request, FixedAsset $asset): array
    {
        AccountsAccess::branch($request, $asset->branch_id);
        $data = $request->validate([
            'disposed_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'amount' => ['required', 'integer', 'min:0'],
            'account_id' => ['nullable', 'integer'],
            'reason' => ['required', 'string', 'min:3', 'max:255'],
        ]);
        $a = $this->assets->dispose($asset, $data);

        return ['id' => $a->id, 'disposed_on' => $a->disposed_on->toDateString()];
    }

    // ── Categories ─────────────────────────────────────────────────────────────────────

    public function categories(): array
    {
        return AssetCategory::with(['assetAccount', 'accumulatedAccount', 'expenseAccount'])->orderBy('name')->get()->map(fn (AssetCategory $c) => [
            'id' => $c->id, 'name' => $c->name, 'rate' => $c->rate, 'from_next_month' => $c->from_next_month, 'is_active' => $c->is_active,
            'asset_account' => ['id' => $c->asset_account_id, 'label' => $c->assetAccount?->label()],
            'accumulated_account' => ['id' => $c->accumulated_account_id, 'label' => $c->accumulatedAccount?->label()],
            'expense_account' => ['id' => $c->expense_account_id, 'label' => $c->expenseAccount?->label()],
        ])->all();
    }

    /** `{ name, rate, from_next_month?, is_active?, asset_account_id, accumulated_account_id, expense_account_id }` (`accounts:manage`) */
    public function saveCategory(Request $request, ?AssetCategory $category = null): JsonResponse
    {
        $req = $category ? 'sometimes' : 'required';
        $data = $request->validate([
            'name' => [$req, 'string', 'min:2', 'max:80', 'unique:asset_categories,name'.($category ? ",{$category->id}" : '')],
            'rate' => [$req, 'numeric', 'min:0', 'max:100'],
            'from_next_month' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'asset_account_id' => [$req, 'integer'],
            'accumulated_account_id' => [$req, 'integer'],
            'expense_account_id' => [$req, 'integer'],
        ]);
        foreach (['asset_account_id' => 'asset', 'accumulated_account_id' => 'asset', 'expense_account_id' => 'expense'] as $key => $type) {
            if (isset($data[$key])) {
                $a = Account::find($data[$key]);
                if (! $a || $a->type !== $type || $a->is_group || ! $a->is_active) {
                    throw new BusinessRuleException('Pick active '.($type === 'asset' ? 'asset' : 'expense').' accounts (not groups) for the category.');
                }
            }
        }
        $category = $category ? tap($category)->update($data) : AssetCategory::create($data);
        Activity::log('asset.category', "Saved asset category {$category->name} ({$category->rate}%/year)", $category);

        return response()->json(['id' => $category->id], $request->isMethod('post') ? 201 : 200);
    }

    public function updateCategory(Request $request, AssetCategory $category): JsonResponse
    {
        return $this->saveCategory($request, $category);
    }

    // ── Depreciation ───────────────────────────────────────────────────────────────────

    /** `{ next_month (or null: any), runs: [{ id, month, total, created_at }] }` */
    public function runs(): array
    {
        return ['next_month' => $this->assets->nextMonth(),
            'runs' => DepreciationRun::orderByDesc('month')->limit(60)->get(['id', 'month', 'total', 'created_at'])->all()];
    }

    /** `?month=Y-m` → `{ month, lines: [{ tag, description, category, branch, cost, amount }], by_category: [{ category, amount }], total }` */
    public function preview(Request $request): array
    {
        $month = $request->validate(['month' => ['required', 'date_format:Y-m']])['month'].'-01';
        $p = $this->assets->preview($month);
        $branches = Branch::pluck('code', 'id');

        return [
            'month' => $p['month'],
            'lines' => array_map(fn ($l) => ['tag' => $l['asset']->tag, 'description' => $l['asset']->description, 'category' => $l['asset']->category->name,
                'branch' => $branches[$l['asset']->branch_id] ?? null, 'cost' => $l['asset']->cost, 'amount' => $l['amount']], $p['lines']),
            'by_category' => collect($p['lines'])->groupBy(fn ($l) => $l['asset']->category->name)->map(fn ($g, $name) => ['category' => $name, 'amount' => (int) $g->sum('amount')])->values()->all(),
            'total' => $p['total'],
        ];
    }

    public function run(Request $request): JsonResponse
    {
        $month = $request->validate(['month' => ['required', 'date_format:Y-m']])['month'].'-01';
        $run = $this->assets->run($month);

        return response()->json(['id' => $run->id, 'month' => $run->month->toDateString(), 'total' => $run->total], 201);
    }

    public function undoLast(): array
    {
        $this->assets->undoLast();

        return ['undone' => true];
    }
}
