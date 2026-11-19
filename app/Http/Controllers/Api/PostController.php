<?php

namespace App\Http\Controllers\Api;

use App\Enums\UserStatus;
use App\Http\Controllers\Controller;
use App\Models\City;
use App\Models\Post;
use App\Models\Shop;
use App\Models\User;
use App\Support\ImageStore;
use App\Support\ScamPatterns;
use App\Support\Trades;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The feed. Anyone with a verified email can post: as themselves (a request, a question,
 * "looking for a team of electricians") or, if they own a live business page, as that business
 * (their work, new stock).
 *
 *   GET    /api/feed?state=&city=&trade=&from=business|people&cursor=   anyone, newest first
 *   GET    /api/shops/{slug}/posts?cursor=                              a business's posts
 *   GET    /api/users/{id}/posts?cursor=                                a person's own posts
 *   GET    /api/posts/{id}                                              anyone (the author also sees a hidden one)
 *   POST   /api/posts   multipart { body?, photos[]?, as?: me|business, trade?, state?, city? }
 *   DELETE /api/posts/{id}                                              its author
 */
class PostController extends Controller
{
    private const WITH = ['photos', 'user', 'city', 'state', 'shop.coverPhoto', 'shop.user'];

    public function feed(Request $request): JsonResponse
    {
        $f = $request->validate([
            'state' => ['nullable', 'string', 'max:80'],
            'city' => ['nullable', 'string', 'max:80'],
            'trade' => ['nullable', 'string', 'max:60'],
            'from' => ['nullable', 'in:business,people'],
        ]);

        $query = Post::query()->visible()
            ->when($f['state'] ?? null, fn ($q, $slug) => $q->whereHas('state', fn ($s) => $s->where('slug', $slug)))
            ->when($f['city'] ?? null, fn ($q, $slug) => $q->whereHas('city', fn ($c) => $c->where('slug', $slug)))
            ->when($f['trade'] ?? null, fn ($q, $trade) => $q->where('trade', $trade))
            ->when(($f['from'] ?? null) === 'business', fn ($q) => $q->whereNotNull('shop_id'))
            ->when(($f['from'] ?? null) === 'people', fn ($q) => $q->whereNull('shop_id'));

        return $this->page($request, $query);
    }

    public function forShop(Request $request, string $slug): JsonResponse
    {
        $shop = Shop::query()->live()->where('slug', $slug)->firstOrFail();

        return $this->page($request, Post::query()->visible()->where('shop_id', $shop->id));
    }

    public function forUser(Request $request, string $id): JsonResponse
    {
        $user = User::query()->where('status', '!=', UserStatus::Suspended->value)->findOrFail($id);

        return $this->page($request, Post::query()->visible()->where('user_id', $user->id)->whereNull('shop_id'));
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $post = Post::query()->with(self::WITH)->findOrFail($id);
        $mine = $post->user_id === $request->user('sanctum')?->id;
        abort_unless($mine || Post::query()->visible()->whereKey($post->id)->exists(), 404, 'Post not found.');

        return response()->json(['data' => $this->present($post, $request)]);
    }

