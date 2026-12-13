<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\SupplierResource;
use App\Models\Supplier;
use App\Models\WithholdingTaxRate;
use App\Support\Activity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Suppliers / distributors. Ledger and payments arrive with purchasing (Phase 3). */
class SupplierController extends Controller
{
    /** Paginated. `?search` (name, contact, phone) `&status=active|inactive|all`. */
    public function index(Request $request)
    {
        $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(['active', 'inactive', 'all'])],
            'goods' => ['nullable', 'boolean'], // 1 = only suppliers of goods (GRN, purchase order pickers)
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);
        $status = $request->input('status', 'active');

        return Supplier::query()
            ->when($status !== 'all', fn ($q) => $q->where('is_active', $status === 'active'))
            ->when($request->boolean('goods'), fn ($q) => $q->where('for_goods', true))
            ->when($request->filled('search'), fn ($q) => $q->where(fn ($q) => $q
                ->where('name', 'like', '%'.$request->search.'%')
                ->orWhere('contact_person', 'like', '%'.$request->search.'%')
                ->orWhere('phone', 'like', '%'.$request->search.'%')))
            ->orderBy('name')
            ->paginate($request->integer('per_page', 25))
            ->through(fn (Supplier $s) => (new SupplierResource($s))->resolve());
    }

    public function show(Supplier $supplier): SupplierResource
    {
        return new SupplierResource($supplier);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->rules());
        $exempt = $data['exempt_tax_ids'] ?? null;
        unset($data['exempt_tax_ids']);
        $supplier = Supplier::create([...$data, 'name' => trim($data['name'])]);
        if ($exempt !== null) {
            $supplier->taxExemptions()->sync($exempt);
        }
        Activity::log('supplier.created', "Added supplier {$supplier->name}", $supplier);

        return (new SupplierResource($supplier))->response()->setStatusCode(201);
    }

    public function update(Request $request, Supplier $supplier): SupplierResource
    {
        $data = $request->validate($this->rules($supplier));
        if (array_key_exists('exempt_tax_ids', $data)) {
            // Tax exemptions are the accountant's call.
            abort_unless($request->user()->can('accounts:manage') || $request->user()->can('accounts:post'), 403, 'Only the accountant sets tax exemptions.');
            $old = $supplier->taxExemptions()->pluck('withholding_taxes.id')->sort()->values()->all();
            $supplier->taxExemptions()->sync($data['exempt_tax_ids']);
            $new = collect($data['exempt_tax_ids'])->map(fn ($v) => (int) $v)->sort()->values()->all();
            if ($old !== $new) {
                Activity::log('supplier.tax-exemptions', "Tax exemptions of {$supplier->name} changed", $supplier, ['before' => $old, 'after' => $new]);
            }
            unset($data['exempt_tax_ids']);
        }
        $before = $supplier->only(array_keys($data));
        $supplier->update($data);
        if ($changes = Activity::diff($before, $supplier->only(array_keys($data)))) {
            Activity::log('supplier.updated', "Updated supplier {$supplier->name}", $supplier, $changes);
        }

        return new SupplierResource($supplier);
    }

    private function rules(?Supplier $supplier = null): array
    {
        return [
            'name' => [$supplier ? 'sometimes' : 'required', 'string', 'min:2', 'max:150', Rule::unique('suppliers', 'name')->ignore($supplier?->id)],
            'contact_person' => ['sometimes', 'nullable', 'string', 'max:100'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:30'],
            'email' => ['sometimes', 'nullable', 'email', 'max:191'],
            'address' => ['sometimes', 'nullable', 'string', 'max:255'],
            'ntn' => ['sometimes', 'nullable', 'string', 'max:30'],
            'strn' => ['sometimes', 'nullable', 'string', 'max:30'],
            'cnic' => ['sometimes', 'nullable', 'string', 'max:20'],
            'for_goods' => ['sometimes', 'boolean'],
            'entity_type' => ['sometimes', 'nullable', Rule::in(WithholdingTaxRate::ENTITIES)],
            'exempt_tax_ids' => ['sometimes', 'array'],
            'exempt_tax_ids.*' => ['integer', 'exists:withholding_taxes,id'],
            'payment_terms_days' => ['sometimes', 'integer', 'min:0', 'max:365'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:500'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
