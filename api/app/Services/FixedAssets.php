<?php

namespace App\Services;

use App\Exceptions\BusinessRuleException;
use App\Models\Account;
use App\Models\AssetCategory;
use App\Models\Branch;
use App\Models\DepreciationLine;
use App\Models\DepreciationRun;
use App\Models\FixedAsset;
use App\Models\Grn;
use App\Models\GrnAssetItem;
use App\Models\JournalEntry;
use App\Support\AccountsConfig;
use App\Support\Activity;
use App\Support\ChartOfAccounts;
use App\Support\PaymentAccounts;
use App\Support\Sequence;
use App\Support\SupplierLedger;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Fixed assets: lines of a fixed-asset GRN become register entries (one per unit) when it is posted
 * (Dr each category's cost account / Cr Accounts payable, through Bookkeeper::grn); monthly straight-line
 * depreciation (Dr Depreciation / Cr the category's accumulated depreciation, one voucher per branch);
 * disposal with the gain or loss.
 */
class FixedAssets
{
    public function __construct(private readonly JournalService $journal) {}

    // ── Asset GRN lines (draft) ────────────────────────────────────────────────────────

    public function saveItem(Grn $grn, array $data, ?GrnAssetItem $item = null): GrnAssetItem
    {
        if ($grn->kind !== 'asset' || $grn->status !== 'draft') {
            throw new BusinessRuleException('Only a draft fixed-asset GRN takes asset lines.');
        }
        if (isset($data['asset_category_id']) && ! AssetCategory::whereKey($data['asset_category_id'])->where('is_active', true)->exists()) {
            throw new BusinessRuleException('Pick an active asset category.');
        }

        return $item ? tap($item)->update($data) : $grn->assetItems()->create($data);
    }

    /** Posting a fixed-asset GRN: no stock; one register entry per unit; owed to the supplier. */
    public function postGrn(Grn $grn, Branch $branch): Grn
    {
        $grn->load(['assetItems.category', 'supplier']);
        if ($grn->assetItems->isEmpty()) {
            throw new BusinessRuleException('Add the assets received first.');
        }
        $total = (int) $grn->assetItems->sum(fn (GrnAssetItem $i) => $i->quantity * $i->unit_cost);
        if ($total <= 0) {
            throw new BusinessRuleException('The assets need their cost.');
        }
        $date = ($grn->invoice_date ?? today())->toDateString();
        $count = 0;
        foreach ($grn->assetItems as $item) {
            for ($n = 0; $n < $item->quantity; $n++) {
                $this->register([
                    'branch_id' => $branch->id, 'asset_category_id' => $item->asset_category_id, 'description' => $item->description,
                    'serial_no' => $item->quantity === 1 ? $item->serial_no : null, 'location' => $item->location, 'grn_id' => $grn->id,
                    'supplier_id' => $grn->supplier_id, 'acquired_on' => $date, 'cost' => $item->unit_cost,
                ], $item->category);
                $count++;
            }
        }
        $grn->update(['status' => 'posted', 'total' => $total, 'discount' => 0, 'other_charges' => 0, 'posted_by' => auth()->id(), 'posted_at' => now()]);
        SupplierLedger::post($branch, $grn->supplier_id, 'grn', $total, "{$grn->number} (fixed assets)", $grn, $date);
        app(Bookkeeper::class)->grn($grn);
        Activity::log('grn.posted', "Received {$grn->number} from {$grn->supplier->name}: {$count} fixed asset(s), Rs ".number_format($total / 100, 2), $grn);

        return $grn;
    }

    /** Reversing a fixed-asset GRN: its assets leave the register (only while none was depreciated or disposed of). */
    public function reverseGrn(Grn $grn, Branch $branch, string $reason): Grn
    {
        $assets = FixedAsset::where('grn_id', $grn->id)->whereNull('voided_at')->lockForUpdate()->get();
        if ($assets->whereNotNull('disposed_on')->isNotEmpty() || DepreciationLine::whereIn('fixed_asset_id', $assets->pluck('id'))->exists()) {
            throw new BusinessRuleException('Its assets have been depreciated or disposed of — it can no longer be reversed.');
        }
        FixedAsset::whereIn('id', $assets->pluck('id'))->update(['voided_at' => now()]);
        $grn->update(['status' => 'reversed', 'reversed_by' => auth()->id(), 'reversed_at' => now()]);
        SupplierLedger::post($branch, $grn->supplier_id, 'grn-reversal', -$grn->total, "{$grn->number} reversed: {$reason}", $grn);
        app(Bookkeeper::class)->grnReversal($grn);
        Activity::log('grn.reversed', "Reversed {$grn->number}: {$reason}", $grn);

        return $grn;
    }

    /** Voucher lines of a fixed-asset GRN: each category's cost account. */
    public static function grnLines(Grn $grn): array
    {
        $grn->loadMissing('assetItems.category.assetAccount');

        return [
            ...$grn->assetItems->map(fn (GrnAssetItem $i) => [$i->category->assetAccount, $i->quantity * $i->unit_cost, 0])->all(),
            [ChartOfAccounts::system('payables'), 0, $grn->total],
        ];
    }

    // ── Register ───────────────────────────────────────────────────────────────────────

    private function register(array $data, AssetCategory $category): FixedAsset
    {
        $from = Carbon::parse($data['acquired_on'])->startOfMonth();

        return FixedAsset::create([
            ...$data,
            'tag' => 'FA-'.str_pad((string) Sequence::next('fixed-asset'), 5, '0', STR_PAD_LEFT),
            'depreciate_from' => ($category->from_next_month ? $from->addMonth() : $from)->toDateString(),
            'created_by' => auth()->id(),
        ]);
    }

    /**
     * An asset owned before the books (or bought outside a GRN and already in the opening entry):
     * `{ branch_id, asset_category_id, description, acquired_on, cost, opening_depreciation?, serial_no?, location?, notes? }`.
     * No voucher — its cost and depreciation so far belong in the opening entry.
     */
    public function addExisting(array $data): FixedAsset
    {
        $category = AssetCategory::findOrFail($data['asset_category_id']);
        if (($data['opening_depreciation'] ?? 0) > $data['cost']) {
            throw new BusinessRuleException('Depreciation so far can’t be more than the cost.');
        }
        $asset = $this->register($data, $category);
        // Months already depreciated before the app: depreciation runs start after the books start.
        $start = AccountsConfig::startDate();
        if ($start && $asset->depreciate_from->toDateString() < $start) {
            $asset->update(['depreciate_from' => Carbon::parse($start)->startOfMonth()->toDateString()]);
        }
        Activity::log('asset.added', "Added existing asset {$asset->tag} {$asset->description} (Rs ".number_format($asset->cost / 100, 2).')', $asset);

        return $asset;
    }

    /** Depreciation so far of each asset (opening + monthly): `[asset id => paisa]`. */
    public function depreciated(Collection $assets): array
    {
        $lines = DepreciationLine::whereIn('fixed_asset_id', $assets->pluck('id'))->groupBy('fixed_asset_id')
            ->selectRaw('fixed_asset_id, SUM(amount) as total')->pluck('total', 'fixed_asset_id');

        return $assets->mapWithKeys(fn (FixedAsset $a) => [$a->id => $a->opening_depreciation + (int) ($lines[$a->id] ?? 0)])->all();
    }

    // ── Depreciation ───────────────────────────────────────────────────────────────────

    /** The month the next run must be (first day), or null when any month may start it. */
    public function nextMonth(): ?string
    {
        $last = DepreciationRun::max('month');

        return $last ? Carbon::parse($last)->addMonth()->startOfMonth()->toDateString() : null;
    }

    /**
     * What a month's run would post: `{ month, lines: [{ asset, amount }], by_branch: [{ branch_id, by_category: [{ category, amount }] }], total }`.
     */
    public function preview(string $month): array
    {
        $month = Carbon::parse($month)->startOfMonth();
        $end = $month->copy()->endOfMonth()->toDateString();
        $assets = FixedAsset::with('category')->whereNull('voided_at')
            ->where('depreciate_from', '<=', $month->toDateString())
            ->where(fn ($q) => $q->whereNull('disposed_on')->orWhere('disposed_on', '>', $end))->orderBy('id')->get();
        $done = $this->depreciated($assets);
        $lines = [];
        foreach ($assets as $a) {
            $left = $a->cost - $done[$a->id];
            $charge = min($left, (int) round($a->cost * $a->category->rate / 100 / 12));
            if ($charge > 0) {
                $lines[] = ['asset' => $a, 'amount' => $charge];
            }
        }

        return ['month' => $month->toDateString(), 'lines' => $lines, 'total' => array_sum(array_column($lines, 'amount'))];
    }

    public function run(string $month): DepreciationRun
    {
        $month = Carbon::parse($month)->startOfMonth()->toDateString();
        if ($month > today()->startOfMonth()->toDateString()) {
            throw new BusinessRuleException('A future month can’t be depreciated.');
        }
        if (($next = $this->nextMonth()) && $month !== $next) {
            throw new BusinessRuleException('Depreciation runs month after month: the next one is '.date('F Y', strtotime($next)).'.');
        }
        $end = Carbon::parse($month)->endOfMonth()->toDateString();
        if (! JournalService::books($end)) {
            throw new BusinessRuleException('That month is before the books start.');
        }

        return DB::transaction(function () use ($month, $end) {
            $p = $this->preview($month);
            $run = DepreciationRun::create(['month' => $month, 'total' => $p['total'], 'created_by' => auth()->id()]);
            foreach ($p['lines'] as $l) {
                $run->lines()->create(['fixed_asset_id' => $l['asset']->id, 'amount' => $l['amount']]);
            }
            // One voucher per branch: per category, Depreciation against its accumulated depreciation.
            foreach (collect($p['lines'])->groupBy(fn ($l) => $l['asset']->branch_id) as $branchId => $lines) {
                $rows = [];
                foreach ($lines->groupBy(fn ($l) => $l['asset']->asset_category_id) as $group) {
                    $cat = $group->first()['asset']->category;
                    $amount = (int) $group->sum('amount');
                    $rows[] = ['account' => Account::findOrFail($cat->expense_account_id), 'debit' => $amount, 'credit' => 0, 'memo' => $cat->name];
                    $rows[] = ['account' => Account::findOrFail($cat->accumulated_account_id), 'debit' => 0, 'credit' => $amount, 'memo' => $cat->name];
                }
                $this->journal->post(['branch' => Branch::findOrFail($branchId), 'date' => $end, 'type' => 'depreciation',
                    'memo' => 'Depreciation '.date('F Y', strtotime($month)), 'source' => $run], $rows);
            }
            Activity::log('asset.depreciation', 'Depreciation for '.date('F Y', strtotime($month)).': Rs '.number_format($p['total'] / 100, 2), $run);

            return $run;
        });
    }

    /** Takes back the latest run (its vouchers are reversed). */
    public function undoLast(): void
    {
        DB::transaction(function () {
            $run = DepreciationRun::orderByDesc('month')->lockForUpdate()->first() ?? throw new BusinessRuleException('No depreciation has been run.');
            $locked = AccountsConfig::lockedThrough();
            if ($locked && $run->month->copy()->endOfMonth()->toDateString() <= $locked) {
                throw new BusinessRuleException('That month is closed.');
            }
            foreach (JournalEntry::where('source_type', 'DepreciationRun')->where('source_id', $run->id)->where('type', 'depreciation')->get() as $entry) {
                $this->journal->reverse($entry, max(today()->toDateString(), $entry->entry_date->toDateString()), 'Depreciation run undone', false);
            }
            Activity::log('asset.depreciation-undone', 'Undid depreciation for '.$run->month->format('F Y'), null);
            $run->delete();
        });
    }

    // ── Disposal ───────────────────────────────────────────────────────────────────────

    /** `{ disposed_on, amount (sale proceeds, 0 = scrapped), account_id? (where the money went), reason }` */
    public function dispose(FixedAsset $asset, array $data): FixedAsset
    {
        return DB::transaction(function () use ($asset, $data) {
            $asset = FixedAsset::with('category')->whereKey($asset->id)->lockForUpdate()->firstOrFail();
            if ($asset->disposed_on || $asset->voided_at) {
                throw new BusinessRuleException('This asset is no longer in the register.');
            }
            if ($data['disposed_on'] < $asset->acquired_on->toDateString()) {
                throw new BusinessRuleException('It can’t be disposed of before it was bought.');
            }
            $amount = (int) ($data['amount'] ?? 0);
            $branch = Branch::findOrFail($asset->branch_id);
            $money = null;
            if ($amount > 0) {
                $money = isset($data['account_id']) ? Account::find(PaymentAccounts::account($data['account_id'], 'bank', $data['disposed_on'], true)) : ChartOfAccounts::cashFor($branch);
            }
            $done = $this->depreciated(collect([$asset]))[$asset->id];
            $asset->update(['disposed_on' => $data['disposed_on'], 'disposal_amount' => $amount, 'disposal_account_id' => $money?->id, 'disposal_reason' => trim($data['reason'])]);

            if (JournalService::books($data['disposed_on'])) {
                $cat = $asset->category;
                $gain = $amount - ($asset->cost - $done); // + gain, − loss
                $lines = array_values(array_filter([
                    $done ? ['account' => Account::findOrFail($cat->accumulated_account_id), 'debit' => $done, 'credit' => 0] : null,
                    $amount ? ['account' => $money, 'debit' => $amount, 'credit' => 0] : null,
                    ['account' => Account::findOrFail($cat->asset_account_id), 'debit' => 0, 'credit' => $asset->cost],
                    $gain ? ['account' => ChartOfAccounts::system('asset_disposal'), 'debit' => max(-$gain, 0), 'credit' => max($gain, 0)] : null,
                ]));
                $this->journal->post(['branch' => $branch, 'date' => $data['disposed_on'], 'type' => 'asset-disposal',
                    'memo' => "{$asset->tag} {$asset->description} disposed of: {$asset->disposal_reason}", 'source' => $asset], $lines);
            }
            Activity::log('asset.disposed', "Disposed of {$asset->tag} {$asset->description}: Rs ".number_format($amount / 100, 2).", {$asset->disposal_reason}", $asset);

            return $asset;
        });
    }
}
