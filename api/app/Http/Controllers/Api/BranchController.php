<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Http\Resources\BranchResource;
use App\Models\Batch;
use App\Models\Branch;
use App\Support\Activity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class BranchController extends Controller
{
    /** Branch managers see every branch; everyone else the active branches they can use. */
    public function index(Request $request)
    {
        $user = $request->user();
        $branches = $user->can('branches:manage')
            ? Branch::orderBy('code')->get()
            : $user->availableBranches();

        return BranchResource::collection($branches);
    }

    /** The branch in `X-Branch-Id`, after access checks — lets a client validate its selection. */
    public function current(Request $request): BranchResource
    {
        return new BranchResource($request->attributes->get('branch'));
    }

    public function show(Branch $branch): BranchResource
    {
        return new BranchResource($branch);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->rules());
        $branch = Branch::create([...$data, 'name' => trim($data['name'])]);
        Activity::log('branch.created', "Added branch {$branch->code} — {$branch->name}", $branch);

        return (new BranchResource($branch))->response()->setStatusCode(201);
    }

    public function update(Request $request, Branch $branch): BranchResource
    {
        $data = $request->validate($this->rules($branch));
        if (array_key_exists('has_back_store', $data) && ! $data['has_back_store'] && Batch::where('branch_id', $branch->id)->where('reserve_qty', '>', 0)->exists()) {
            throw new BusinessRuleException('There is still stock in the back store. Move it all to the shelf first.');
        }
        $before = $branch->only(array_keys($data));
        $branch->update($data);
        if ($changes = Activity::diff($before, $branch->only(array_keys($data)))) {
            Activity::log('branch.updated', "Updated branch {$branch->code}", $branch, $changes);
        }

        return new BranchResource($branch);
    }

    private function rules(?Branch $branch = null): array
    {
        $required = $branch ? 'sometimes' : 'required';

        return [
            'code' => [$required, 'string', 'max:10', 'regex:/^[A-Z0-9-]+$/', Rule::unique('branches', 'code')->ignore($branch?->id)],
            'name' => [$required, 'string', 'min:2', 'max:100'],
            'type' => ['sometimes', Rule::in(['store', 'warehouse'])],
            'has_back_store' => ['sometimes', 'boolean'],
            'max_discount_percent' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100'],
            'address' => ['sometimes', 'nullable', 'string', 'max:255'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:30'],
            'licence_no' => ['sometimes', 'nullable', 'string', 'max:50'],
            'opening_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            // Both or neither.
            'latitude' => ['nullable', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180', 'required_with:latitude'],
            // Override price list (never the main list — that one always applies underneath).
            'price_list_id' => ['sometimes', 'nullable', 'integer', Rule::exists('price_lists', 'id')->where('is_main', false)],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
