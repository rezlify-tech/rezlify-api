<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\StockPhoto;
use App\Support\ImageStore;
use App\Support\Trades;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/**
 * Staff: the stock photo library for business websites.
 *   GET    /api/admin/stock-photos?trade=&group=&q=   the library (trade "any" = for any business)
 *   POST   /api/admin/stock-photos                     { photo, trade?, group?, alt?, credit? } add one
 *   PATCH  /api/admin/stock-photos/{id}                { trade?, group?, alt?, credit?, sort?, active? }
 *   DELETE /api/admin/stock-photos/{id}                remove it (pages using it fall back by themselves)
 *
 * Only add photos we're allowed to use (our own, or free-licence ones such as Unsplash or Pexels),
 * and keep the credit where the licence asks for it.
 */
class StockPhotoController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $trade = (string) $request->query('trade', '');
        $group = (string) $request->query('group', '');
        $term = trim((string) $request->query('q', ''));

        $page = StockPhoto::query()
            ->when($trade === 'any', fn ($q) => $q->whereNull('trade')->whereNull('group'))
            ->when($trade !== '' && $trade !== 'any', fn ($q) => $q->where('trade', $trade))
            ->when($group !== '', fn ($q) => $q->where('group', $group)->whereNull('trade'))
            ->when($term !== '', fn ($q) => $q->where('alt', 'like', '%'.str_replace(['%', '_'], ['\%', '\_'], $term).'%'))
            ->orderBy('sort')->orderByDesc('id')
            ->paginate(60);

        return response()->json([
            'data' => collect($page->items())->map(fn (StockPhoto $p) => $this->present($p))->values(),
            'meta' => [
                'page' => $page->currentPage(),
                'lastPage' => $page->lastPage(),
                'total' => $page->total(),
                // What each trade has, so staff can see the gaps.
                // Keys: a trade slug, "group:{slug}" for a whole group, or "group:any".
                'counts' => StockPhoto::query()->select(['trade', 'group'])->selectRaw('count(*) as n')->groupBy('trade', 'group')->get()
                    ->mapWithKeys(fn ($r) => [$r->trade ?? 'group:'.($r->group ?? 'any') => (int) $r->n]),
            ],
            'catalog' => Trades::catalog(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'photo' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:15360'],
            ...$this->rules(),
        ], ['photo.max' => 'Photos must be 15MB or smaller.']);

        // Kept sharp for full-width tops of pages.
        $stored = ImageStore::store($request->file('photo'), 'stock', 1920, 82);
        $photo = new StockPhoto([...$this->fields($data), 'path' => $stored['path'], 'width' => $stored['width'], 'height' => $stored['height']]);
        $photo->added_by = $request->user()->id;
        $photo->save();
        StockPhoto::forget();

        return response()->json(['data' => $this->present($photo), 'message' => 'Added to the library.'], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $photo = StockPhoto::findOrFail($id);
        $data = $request->validate([...$this->rules(), 'sort' => ['sometimes', 'integer', 'between:0,9999'], 'active' => ['sometimes', 'boolean']]);
        $photo->fill($this->fields($data, $photo))->save();
        StockPhoto::forget();

        return response()->json(['data' => $this->present($photo), 'message' => 'Saved.']);
    }

    public function destroy(int $id): JsonResponse
    {
        $photo = StockPhoto::findOrFail($id);
        Storage::disk(ImageStore::disk())->delete($photo->path);
        $photo->delete();
        StockPhoto::forget();

        return response()->json(['message' => 'Removed.']);
    }

    private function rules(): array
    {
        return [
            'trade' => ['sometimes', 'nullable', 'string', 'in:'.implode(',', Trades::slugs())],
            'group' => ['sometimes', 'nullable', 'string', 'in:'.implode(',', array_keys(Trades::GROUPS))],
            'alt' => ['sometimes', 'nullable', 'string', 'max:160'],
            'credit' => ['sometimes', 'nullable', 'string', 'max:160'],
        ];
    }

    /** A trade belongs to one group, so the group comes with it. */
    private function fields(array $data, ?StockPhoto $current = null): array
    {
        $out = array_intersect_key($data, array_flip(['alt', 'credit', 'sort', 'active']));
        if (array_key_exists('trade', $data) || array_key_exists('group', $data)) {
            $trade = $data['trade'] ?? null;
            $out['trade'] = $trade;
            $out['group'] = $trade ? Trades::find($trade)['group'] : ($data['group'] ?? null);
        }

        return $out;
    }

    private function present(StockPhoto $p): array
    {
        return [
            'id' => $p->id,
            'url' => $p->url(),
            'width' => $p->width,
            'height' => $p->height,
            'trade' => $p->trade,
            'group' => $p->group,
            'alt' => $p->alt,
            'credit' => $p->credit,
            'sort' => $p->sort,
            'active' => $p->active,
        ];
    }
}
