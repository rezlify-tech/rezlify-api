<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\ReviewResource;
use App\Models\Booking;
use App\Models\Review;
use App\Models\Shop;
use App\Support\Emails;
use App\Support\ImageStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Reviews of an artisan's work, only from customers who paid through Rezlify and whose job is
 * complete. One per booking; the customer can change it for 7 days, and the artisan can reply
 * once (POST /api/reviews/{id}/reply, shared with Buy now reviews).
 *
 *   POST /api/bookings/{id}/review   multipart { rating, comment?, photos[]? }   customer
 *   GET  /api/shops/{slug}/reviews?page=                                         public
 */
class BookingReviewController extends Controller
{
    public const EDIT_DAYS = 7;

    public const MAX_PHOTOS = 4;

    public function __construct(private BookingController $bookings) {}

    public function store(Request $request, string $id): JsonResponse
    {
        $me = $request->user();
        $booking = $this->bookings->findFor($me, $id);
        abort_unless($booking->customer_id === $me->id, 403, 'Only the customer can review this job.');
        abort_unless($booking->status === Booking::COMPLETED, 422, 'You can review the job once it\'s complete.');

        $data = $request->validate([
            'rating' => ['required', 'integer', 'min:1', 'max:5'],
            'comment' => ['nullable', 'string', 'max:1000'],
            'photos' => ['nullable', 'array', 'max:'.self::MAX_PHOTOS],
            'photos.*' => ['file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:10240'],
        ], [
            'rating.required' => 'Choose a star rating.',
            'photos.max' => 'You can add up to :max photos.',
            'photos.*.max' => 'Each photo must be 10MB or smaller.',
        ]);
        $comment = isset($data['comment']) && trim($data['comment']) !== '' ? trim($data['comment']) : null;

        $created = false;
        $review = DB::transaction(function () use ($request, $booking, $me, $data, $comment, &$created) {
            $review = Review::where('booking_id', $booking->id)->lockForUpdate()->first();
            if ($review) {
                abort_if($review->created_at->lt(now()->subDays(self::EDIT_DAYS)), 422, 'Reviews can only be changed within '.self::EDIT_DAYS.' days.');
                $review->fill(['rating' => $data['rating'], 'comment' => $comment])->save();
            } else {
                $created = true;
                $review = Review::create([
                    'booking_id' => $booking->id,
                    'shop_id' => $booking->shop_id,
                    'reviewer_id' => $me->id,
                    'reviewee_id' => $booking->shop->user_id,
                    'rating' => $data['rating'],
                    'comment' => $comment,
                ]);
            }

            // New photos replace the old ones.
            if ($request->hasFile('photos')) {
                foreach ($review->photos()->get() as $old) {
                    Storage::disk(ImageStore::disk())->delete($old->path);
                    $old->delete();
                }
                foreach (array_values($request->file('photos')) as $i => $file) {
                    $stored = ImageStore::store($file, "reviews/{$review->id}", 1600, 80);
                    $review->photos()->create(['path' => $stored['path'], 'width' => $stored['width'], 'height' => $stored['height'], 'sort_order' => $i]);
                }
            }

            return $review;
        });

        if ($created) {
            Emails::bookingReviewed($review->load(['booking.shop.user', 'reviewer']));
        }

        $fresh = $this->bookings->findFor($me, $booking->id);

        return response()->json([
            'data' => $this->bookings->present($fresh, $me),
            'message' => $created ? 'Thanks! Your review is up.' : 'Review updated.',
        ], $created ? 201 : 200);
    }

    public function shop(string $slug): JsonResponse
    {
        $shop = Shop::query()->live()->where('slug', $slug)->first();
        abort_unless($shop, 404, 'Business not found.');

        $reviews = Review::query()
            ->where('shop_id', $shop->id)
            ->with(['reviewer:id,name,avatar_url,avatar_path', 'photos', 'booking:id,trade'])
            ->latest()
            ->paginate(10);

        return ReviewResource::collection($reviews)->additional([
            'summary' => self::summary($shop),
        ])->response();
    }

    /** Average, count and star breakdown of a business's service reviews. */
    public static function summary(Shop $shop): array
    {
        $rows = Review::query()
            ->where('shop_id', $shop->id)
            ->selectRaw('rating, COUNT(*) AS total')
            ->groupBy('rating')
            ->pluck('total', 'rating');
        $count = (int) $rows->sum();
        $sum = $rows->reduce(fn ($carry, $total, $rating) => $carry + $rating * $total, 0);

        return [
            'average' => $count ? round($sum / $count, 2) : 0.0,
            'count' => $count,
            'stars' => collect([5, 4, 3, 2, 1])->mapWithKeys(fn ($s) => [$s => (int) ($rows[$s] ?? 0)]),
        ];
    }
}
