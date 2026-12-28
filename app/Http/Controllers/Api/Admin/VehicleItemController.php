<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\VehicleItem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Staff add, rename and delete makes, models and parts. Ads already posted keep the words they were posted with. */
class VehicleItemController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $list = in_array($request->query('list'), VehicleItem::LISTS, true) ? $request->query('list') : 'car';
        $items = VehicleItem::query()->where('list', $list)->whereNull('parent_id')->with('children')->orderBy('sort')->orderBy('name')->get();

        return response()->json(['data' => $items->map(fn (VehicleItem $item) => [
            'id' => $item->id,
            'name' => $item->name,
            'children' => $item->children->map(fn (VehicleItem $c) => ['id' => $c->id, 'name' => $c->name])->values(),
        ])->values()]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'list' => ['required', Rule::in(VehicleItem::LISTS)],
            'parent_id' => ['nullable', 'integer'],
            'name' => ['required', 'string', 'max:60'],
        ], ['name.required' => 'Type the name.']);
        $parent = null;
        if (! empty($data['parent_id'])) {
            $parent = VehicleItem::query()->where('list', $data['list'])->whereNull('parent_id')->findOrFail($data['parent_id']);
        }
        $name = trim($data['name']);
        $this->unused($data['list'], $parent?->id, $name);
        $item = VehicleItem::create([
            'list' => $data['list'], 'parent_id' => $parent?->id, 'name' => $name,
            'sort' => (int) VehicleItem::query()->where('list', $data['list'])->where('parent_id', $parent?->id)->max('sort') + 1,
        ]);

        return response()->json(['data' => ['id' => $item->id, 'name' => $item->name]], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $item = VehicleItem::query()->findOrFail($id);
        $name = trim($request->validate(['name' => ['required', 'string', 'max:60']])['name']);
        $this->unused($item->list, $item->parent_id, $name, $item->id);
        $item->update(['name' => $name]);

        return response()->json(['data' => ['id' => $item->id, 'name' => $item->name]]);
    }

    public function destroy(int $id): JsonResponse
    {
        VehicleItem::query()->findOrFail($id)->delete();

        return response()->json(['message' => 'Deleted.']);
    }

    private function unused(string $list, ?int $parent, string $name, ?int $except = null): void
    {
        $taken = VehicleItem::query()->where('list', $list)->where('parent_id', $parent)
            ->whereRaw('lower(name) = ?', [mb_strtolower($name)])->when($except, fn ($q) => $q->whereKeyNot($except))->exists();
        if ($taken) {
            throw ValidationException::withMessages(['name' => "{$name} is already there."]);
        }
    }
}
