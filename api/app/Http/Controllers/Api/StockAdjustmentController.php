<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Models\Batch;
use App\Models\Branch;
use App\Models\Setting;
use App\Models\StockAdjustment;
use App\Models\StockMovement;
use App\Services\Bookkeeper;
use App\Services\StockService;
use App\Support\Activity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Manual stock changes and expiry write-offs in the active branch 🏬. Quantities in base units. */
class StockAdjustmentController extends Controller
{
    public function __construct(private readonly StockService $stock) {}

    /** Newest first. `?reason&from&to`. */
    public function index(Request $request)
    {
        $request->validate([
            'reason' => ['nullable', Rule::in(StockAdjustment::REASONS)],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);
        $canCost = $request->user()->can('stock:view-cost');

        return StockAdjustment::with(['user:id,name', 'movements.product:id,code,name,strength', 'movements.batch:id,batch_no,expiry_date'])
            ->where('branch_id', $this->branch($request)->id)
            ->when($request->filled('reason'), fn ($q) => $q->where('reason', $request->reason))
            ->when($request->filled('from'), fn ($q) => $q->where('created_at', '>=', $request->from))
            ->when($request->filled('to'), fn ($q) => $q->where('created_at', '<', date('Y-m-d', strtotime($request->to.' +1 day'))))
            ->orderByDesc('id')
            ->paginate($request->integer('per_page', 25))
            ->through(fn (StockAdjustment $a) => $this->row($a, $canCost));
    }

    /**
     * `{ reason: damaged|lost|found|correction|other, note?, items: [
     *     { batch_id, qty }                                    // existing batch; qty signed (− removes)
     *   | { product_id, qty > 0, batch_no?, expiry_date?, unit_cost }  // stock found with no batch yet (cost per base unit, paisa)
     * ] }` → 201
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['required', Rule::in(array_diff(StockAdjustment::REASONS, ['expired']))],
            'note' => ['nullable', 'string', 'max:500'],
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.batch_id' => ['required_without:items.*.product_id', 'nullable', 'integer'],
            'items.*.product_id' => ['required_without:items.*.batch_id', 'nullable', 'integer', 'exists:products,id'],
            'items.*.qty' => ['required', 'integer', 'not_in:0', 'min:-10000000', 'max:10000000'],
            'items.*.batch_no' => ['nullable', 'string', 'max:50'],
            'items.*.expiry_date' => ['nullable', 'date_format:Y-m-d'],
            'items.*.unit_cost' => ['nullable', 'numeric', 'min:0'],
        ]);
        if (in_array($data['reason'], ['damaged', 'lost'], true) && collect($data['items'])->contains(fn ($i) => $i['qty'] > 0)) {
            throw new BusinessRuleException('Damaged or lost stock can only be taken out (negative quantities).');
        }
        $branch = $this->branch($request);

        $adjustment = DB::transaction(function () use ($data, $branch) {
            $adjustment = StockAdjustment::create([
                'branch_id' => $branch->id, 'reason' => $data['reason'], 'note' => $data['note'] ?? null,
                'value' => 0, 'user_id' => auth()->id(),
            ]);
            $batches = $this->stock->lockBatches($branch, collect($data['items'])->pluck('batch_id')->filter()->all());
            $value = 0;
            foreach ($data['items'] as $item) {
                if (! empty($item['batch_id'])) {
                    $batch = $batches[$item['batch_id']];
                    if ($item['qty'] > 0 && $batch->isExpired()) {
                        throw new BusinessRuleException('Stock can\'t be added to an expired batch.');
                    }
                    $movement = $item['qty'] > 0
                        ? $this->stock->add($batch, $item['qty'], 'adjustment', $adjustment, $data['note'] ?? null)
                        : $this->stock->remove($batch, -$item['qty'], 'adjustment', $adjustment, $data['note'] ?? null);
                } else {
                    if ($item['qty'] < 0) {
                        throw new BusinessRuleException('Pick the batch to take stock out of.');
                    }
                    if (! empty($item['expiry_date']) && $item['expiry_date'] < today()->toDateString()) {
                        throw new BusinessRuleException('That expiry date has passed.');
                    }
                    $movement = $this->stock->receive($branch, $item['product_id'], [
                        'batch_no' => $item['batch_no'] ?? '', 'expiry_date' => $item['expiry_date'] ?? null,
                        'unit_cost' => $item['unit_cost'] ?? 0,
                    ], $item['qty'], 'adjustment', $adjustment, $data['note'] ?? null);
                }
                $value += (int) round($movement->qty * (float) $movement->unit_cost);
            }
            $adjustment->update(['value' => $value]);
            app(Bookkeeper::class)->stockAdjustment($adjustment);
            Activity::log('stock.adjusted', "Stock adjustment #{$adjustment->id} ({$adjustment->reason}), ".count($data['items']).' line(s)', $adjustment);

            return $adjustment;
        });

        return response()->json($this->row($adjustment->load(['user', 'movements.product', 'movements.batch']), $request->user()->can('stock:view-cost')), 201);
    }

    /**
     * Writes off whole batches that have expired or expire within the largest near-expiry
     * window: `{ batch_ids: [], note? }` → 201, the adjustment (reason `expired`, movements `expiry`).
     */
    public function writeOff(Request $request): JsonResponse
    {
        $data = $request->validate([
            'batch_ids' => ['required', 'array', 'min:1', 'max:500'],
            'batch_ids.*' => ['integer', 'distinct'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        $branch = $this->branch($request);
        $windows = array_map('intval', Setting::get('general')['near_expiry_days'] ?? [90]);
        $limit = today()->addDays(max($windows ?: [90]))->toDateString();

        $adjustment = DB::transaction(function () use ($data, $branch, $limit) {
            $batches = $this->stock->lockBatches($branch, $data['batch_ids']);
            foreach ($batches as $b) {
                if (! $b->expiry_date || $b->expiry_date->toDateString() > $limit) {
                    throw new BusinessRuleException("Batch {$b->batch_no} of {$b->product->displayName()} isn't near expiry — use a stock adjustment instead.");
                }
                if ($b->qty_on_hand === 0) {
                    throw new BusinessRuleException("Batch {$b->batch_no} of {$b->product->displayName()} is already empty.");
                }
            }
            $adjustment = StockAdjustment::create([
                'branch_id' => $branch->id, 'reason' => 'expired', 'note' => $data['note'] ?? null, 'value' => 0, 'user_id' => auth()->id(),
            ]);
            $value = 0;
            foreach ($batches as $b) {
                $value += (int) round(-$b->qty_on_hand * (float) $b->unit_cost);
                $this->stock->remove($b, $b->qty_on_hand, 'expiry', $adjustment, $data['note'] ?? null);
            }
            $adjustment->update(['value' => $value]);
            app(Bookkeeper::class)->stockAdjustment($adjustment);
            Activity::log('stock.written-off', 'Wrote off '.$batches->count().' expired batch(es), Rs '.number_format(-$value / 100, 2), $adjustment);

            return $adjustment;
        });

        return response()->json($this->row($adjustment->load(['user', 'movements.product', 'movements.batch']), $request->user()->can('stock:view-cost')), 201);
    }

    private function row(StockAdjustment $a, bool $canCost): array
    {
        return [
            'id' => $a->id,
            'reason' => $a->reason,
            'note' => $a->note,
            'value' => $canCost ? $a->value : null,
            'user' => $a->user?->name,
            'created_at' => $a->created_at,
            'lines' => $a->movements->map(fn (StockMovement $m) => [
                'product' => ['id' => $m->product->id, 'code' => $m->product->code, 'name' => $m->product->displayName()],
                'batch' => ['id' => $m->batch->id, 'batch_no' => $m->batch->batch_no, 'expiry_date' => $m->batch->expiry_date?->toDateString()],
                'qty' => $m->qty,
                'value' => $canCost ? (int) round($m->qty * (float) $m->unit_cost) : null,
            ])->values(),
        ];
    }

    private function branch(Request $request): Branch
    {
        return $request->attributes->get('branch');
    }
}
