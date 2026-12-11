<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Models\Deal;
use App\Models\ProductUnit;
use App\Models\SaleDeal;
use App\Support\Activity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Deals (global; `branch_ids` limits where they run). The till applies running deals by itself
 * (DealService); a deal used on a sale can't be deleted — switch it off instead.
 */
class DealController extends Controller
{
    /** `?status=running|upcoming|ended|off&branch_id` → every deal with its items, newest first. */
    public function index(Request $request): array
    {
        $request->validate(['status' => ['nullable', Rule::in(['running', 'upcoming', 'ended', 'off'])], 'branch_id' => ['nullable', 'integer']]);
        $used = SaleDeal::selectRaw('deal_id, COUNT(*) as sales, SUM(discount) as given')->groupBy('deal_id')->get()->keyBy('deal_id');

        return Deal::with('items.product:id,code,name,strength', 'items.unit:id,name,multiplier')->orderByDesc('id')->get()
            ->map(fn (Deal $d) => $this->row($d, $used[$d->id] ?? null))
            ->when($request->filled('status'), fn ($c) => $c->where('status', $request->status))
            ->when($request->filled('branch_id'), fn ($c) => $c->filter(fn ($d) => $d['branch_ids'] === null || in_array((int) $request->branch_id, $d['branch_ids'], true)))
            ->values()->all();
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);
        $deal = DB::transaction(function () use ($data, $request) {
            $deal = Deal::create([...collect($data)->except('items')->all(), 'created_by' => $request->user()->id]);
            $this->saveItems($deal, $data['items'] ?? []);

            return $deal;
        });
        Activity::log('deal.created', "Added deal “{$deal->name}” ({$deal->describe()})", $deal);

