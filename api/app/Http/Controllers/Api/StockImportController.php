<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Product;
use App\Models\Setting;
use App\Models\StockImport;
use App\Models\StockImportRow;
use App\Services\StockImportService;
use App\Services\StockService;
use App\Support\Activity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Opening stock imports of the active branch 🏬 (`stock:opening-import`). */
class StockImportController extends Controller
{
    public function __construct(private readonly StockImportService $imports) {}

    /** `{ locked, imports: [{ id, name, status, rows, errors, warnings, base_qty, value, created_by, created_at, posted_at }] }` */
    public function index(Request $request): array
    {
        $branch = $this->branch($request);

        return [
            'locked' => $this->imports->isLocked($branch),
            'imports' => StockImport::with('creator:id,name')->where('branch_id', $branch->id)->orderByDesc('id')->get()
                ->map(fn (StockImport $i) => $this->summary($i, $request))->values(),
        ];
    }

    /** `{ name, rows: [...] }` (rows may be empty — then add them by scanning) → 201 with the import. */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:150'],
            'rows' => ['present', 'array', 'max:'.StockImportService::MAX_ROWS],
        ]);
        $import = $this->imports->create($this->branch($request), trim($data['name']), $data['rows']);

        return response()->json($this->summary($import, $request), 201);
    }

    /** The import's summary (`row_count`) with its rows, paginated (100) in `rows`. `?filter=all|errors|warnings`. */
    public function show(Request $request, StockImport $stockImport): array
    {
        $this->own($request, $stockImport);
        $request->validate(['filter' => ['nullable', Rule::in(['all', 'errors', 'warnings'])]]);
        $canCost = $request->user()->can('stock:view-cost');
        $filter = $request->input('filter', 'all');

        $summary = $this->summary($stockImport, $request);

        return [
            ...$summary,
            'row_count' => $summary['rows'],
            'rows' => $stockImport->rows()->with(['product:id,code,name,strength', 'unit:id,name,multiplier'])
                ->when($filter === 'errors', fn ($q) => $q->whereNotNull('errors'))
                ->when($filter === 'warnings', fn ($q) => $q->whereNotNull('warnings'))
                ->paginate(100)
                ->through(fn (StockImportRow $r) => [
                    'id' => $r->id,
                    'row_no' => $r->row_no,
                    'raw' => $r->raw ? array_diff_key($r->raw, ['_problems' => 1]) : null,
                    'product' => $r->product ? ['id' => $r->product->id, 'code' => $r->product->code, 'name' => $r->product->displayName()] : null,
                    'unit' => $r->unit ? ['id' => $r->unit->id, 'name' => $r->unit->name, 'multiplier' => $r->unit->multiplier] : null,
                    'batch_no' => $r->batch_no,
                    'expiry_date' => $r->expiry_date?->toDateString(),
                    'quantity' => $r->quantity,
                    'unit_cost' => $canCost ? $r->unit_cost : null,
                    'mrp' => $r->mrp,
                    'rack' => $r->rack,
                    'in_reserve' => $r->in_reserve,
                    'errors' => $r->errors ?? [],
                    'warnings' => $r->warnings ?? [],
                    // Several products matched the name: offer them to pick from.
                    'candidates' => ! $r->product_id && ! empty($r->raw['_problems']['candidates'])
                        ? Product::with(['units' => fn ($q) => $q->where('is_active', true)])->whereIn('id', $r->raw['_problems']['candidates'])->get()
                            ->map(fn (Product $p) => ['id' => $p->id, 'code' => $p->code, 'name' => $p->displayName(),
                                'packs' => $p->units->sortBy('multiplier')->map(fn ($u) => "{$u->name} ×{$u->multiplier}")->implode(' · ')])->values()
                        : [],
                ]),
        ];
    }

    /** Add a row (scanning / typing): same fields as a file row. → 201 */
    public function addRow(Request $request, StockImport $stockImport): JsonResponse
    {
        $this->own($request, $stockImport);
        $row = $this->imports->addRow($stockImport, $request->validate([
            'code' => ['nullable', 'string', 'max:120'],
            'product_id' => ['nullable', 'integer'],
            'product_unit_id' => ['nullable', 'integer'],
            'unit' => ['nullable', 'string', 'max:30'],
            'batch_no' => ['nullable', 'string', 'max:50'],
            'expiry' => ['nullable', 'string', 'max:30'],
            'quantity' => ['required'],
            'unit_cost' => ['nullable'],
            'mrp' => ['nullable'],
            'rack' => ['nullable', 'string', 'max:30'],
            'location' => ['nullable', 'string', 'max:30'],
        ]));

        return response()->json(['id' => $row->id, 'errors' => $row->errors ?? [], 'warnings' => $row->warnings ?? []], 201);
    }

    /** Fix a row: `{ product_id?, product_unit_id?, batch_no?, expiry_date? (Y-m-d), quantity?, unit_cost?, mrp?, rack? }` */
    public function updateRow(Request $request, StockImport $stockImport, StockImportRow $row): array
    {
        $this->own($request, $stockImport, $row);
        $data = $request->validate([
            'product_id' => ['sometimes', 'integer', 'exists:products,id'],
            'product_unit_id' => ['sometimes', 'integer'],
            'batch_no' => ['sometimes', 'nullable', 'string', 'max:50'],
            'expiry_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'quantity' => ['sometimes', 'integer', 'min:1', 'max:10000000'],
            'unit_cost' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'mrp' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'rack' => ['sometimes', 'nullable', 'string', 'max:30'],
            'in_reserve' => ['sometimes', 'boolean'],
        ]);
        if (array_key_exists('batch_no', $data)) {
            $data['batch_no'] = trim((string) $data['batch_no']);
        }
        $row = $this->imports->updateRow($row, $data);

        return ['id' => $row->id, 'errors' => $row->errors ?? [], 'warnings' => $row->warnings ?? []];
    }

    public function deleteRow(Request $request, StockImport $stockImport, StockImportRow $row)
    {
        $this->own($request, $stockImport, $row);
        $this->imports->deleteRow($row);

        return response()->noContent();
    }

    /** Throw away a draft (posted imports are history and stay). */
    public function destroy(Request $request, StockImport $stockImport)
    {
        $this->own($request, $stockImport);
        if ($stockImport->status !== 'draft') {
            throw new BusinessRuleException('Only drafts can be deleted. Reverse a posted import instead.');
        }
        $rows = $stockImport->rows()->count();
        Activity::log('stock.opening-draft-deleted', "Deleted opening-stock draft #{$stockImport->id} ({$rows} rows)", null, ['before' => ['id' => $stockImport->id, 'rows' => $rows]]);
        $stockImport->delete();

        return response()->noContent();
    }

    public function post(Request $request, StockImport $stockImport, StockService $stock): array
    {
        $this->own($request, $stockImport);

        return $this->summary($this->imports->post($stockImport, $this->branch($request), $stock), $request);
    }

    public function reverse(Request $request, StockImport $stockImport, StockService $stock): array
    {
        $this->own($request, $stockImport);

        return $this->summary($this->imports->reverse($stockImport, $this->branch($request), $stock), $request);
    }

    /** Close or reopen opening stock for this branch (`settings:edit` too): `{ locked: bool }` */
    public function lock(Request $request): array
    {
        $locked = $request->validate(['locked' => ['required', 'boolean']])['locked'];
        $branch = $this->branch($request);
        $ids = array_map('intval', Setting::get('inventory')['opening_locked_branch_ids'] ?? []);
        $ids = $locked ? array_values(array_unique([...$ids, $branch->id])) : array_values(array_diff($ids, [$branch->id]));
        Setting::updateOrCreate(['key' => 'inventory'], ['value' => [...Setting::get('inventory'), 'opening_locked_branch_ids' => $ids]]);
        Activity::log($locked ? 'stock.opening-locked' : 'stock.opening-unlocked', ($locked ? 'Locked' : 'Unlocked')." opening stock for {$branch->code}", $branch);

        return ['locked' => $locked];
    }

    private function summary(StockImport $i, Request $request): array
    {
        $totals = $this->imports->totals($i);

        return [
            'id' => $i->id,
            'name' => $i->name,
            'status' => $i->status,
            ...$totals,
            'value' => $request->user()->can('stock:view-cost') ? $totals['value'] : null,
            'created_by' => $i->creator?->name,
            'created_at' => $i->created_at,
            'posted_at' => $i->posted_at,
            'reversed_at' => $i->reversed_at,
        ];
    }

    /** Imports belong to a branch: only reachable from that branch. */
    private function own(Request $request, StockImport $import, ?StockImportRow $row = null): void
    {
        if ($import->branch_id !== $this->branch($request)->id || ($row && $row->stock_import_id !== $import->id)) {
            abort(404);
        }
    }

    private function branch(Request $request): Branch
    {
        return $request->attributes->get('branch');
    }
}
