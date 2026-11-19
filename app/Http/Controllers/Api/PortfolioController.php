<?php

namespace App\Http\Controllers\Api;

use App\Enums\ShopStatus;
use App\Http\Controllers\Controller;
use App\Models\PortfolioProject;
use App\Models\Shop;
use App\Support\ImageStore;
use App\Support\Trades;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Portfolio: a business's best work, up to 10 projects.
 *
 *   GET    /api/shops/{slug}/portfolio            anyone (live businesses)
 *   GET    /api/me/portfolio                      the owner
 *   POST   /api/me/portfolio                      multipart { title, description?, trade?, link?, completed_on? (YYYY-MM), photos[] }
 *   POST   /api/me/portfolio/{id}                 multipart, same fields, plus keep[] (photo ids to keep, in order); new photos go after them
 *   DELETE /api/me/portfolio/{id}
 *   POST   /api/me/portfolio/order   { ids[] }    the order projects show in
 */
class PortfolioController extends Controller
{
    public function forShop(string $slug): JsonResponse
    {
        $shop = Shop::query()->live()->where('slug', $slug)->firstOrFail();

        return response()->json(['data' => $shop->portfolio()->with('photos')->get()->map(fn ($p) => self::present($p))->values()]);
    }

    public function mine(Request $request): JsonResponse
    {
        $shop = $this->myShop($request);

        return response()->json([
            'data' => $shop->portfolio()->with('photos')->get()->map(fn ($p) => self::present($p))->values(),
            'max' => PortfolioProject::MAX,
            'maxPhotos' => PortfolioProject::MAX_PHOTOS,
            'shop' => ['slug' => $shop->slug, 'name' => $shop->name, 'trades' => array_values(array_filter([$shop->trade, ...($shop->extra_trades ?? [])]))],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $shop = $this->myShop($request);
        if ($shop->portfolio()->count() >= PortfolioProject::MAX) {
            throw ValidationException::withMessages(['title' => 'You can show up to '.PortfolioProject::MAX.' projects. Remove one to add another.']);
        }

        $data = $this->validated($request, keeping: 0);

        $project = DB::transaction(function () use ($shop, $data, $request) {
            $project = new PortfolioProject($this->fields($data));
            $project->shop_id = $shop->id;
            $project->sort_order = (int) $shop->portfolio()->max('sort_order') + 1;
            $project->save();
            $this->addPhotos($project, $request, 0);

            return $project;
        });

        return response()->json(['data' => self::present($project->load('photos')), 'message' => 'Added to your portfolio.'], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $shop = $this->myShop($request);
        $project = $shop->portfolio()->with('photos')->findOrFail($id);

        $keep = collect($request->input('keep', []))->map(fn ($v) => (int) $v)->filter(fn ($v) => $project->photos->contains('id', $v))->unique()->values();
        $data = $this->validated($request, keeping: $keep->count());

        DB::transaction(function () use ($project, $data, $keep, $request) {
            $project->fill($this->fields($data))->save();

            // Photos left out are removed; the kept ones take the order they were sent in.
            $gone = $project->photos->reject(fn ($p) => $keep->contains($p->id));
            Storage::disk(ImageStore::disk())->delete($gone->pluck('path')->all());
            $project->photos()->whereIn('id', $gone->pluck('id'))->delete();
            foreach ($keep as $i => $photoId) {
                $project->photos()->whereKey($photoId)->update(['sort_order' => $i]);
            }
            $this->addPhotos($project, $request, $keep->count());
        });

        return response()->json(['data' => self::present($project->fresh('photos')), 'message' => 'Project saved.']);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $project = $this->myShop($request)->portfolio()->with('photos')->findOrFail($id);
        $paths = $project->photos->pluck('path')->all();
        $project->delete();
        Storage::disk(ImageStore::disk())->delete($paths);

        return response()->json(['message' => 'Project removed.']);
    }

    public function order(Request $request): JsonResponse
    {
        $shop = $this->myShop($request);
        $ids = $shop->portfolio()->pluck('id')->all();
        $data = $request->validate(['ids' => ['required', 'array'], 'ids.*' => ['integer', 'distinct', Rule::in($ids)]]);
        abort_unless(count($data['ids']) === count($ids), 422, 'Send every project, in the new order.');

        DB::transaction(function () use ($shop, $data) {
            foreach ($data['ids'] as $i => $id) {
                $shop->portfolio()->whereKey($id)->update(['sort_order' => $i + 1]);
            }
        });

        return response()->json(['data' => $shop->portfolio()->with('photos')->get()->map(fn ($p) => self::present($p))->values()]);
    }

    /** How a project reads on the website (also used on the business page). */
    public static function present(PortfolioProject $p): array
    {
        $trade = Trades::find($p->trade);

        return [
            'id' => $p->id,
            'title' => $p->title,
            'description' => $p->description,
            'trade' => $trade ? ['slug' => $trade['slug'], 'name' => $trade['name'], 'group' => $trade['group']] : null,
            'link' => $p->link,
            'linkHost' => $p->link ? preg_replace('/^www\./', '', (string) parse_url($p->link, PHP_URL_HOST)) : null,
            'completedOn' => $p->completed_on?->format('Y-m'),
            // Done for a customer through Rezlify (paid and confirmed).
            'verified' => $p->booking_id !== null,
            'photos' => $p->photos->map(fn ($ph) => ['id' => $ph->id, 'url' => $ph->url(), 'width' => $ph->width, 'height' => $ph->height])->values(),
        ];
    }

    private function myShop(Request $request): Shop
    {
        $shop = Shop::query()->where('user_id', $request->user()->id)->first();
        abort_unless($shop && $shop->status !== ShopStatus::Suspended && $shop->status !== ShopStatus::Rejected, 404, 'Set up your business page first.');

        return $shop;
    }

    private function validated(Request $request, int $keeping): array
    {
        $room = PortfolioProject::MAX_PHOTOS - $keeping;

        $data = $request->validate([
            'title' => ['required', 'string', 'min:3', 'max:80'],
            'description' => ['nullable', 'string', 'max:600'],
            'trade' => ['nullable', 'string', Rule::in(Trades::slugs())],
            'link' => ['nullable', 'string', 'max:300', 'url:http,https'],
            'completed_on' => ['nullable', 'date_format:Y-m'],
            'photos' => [$keeping === 0 ? 'required' : 'nullable', 'array', 'max:'.max(0, $room)],
            'photos.*' => ['file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:10240'],
        ], [
            'title.required' => 'Give the project a title, e.g. "Wedding agbada set" or "School website".',
            'photos.required' => 'Add at least one photo of the work.',
            'photos.max' => 'A project can have up to '.PortfolioProject::MAX_PHOTOS.' photos.',
            'photos.*.image' => 'Each file must be a photo.',
            'photos.*.max' => 'Each photo must be 10MB or smaller.',
            'link.url' => 'Enter a full link starting with https://',
            'completed_on.date_format' => 'Choose the month and year.',
        ]);

        if (! empty($data['completed_on']) && Carbon::createFromFormat('Y-m-d', $data['completed_on'].'-01')->isAfter(now()->startOfMonth())) {
            throw ValidationException::withMessages(['completed_on' => "That month hasn't come yet."]);
        }

        return $data;
    }

    private function fields(array $data): array
    {
        return [
            'title' => trim($data['title']),
            'description' => trim((string) ($data['description'] ?? '')) ?: null,
            'trade' => $data['trade'] ?? null,
            'link' => $data['link'] ?? null,
            'completed_on' => ! empty($data['completed_on']) ? $data['completed_on'].'-01' : null,
        ];
    }

    private function addPhotos(PortfolioProject $project, Request $request, int $after): void
    {
        foreach (array_values($request->file('photos') ?? []) as $i => $file) {
            $stored = ImageStore::store($file, "portfolio/{$project->shop_id}/{$project->id}", 1600, 82);
            $project->photos()->create(['path' => $stored['path'], 'width' => $stored['width'], 'height' => $stored['height'], 'sort_order' => $after + $i]);
        }
    }
}