        return response()->json($this->row($deal->load('items.product', 'items.unit')), 201);
    }

    public function update(Request $request, Deal $deal): array
    {
        $data = $this->validated($request, $deal);
        $before = $deal->only(['name', 'is_active', 'auto_apply', 'starts_on', 'ends_on', 'percent', 'amount', 'min_total', 'buy_qty', 'get_qty']);
        DB::transaction(function () use ($deal, $data) {
            $deal->update(collect($data)->except('items')->all());
            if (array_key_exists('items', $data)) {
                $deal->items()->delete();
                $this->saveItems($deal, $data['items']);
            }
        });
        if ($changes = Activity::diff($before, $deal->only(array_keys($before)))) {
            Activity::log('deal.updated', "Updated deal “{$deal->name}”", $deal, $changes);
        }

        return $this->row($deal->load('items.product', 'items.unit'));
    }

    /** Deletes a deal never used on a sale (otherwise: switch it off). */
    public function destroy(Deal $deal): JsonResponse
    {
        if (SaleDeal::where('deal_id', $deal->id)->exists()) {
            throw new BusinessRuleException('This deal is on past sales — switch it off instead.');
        }
        $deal->delete();
        Activity::log('deal.deleted', "Deleted deal “{$deal->name}”");

        return response()->json(null, 204);
    }

    private function validated(Request $request, ?Deal $deal = null): array
    {
        $type = $request->input('type', $deal?->type);
        $data = $request->validate([
            'name' => [$deal ? 'sometimes' : 'required', 'string', 'min:2', 'max:100'],
            'type' => [$deal ? 'prohibited' : 'required', Rule::in(Deal::TYPES)],
            'is_active' => ['sometimes', 'boolean'],
            'auto_apply' => ['sometimes', 'boolean'],
            'starts_on' => ['sometimes', 'nullable', 'date'],
            'ends_on' => ['sometimes', 'nullable', 'date', 'after_or_equal:starts_on'],
            'branch_ids' => ['sometimes', 'nullable', 'array'],
            'branch_ids.*' => ['integer', 'exists:branches,id'],
            'buy_qty' => [Rule::requiredIf(! $deal && $type === 'buy_get'), 'nullable', 'integer', 'min:1', 'max:1000'],
            'get_qty' => [Rule::requiredIf(! $deal && $type === 'buy_get'), 'nullable', 'integer', 'min:1', 'max:1000'],
            'percent' => ['sometimes', 'nullable', 'numeric', 'gt:0', 'max:100'],
            'amount' => [Rule::requiredIf(! $deal && $type === 'bundle'), 'nullable', 'integer', 'min:1'],
            'min_total' => [Rule::requiredIf(! $deal && $type === 'bill_off'), 'nullable', 'integer', 'min:0'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:255'],
            'items' => [Rule::requiredIf(! $deal && $type !== 'bill_off'), 'array', 'max:100'],
            'items.*.product_unit_id' => ['required', 'integer', 'exists:product_units,id'],
            'items.*.quantity' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'items.*.role' => ['nullable', Rule::in(['buy', 'get'])],
        ]);
        if (array_key_exists('branch_ids', $data) && $data['branch_ids'] === []) {
            $data['branch_ids'] = null;
        }
        $merged = [...($deal?->only(['percent', 'amount', 'items']) ?? []), ...$data];
        if (in_array($type, ['product_off', 'bill_off'], true) && empty($merged['percent']) === empty($merged['amount'])) {
            throw new BusinessRuleException('Give either a % or an amount off.');
        }
        if ($type === 'buy_get' && isset($data['items']) && ! collect($data['items'])->contains(fn ($i) => ($i['role'] ?? 'buy') === 'buy')) {
            throw new BusinessRuleException('Choose the products to buy.');
        }
        if ($type === 'bundle' && isset($data['items']) && collect($data['items'])->sum(fn ($i) => $i['quantity'] ?? 1) < 2) {
            throw new BusinessRuleException('A bundle needs at least two items.');
        }
        if ($type === 'bill_off') {
            $data['items'] = [];
        }
        // Only the fields this type uses.
        $unused = ['buy_get' => ['percent', 'amount', 'min_total'], 'product_off' => ['buy_qty', 'get_qty', 'min_total'], 'bundle' => ['buy_qty', 'get_qty', 'percent', 'min_total'], 'bill_off' => ['buy_qty', 'get_qty']][$type] ?? [];
        foreach ($unused as $f) {
            if (array_key_exists($f, $data) || ! $deal) {
                $data[$f] = null;
            }
        }

        return $data;
    }

    private function saveItems(Deal $deal, array $items): void
    {
        $units = ProductUnit::whereIn('id', array_column($items, 'product_unit_id'))->get()->keyBy('id');
        foreach ($items as $i) {
            $unit = $units[$i['product_unit_id']];
            $deal->items()->create([
                'product_id' => $unit->product_id,
                'product_unit_id' => $unit->id,
                'quantity' => $i['quantity'] ?? 1,
                'role' => $deal->type === 'buy_get' ? ($i['role'] ?? 'buy') : 'buy',
            ]);
        }
    }

    private function row(Deal $d, $used = null): array
    {
        $today = today()->toDateString();
        $status = match (true) {
            ! $d->is_active => 'off',
            $d->starts_on && $d->starts_on->toDateString() > $today => 'upcoming',
            $d->ends_on && $d->ends_on->toDateString() < $today => 'ended',
            default => 'running',
        };

        return [
            'id' => $d->id,
            'name' => $d->name,
            'type' => $d->type,
            'summary' => $d->describe(),
            'status' => $status,
            'is_active' => $d->is_active,
            'auto_apply' => $d->auto_apply,
            'starts_on' => $d->starts_on?->toDateString(),
            'ends_on' => $d->ends_on?->toDateString(),
            'branch_ids' => $d->branch_ids,
            'buy_qty' => $d->buy_qty,
            'get_qty' => $d->get_qty,
            'percent' => $d->percent,
            'amount' => $d->amount,
            'min_total' => $d->min_total,
            'notes' => $d->notes,
            'items' => $d->items->map(fn ($i) => [
                'product_unit_id' => $i->product_unit_id,
                'product_id' => $i->product_id,
                'name' => $i->product?->displayName(),
                'code' => $i->product?->code,
                'unit' => $i->unit?->name,
                'multiplier' => $i->unit?->multiplier,
                'quantity' => $i->quantity,
                'role' => $i->role,
            ])->values(),
            'sales' => (int) ($used->sales ?? 0),
            'given' => (int) ($used->given ?? 0),
        ];
    }
}
