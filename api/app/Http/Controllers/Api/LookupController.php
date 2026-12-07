<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\LookupResource;
use App\Models\Category;
use App\Models\Generic;
use App\Models\Manufacturer;
use App\Support\Activity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Generics, manufacturers and categories — same shape, one controller. Each route sets
 * `lookup` (the table name) as a route default, read with `$request->route('lookup')`.
 */
class LookupController extends Controller
{
    private const MODELS = [
        'generics' => [Generic::class, 'generic'],
        'manufacturers' => [Manufacturer::class, 'manufacturer'],
        'categories' => [Category::class, 'category'],
    ];

    /** Paginated, by name. `?search&status=active|inactive|all` (default active). */
    public function index(Request $request)
    {
        $lookup = $request->route('lookup');
        $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(['active', 'inactive', 'all'])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);
        $status = $request->input('status', 'active');

        return $this->model($lookup)::query()
            ->withCount('products')
            ->when($status !== 'all', fn ($q) => $q->where('is_active', $status === 'active'))
            ->when($request->filled('search'), fn ($q) => $q->where('name', 'like', '%'.$request->search.'%'))
            ->orderBy('name')
            ->paginate($request->integer('per_page', 50))
            ->through(fn ($m) => (new LookupResource($m))->resolve());
    }

    public function store(Request $request): JsonResponse
    {
        $lookup = $request->route('lookup');
        [$class, $label] = self::MODELS[$lookup];
        $data = $request->validate(['name' => ['required', 'string', 'min:2', 'max:150', Rule::unique($lookup, 'name')]]);
        $model = $class::create(['name' => trim($data['name'])]);
        Activity::log("{$label}.created", "Added {$label} {$model->name}", $model);

        return (new LookupResource($model))->response()->setStatusCode(201);
    }

    public function update(Request $request, string $id): LookupResource
    {
        $lookup = $request->route('lookup');
        [$class, $label] = self::MODELS[$lookup];
        $model = $class::findOrFail($id);
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'min:2', 'max:150', Rule::unique($lookup, 'name')->ignore($id)],
            'is_active' => ['sometimes', 'boolean'],
        ]);
        if (isset($data['name'])) {
            $data['name'] = trim($data['name']);
        }
        $before = $model->only(array_keys($data));
        $model->update($data);
        if ($changes = Activity::diff($before, $model->only(array_keys($data)))) {
            Activity::log("{$label}.updated", "Updated {$label} {$model->name}", $model, $changes);
        }

        return new LookupResource($model);
    }

    /** @return class-string<Model> */
    private function model(string $lookup): string
    {
        return self::MODELS[$lookup][0];
    }
}
