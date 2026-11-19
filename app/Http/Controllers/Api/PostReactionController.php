<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Post;
use App\Models\PostComment;
use App\Models\User;
use App\Support\ScamPatterns;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Likes and public comments on feed posts.
 *
 *   POST   /api/posts/{id}/like                     like it (again is fine)
 *   DELETE /api/posts/{id}/like                     take the like back
 *   GET    /api/posts/{id}/comments?cursor=         anyone, oldest first
 *   POST   /api/posts/{id}/comments   { body }      signed in, verified email
 *   DELETE /api/comments/{id}                       the comment's author, or the post's author
 */
class PostReactionController extends Controller
{
    public function like(Request $request, string $id): JsonResponse
    {
        $post = $this->visible($id);
        $me = $request->user();

        DB::transaction(function () use ($post, $me) {
            $added = DB::table('post_likes')->insertOrIgnore(['post_id' => $post->id, 'user_id' => $me->id, 'created_at' => now()]);
            if ($added) {
                Post::whereKey($post->id)->increment('likes_count');
            }
        });

        return $this->likeState($post, true);
    }

    public function unlike(Request $request, string $id): JsonResponse
    {
        $post = Post::query()->findOrFail($id);
        $me = $request->user();

        DB::transaction(function () use ($post, $me) {
            $removed = DB::table('post_likes')->where('post_id', $post->id)->where('user_id', $me->id)->delete();
            if ($removed) {
                Post::whereKey($post->id)->where('likes_count', '>', 0)->decrement('likes_count');
            }
        });

        return $this->likeState($post, false);
    }

    public function comments(Request $request, string $id): JsonResponse
    {
        $post = $this->visible($id, $request->user('sanctum'));

        $page = $post->comments()->visible()
            ->with(['user.shop'])
            ->orderBy('id')
            ->cursorPaginate(20)
            ->withQueryString();

        return response()->json([
            'data' => collect($page->items())->map(fn (PostComment $c) => $this->present($c, $post, $request->user('sanctum')))->values(),
            'nextCursor' => $page->nextCursor()?->encode(),
            'count' => $post->comments_count,
        ]);
    }

    public function store(Request $request, string $id): JsonResponse
    {
        $post = $this->visible($id);
        $me = $request->user();

        $data = $request->validate(
            ['body' => ['required', 'string', 'max:500']],
            ['body.required' => 'Write a comment first.', 'body.max' => 'Keep comments to 500 characters.'],
        );
        $body = trim($data['body']);
        if ($body === '') {
            throw ValidationException::withMessages(['body' => 'Write a comment first.']);
        }
        if (in_array(ScamPatterns::check($body), ['third_party_account', 'outside_payment', 'upfront_fee', 'pay_first'], true)) {
            throw ValidationException::withMessages(['body' => "Don't ask for payment or share account details in comments. Pay and get paid safely through Rezlify."]);
        }

        $perDay = (int) config('rezlify.posts.comments_per_day', 60);
        if (PostComment::where('user_id', $me->id)->where('created_at', '>=', now()->subDay())->count() >= $perDay) {
            abort(429, "You've reached today's limit of {$perDay} comments. Try again tomorrow.");
        }

        $comment = new PostComment(['body' => $body]);
        $comment->post_id = $post->id;
        $comment->user_id = $me->id;
        $comment->save();
        $post->refreshCommentsCount();

        return response()->json([
            'data' => $this->present($comment->load('user.shop'), $post, $me),
            'count' => $post->comments_count,
        ], 201);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $me = $request->user();
        $comment = PostComment::query()->with('post')->findOrFail($id);
        abort_unless($comment->user_id === $me->id || $comment->post?->user_id === $me->id, 404, 'Comment not found.');

        $post = $comment->post;
        $comment->delete();
        $post?->refreshCommentsCount();

        return response()->json(['message' => 'Comment deleted.', 'count' => $post?->comments_count ?? 0]);
    }

    /** A post people can see. Its author can still reach their own hidden post. */
    private function visible(string $id, ?User $viewer = null): Post
    {
        $post = Post::query()->findOrFail($id);
        $mine = $viewer && $post->user_id === $viewer->id;
        abort_unless($mine || Post::query()->visible()->whereKey($post->id)->exists(), 404, 'Post not found.');

        return $post;
    }

    private function likeState(Post $post, bool $liked): JsonResponse
    {
        return response()->json(['data' => ['liked' => $liked, 'likesCount' => (int) Post::whereKey($post->id)->value('likes_count')]]);
    }

    private function present(PostComment $c, Post $post, ?User $viewer): array
    {
        $shop = $c->user->shop;

        return [
            'id' => $c->id,
            'body' => $c->body,
            'createdAt' => $c->created_at->toIso8601String(),
            'mine' => $viewer?->id === $c->user_id,
            'canDelete' => $viewer !== null && ($viewer->id === $c->user_id || $viewer->id === $post->user_id),
            'byPostAuthor' => $c->user_id === $post->user_id,
            'author' => [
                'id' => $c->user->id,
                'name' => $c->user->name,
                'avatarUrl' => $c->user->avatar_url,
                'isVerified' => $c->user->isVerified(),
                // Their business, if it's live: shows who you're talking to ("Segun · Bright Sparks Electrical").
                'business' => $shop && $shop->isLive() ? ['name' => $shop->name, 'slug' => $shop->slug, 'kind' => $shop->kind] : null,
            ],
        ];
    }
}
