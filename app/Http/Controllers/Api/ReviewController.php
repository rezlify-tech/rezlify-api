<?php

namespace App\Http\Controllers\Api;

use App\Enums\OrderStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\ReviewResource;
use App\Models\Order;
use App\Models\Review;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Ratings come only from completed Buy now orders, so every review is from someone who
 * really bought and paid. One review per order; the buyer can edit it for 7 days and the
 * seller can reply once.
 */
class ReviewController extends Controller
{
    private const EDIT_DAYS = 7;

    /** GET /api/users/{id}/reviews?page= (public) : a seller's reviews and star breakdown */
    public function index(string $id): JsonResponse
    {
        $seller = User::query()->whereKey($id)->first(['id', 'name', 'rating_avg', 'rating_count']);
        abort_unless($seller, 404, 'Seller not found.');

        $reviews = Review::query()
            ->where('reviewee_id', $seller->id)
            ->with(['reviewer:id,name,avatar_url,avatar_path', 'order:id,listing_id', 'order.listing' => fn ($q) => $q->select('id', 'title', 'slug'), 'booking:id,trade', 'photos'])
            ->latest()
            ->paginate(10);

        $breakdown = Review::query()
            ->where('reviewee_id', $seller->id)
            ->selectRaw('rating, COUNT(*) AS total')
            ->groupBy('rating')
            ->pluck('total', 'rating');

        return ReviewResource::collection($reviews)->additional([
            'summary' => [
                'average' => (float) $seller->rating_avg,
                'count' => (int) $seller->rating_count,
                'stars' => collect([5, 4, 3, 2, 1])->mapWithKeys(fn ($s) => [$s => (int) ($breakdown[$s] ?? 0)]),
            ],
        ])->response();
    }

    /** POST /api/orders/{id}/review { rating, comment? } : buyer rates the seller (or edits within 7 days) */
    public function store(Request $request, string $id): JsonResponse
    {
        $me = $request->user();
        $order = Order::find($id);
        if (! $order || ! $order->isBuyer($me)) {
            abort(404, 'Order not found.');
        }
        if ($order->status !== OrderStatus::Released) {
            abort(422, 'You can rate the seller once the order is complete.');
        }

        $data = $request->validate([
            'rating' => ['required', 'integer', 'min:1', 'max:5'],
            'comment' => ['nullable', 'string', 'max:1000'],
        ], ['rating.required' => 'Choose a star rating.']);

        $comment = isset($data['comment']) ? trim($data['comment']) : null;

        $created = false;
        $review = DB::transaction(function () use ($order, $me, $data, $comment, &$created) {
            $existing = Review::where('order_id', $order->id)->lockForUpdate()->first();

            if ($existing) {
                if ($existing->created_at->lt(now()->subDays(self::EDIT_DAYS))) {
                    abort(422, 'Reviews can only be changed within '.self::EDIT_DAYS.' days.');
                }
                $existing->fill(['rating' => $data['rating'], 'comment' => $comment ?: null])->save();

                return $existing;
            }

            $created = true;

            return Review::create([
                'order_id' => $order->id,
                'reviewer_id' => $me->id,
                'reviewee_id' => $order->seller_id,
                'rating' => $data['rating'],
                'comment' => $comment ?: null,
            ]);
        });

        return (new ReviewResource($review->fresh()->load(['reviewer:id,name,avatar_url,avatar_path'])))
            ->response()
            ->setStatusCode($created ? 201 : 200);
    }

    /** POST /api/reviews/{id}/reply { reply } : the seller answers a review, once */
    public function reply(Request $request, int $id): ReviewResource
    {
        $review = Review::find($id);
        if (! $review || $review->reviewee_id !== $request->user()->id) {
            abort(404, 'Review not found.');
        }
        if ($review->seller_reply !== null) {
            abort(422, "You've already replied to this review.");
        }

        $data = $request->validate(
            ['reply' => ['required', 'string', 'min:2', 'max:1000']],
            ['reply.required' => 'Write your reply.'],
        );

        $review->reply(trim($data['reply']));

        return new ReviewResource($review->fresh()->load(['reviewer:id,name,avatar_url,avatar_path']));
    }
}