    public function store(Request $request): JsonResponse
    {
        $me = $request->user();
        $max = (int) config('rezlify.posts.max_photos', 6);

        $data = $request->validate([
            'body' => ['nullable', 'string', 'max:1000', 'required_without:photos'],
            'photos' => ['nullable', 'array', 'max:'.$max],
            'photos.*' => ['file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:10240'],
            'as' => ['nullable', 'in:me,business'],
            'trade' => ['nullable', 'string', Rule::in(Trades::slugs())],
            'state' => ['nullable', 'string', 'max:80', 'required_with:city'],
            'city' => ['nullable', 'string', 'max:80'],
        ], [
            'body.required_without' => 'Write something or add a photo.',
            'photos.max' => 'You can add up to :max photos.',
            'photos.*.image' => 'Each file must be a photo.',
            'photos.*.max' => 'Each photo must be 10MB or smaller.',
            'trade.in' => 'Choose a trade from the list.',
            'state.required_with' => 'Choose the state too.',
        ]);

        // As the business: only its owner, only while the page is live.
        $shop = null;
        if (($data['as'] ?? 'me') === 'business') {
            $shop = $me->shop;
            if (! $shop || ! $shop->isLive()) {
                throw ValidationException::withMessages(['as' => 'You can post as a business once your business page is approved.']);
            }
        }

        $body = trim((string) ($data['body'] ?? '')) ?: null;
        if ($body === null && ! $request->hasFile('photos')) {
            throw ValidationException::withMessages(['body' => 'Write something or add a photo.']);
        }
        if ($body && in_array(ScamPatterns::check($body), ['third_party_account', 'outside_payment', 'upfront_fee', 'pay_first'], true)) {
            throw ValidationException::withMessages(['body' => "Don't ask for payment or share account details in posts. Pay and get paid safely through Rezlify."]);
        }

        $perDay = (int) config('rezlify.posts.per_day', 5);
        if (Post::where('user_id', $me->id)->where('created_at', '>=', now()->subDay())->count() >= $perDay) {
            abort(429, "You can post up to {$perDay} times a day. Try again tomorrow.");
        }

        // Where it's for: the business's town, the town they chose, or their own.
        if ($shop) {
            [$stateId, $cityId] = [$shop->state_id, $shop->city_id];
        } elseif ($data['city'] ?? null) {
            // Town names repeat across states, so look it up within the state.
            $city = City::query()->where('slug', $data['city'])->whereHas('state', fn ($s) => $s->where('slug', $data['state']))->first();
            if (! $city) {
                throw ValidationException::withMessages(['city' => 'Choose a town from the list.']);
            }
            [$stateId, $cityId] = [$city->state_id, $city->id];
        } else {
            [$stateId, $cityId] = [$me->state_id, $me->city_id];
        }

        // A business post about its own trade gets the tag on its own.
        $trade = $data['trade'] ?? ($shop?->offersServices() ? $shop->trade : null);

        $post = DB::transaction(function () use ($request, $me, $shop, $body, $trade, $stateId, $cityId) {
            $post = new Post(['body' => $body, 'trade' => $trade]);
            $post->user_id = $me->id;
            $post->shop_id = $shop?->id;
            $post->state_id = $stateId;
            $post->city_id = $cityId;
            $post->save();

            foreach (array_values($request->file('photos') ?? []) as $i => $file) {
                $stored = ImageStore::store($file, "posts/{$post->id}", 1600, 80);
                $post->photos()->create(['path' => $stored['path'], 'width' => $stored['width'], 'height' => $stored['height'], 'sort_order' => $i]);
            }
            $post->forceFill(['photos_count' => $post->photos()->count()])->save();

            return $post;
        });

        return response()->json(['data' => $this->present($post->load(self::WITH), $request), 'message' => 'Posted.'], 201);
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $post = Post::query()->where('user_id', $request->user()->id)->findOrFail($id);

        $paths = $post->photos()->pluck('path')->all();
        $post->delete();
        Storage::disk(ImageStore::disk())->delete($paths);

        return response()->json(['message' => 'Post deleted.']);
    }

    private function page(Request $request, Builder $query): JsonResponse
    {
        $page = $this->withMyLike($query, $request)->with(self::WITH)->orderByDesc('created_at')->orderByDesc('id')->cursorPaginate(12)->withQueryString();

        return response()->json([
            'data' => collect($page->items())->map(fn (Post $p) => $this->present($p, $request))->values(),
            'nextCursor' => $page->nextCursor()?->encode(),
        ]);
    }

    /** Adds liked_by_me for whoever is signed in (false for guests). */
    private function withMyLike(Builder $query, Request $request): Builder
    {
        $me = $request->user('sanctum');

        return $me
            ? $query->withExists(['likers as liked_by_me' => fn ($q) => $q->where('users.id', $me->id)])
            : $query;
    }

    private function present(Post $post, Request $request): array
    {
        $shop = $post->shop;
        $trade = Trades::find($post->trade);

        return [
            'id' => $post->id,
            'body' => $post->body,
            'photos' => $post->photos->map(fn ($p) => ['url' => $p->url(), 'width' => $p->width, 'height' => $p->height])->values(),
            'trade' => $trade ? ['slug' => $trade['slug'], 'name' => $trade['name'], 'group' => $trade['group']] : null,
            'place' => trim(($post->city?->name ?? '').', '.($post->state?->name ?? ''), ', '),
            'createdAt' => $post->created_at->toIso8601String(),
            'likesCount' => (int) $post->likes_count,
            'commentsCount' => (int) $post->comments_count,
            'likedByMe' => (bool) ($post->getAttributes()['liked_by_me']
                ?? ($request->user('sanctum') && $post->likers()->where('users.id', $request->user('sanctum')->id)->exists())),
            'hidden' => $post->hidden_at !== null,
            'mine' => $post->user_id === $request->user('sanctum')?->id,
            // Who posted: the business page, or the person.
            'author' => $shop ? [
                'type' => 'business',
                'name' => $shop->name,
                'slug' => $shop->slug,
                'kind' => $shop->kind,
                'avatarUrl' => $shop->logo_path ? ImageStore::url($shop->logo_path) : $shop->coverPhoto?->url(),
                'isVerified' => (bool) $shop->user?->isVerified(),
                'isCacVerified' => $shop->cac_verified_at !== null,
            ] : [
                'type' => 'person',
                'id' => $post->user->id,
                'name' => $post->user->name,
                'avatarUrl' => $post->user->avatar_url,
                'isVerified' => $post->user->isVerified(),
            ],
        ];
    }
}
