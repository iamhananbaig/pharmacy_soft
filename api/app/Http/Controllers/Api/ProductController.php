<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\ProductResource;
use App\Models\PriceList;
use App\Models\PriceListItem;
use App\Models\Product;
use App\Models\ProductBarcode;
use App\Services\ProductService;
use App\Support\Barcode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

class ProductController extends Controller
{
    public function __construct(private readonly ProductService $products) {}

    /**
     * Paginated, by name. `?search` matches name, code, generic or an exact barcode;
     * `&generic_id&manufacturer_id&category_id&dosage_form&status=active|inactive|all`.
     * Units include their main-list `price`.
     */
    public function index(Request $request)
    {
        $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'generic_id' => ['nullable', 'integer'],
            'manufacturer_id' => ['nullable', 'integer'],
            'category_id' => ['nullable', 'integer'],
            'dosage_form' => ['nullable', 'string'],
            'status' => ['nullable', Rule::in(['active', 'inactive', 'all'])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);
        $status = $request->input('status', 'active');
        $search = trim((string) $request->input('search'));

        $page = Product::with(['generic', 'manufacturer', 'category', 'units' => fn ($q) => $q->where('is_active', true), 'units.barcodes'])
            ->when($status !== 'all', fn ($q) => $q->where('is_active', $status === 'active'))
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q
                ->where('name', 'like', "%{$search}%")
                ->orWhere('code', $search)
                ->orWhereHas('generic', fn ($g) => $g->where('name', 'like', "%{$search}%"))
                ->orWhereIn('id', ProductBarcode::whereIn('barcode', Barcode::candidates($search))->select('product_id'))))
            ->when($request->filled('generic_id'), fn ($q) => $q->where('generic_id', $request->generic_id))
            ->when($request->filled('manufacturer_id'), fn ($q) => $q->where('manufacturer_id', $request->manufacturer_id))
            ->when($request->filled('category_id'), fn ($q) => $q->where('category_id', $request->category_id))
            ->when($request->filled('dosage_form'), fn ($q) => $q->where('dosage_form', $request->dosage_form))
            ->orderBy('name')->orderBy('strength')
            ->paginate($request->integer('per_page', 25));

        $this->attachMainPrices($page->getCollection());

        return $page->through(fn (Product $p) => (new ProductResource($p))->resolve());
    }

    public function show(Product $product): ProductResource
    {
        return new ProductResource($this->loadFull($product));
    }

    /**
     * Finds a product by barcode (any GTIN form) or product code — scanners and the
     * "price & stock check" screen. Returns the product and the scanned unit.
     */
    public function lookup(Request $request): JsonResponse
    {
        $code = Barcode::clean((string) $request->validate(['code' => ['required', 'string', 'max:64']])['code']);

        $barcode = ProductBarcode::whereIn('barcode', Barcode::candidates($code))
            ->whereHas('unit', fn ($u) => $u->where('is_active', true))
            ->whereHas('product', fn ($p) => $p->where('is_active', true))
            ->first();
        $product = $barcode?->product ?? Product::where('code', $code)->where('is_active', true)->first();
        if (! $product) {
            return response()->json(['message' => 'No product with this barcode or code.'], 404);
        }

        return response()->json([
            'product' => (new ProductResource($this->loadFull($product)))->resolve(),
            'product_unit_id' => $barcode?->product_unit_id,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $product = $this->products->save(null, $request->validate($this->rules()));

        return (new ProductResource($this->loadFull($product)))->response()->setStatusCode(201);
    }

    public function update(Request $request, Product $product): ProductResource
    {
        $product = $this->products->save($product, $request->validate($this->rules($product)));

        return new ProductResource($this->loadFull($product));
    }

    /**
     * Gives units without a barcode an internal EAN-13 (`20…`), e.g. before printing labels.
     * → `[{ product_unit_id, barcode }]`
     */
    public function generateBarcodes(Request $request): array
    {
        $ids = $request->validate([
            'product_unit_ids' => ['required', 'array', 'min:1', 'max:500'],
            'product_unit_ids.*' => ['integer', 'distinct', 'exists:product_units,id'],
        ])['product_unit_ids'];

        return collect($this->products->ensureBarcodes($ids))
            ->map(fn ($barcode, $unitId) => ['product_unit_id' => $unitId, 'barcode' => $barcode])
            ->values()->all();
    }

    private function loadFull(Product $product): Product
    {
        $product->load(['generic', 'manufacturer', 'category', 'units.barcodes']);
        $this->attachMainPrices(collect([$product]));

        return $product;
    }

    /** Sets `main_price` (paisa or null) on every loaded unit, in one query. */
    private function attachMainPrices(Collection $products): void
    {
        $units = $products->flatMap(fn (Product $p) => $p->units);
        $prices = PriceListItem::where('price_list_id', PriceList::main()->id)
            ->whereIn('product_unit_id', $units->pluck('id'))
            ->pluck('price', 'product_unit_id');
        $units->each(fn ($u) => $u->setAttribute('main_price', $prices->has($u->id) ? (int) $prices[$u->id] : null));
    }

    private function rules(?Product $product = null): array
    {
        $required = $product ? 'sometimes' : 'required';

        return [
            'code' => ['sometimes', 'nullable', 'string', 'max:20', 'regex:/^[A-Za-z0-9-]+$/', Rule::unique('products', 'code')->ignore($product?->id)],
            'name' => [$required, 'string', 'min:2', 'max:150'],
            'strength' => ['sometimes', 'nullable', 'string', 'max:50'],
            'dosage_form' => ['sometimes', 'nullable', Rule::in(Product::DOSAGE_FORMS)],
            'generic_id' => ['sometimes', 'nullable', 'integer', 'exists:generics,id'],
            'manufacturer_id' => ['sometimes', 'nullable', 'integer', 'exists:manufacturers,id'],
            'category_id' => ['sometimes', 'nullable', 'integer', 'exists:categories,id'],
            'allow_loose_sale' => ['sometimes', 'boolean'],
            'is_prescription' => ['sometimes', 'boolean'],
            'tax_rate' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'pct_code' => ['sometimes', 'nullable', 'string', 'max:20'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:500'],
            'is_active' => ['sometimes', 'boolean'],
            'units' => [$required, 'array', 'min:1', 'max:5'],
            'units.*.id' => ['sometimes', 'integer'],
            'units.*.name' => ['required', 'string', 'min:1', 'max:30'],
            'units.*.multiplier' => ['required', 'integer', 'min:1', 'max:100000'],
            'units.*.is_purchase_unit' => ['sometimes', 'boolean'],
            'units.*.is_sale_unit' => ['sometimes', 'boolean'],
            'units.*.barcodes' => ['sometimes', 'array', 'max:10'],
            'units.*.barcodes.*' => ['string', 'regex:/^\s*[\x21-\x7E]{3,64}\s*$/'],
        ];
    }
}
