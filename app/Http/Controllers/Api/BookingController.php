<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\Shop;
use App\Models\User;
use App\Support\BookingForms;
use App\Support\Emails;
use App\Support\ImageStore;
use App\Support\Trades;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Booking an artisan (step one: the request).
 *   GET  /api/shops/{slug}/booking-form        what to ask, for each trade this artisan offers (public)
 *   POST /api/shops/{slug}/bookings            send a request (multipart: trade, mode, when, note, details[], photos[], address?)
 *   GET  /api/me/bookings                      my requests, as a customer
 *   GET  /api/me/business/bookings?status=     requests to my business: new | upcoming | past
 *   GET  /api/bookings/{id}                    one booking (the customer or the artisan)
 *   POST /api/bookings/{id}/accept   { reply? }   artisan
 *   POST /api/bookings/{id}/decline  { reply }    artisan
 *   POST /api/bookings/{id}/cancel   { reason? }  customer
 */
class BookingController extends Controller
{
    public function form(string $slug): JsonResponse
    {
        $shop = $this->bookableShop($slug);
        $trades = array_values(array_filter([$shop->trade, ...($shop->extra_trades ?? [])]));

        return response()->json(['data' => [
            'shop' => [
                'slug' => $shop->slug,
                'name' => $shop->name,
                'ownerId' => $shop->user_id,
                'city' => $shop->city?->name,
                'state' => $shop->state?->name,
                'coverUrl' => ($shop->photos->firstWhere('is_cover', true) ?? $shop->photos->first())?->url(),
                'modes' => array_values($shop->service_modes ?? []),
                'travelKm' => $shop->travel_km,
                'address' => $shop->address,
            ],
            'trades' => array_map(fn ($t) => [
                'slug' => $t,
                'name' => Trades::find($t)['name'] ?? $t,
                'form' => BookingForms::for($t),
            ], $trades),
            'answerWithinHours' => Booking::ANSWER_WITHIN_HOURS,
        ]]);
    }

    public function store(Request $request, string $slug): JsonResponse
    {
        $me = $request->user();
        abort_unless($me->isActive(), 403, 'Your account cannot do this right now. Please contact support.');

        $shop = $this->bookableShop($slug);
        abort_if($shop->user_id === $me->id, 422, "You can't book your own business.");

        $trades = array_values(array_filter([$shop->trade, ...($shop->extra_trades ?? [])]));
        $trade = in_array($request->input('trade'), $trades, true) ? $request->input('trade') : $trades[0];
        $form = BookingForms::for($trade);
        $datetime = $form['when']['type'] === 'datetime';

        $data = $request->validate(array_merge([
            'trade' => ['required', 'string', Rule::in($trades)],
            'mode' => ['required', 'string', Rule::in($shop->service_modes ?? [])],
            'when' => ['required', 'string', $datetime ? 'date_format:Y-m-d\TH:i' : 'date_format:Y-m-d'],
            'note' => ['required', 'string', 'min:10', 'max:1500'],
            'address' => ['required_if:mode,home', 'nullable', 'string', 'min:5', 'max:200'],
            'landmark' => ['nullable', 'string', 'max:120'],
            'photos' => ['nullable', 'array', 'max:'.BookingForms::MAX_PHOTOS],
            'photos.*' => ['file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:10240'],
        ], BookingForms::rules($trade, (array) $request->input('details', []))), [
            'mode.in' => 'Choose how you want to meet.',
            'when.required' => $datetime ? 'Choose the day and time.' : 'Choose the date.',
            'when.date_format' => $datetime ? 'Choose the day and time.' : 'Choose the date.',
            'note.required' => 'Tell them what you need.',
            'note.min' => 'Tell them a little more about what you need.',
            'address.required_if' => 'Enter the address they should come to.',
            'photos.max' => 'You can add up to :max photos.',
            'photos.*.max' => 'Each photo must be 10MB or smaller.',
        ], BookingForms::attributes($trade));

        $wanted = $datetime
            ? Carbon::createFromFormat('Y-m-d\TH:i', $data['when'], 'Africa/Lagos')
            : Carbon::createFromFormat('Y-m-d', $data['when'], 'Africa/Lagos')->startOfDay();
        $tooSoon = $datetime ? $wanted->lt(now()->addMinutes(30)) : $wanted->lt(now('Africa/Lagos')->startOfDay());
        if ($tooSoon || $wanted->gt(now()->addYear())) {
            return response()->json([
                'message' => $tooSoon ? 'Choose a time from now on.' : 'Choose a date within the next year.',
                'errors' => ['when' => [$tooSoon ? 'Choose a time from now on.' : 'Choose a date within the next year.']],
            ], 422);
        }

        $open = Booking::where('customer_id', $me->id)->where('shop_id', $shop->id)->whereIn('status', Booking::OPEN)->count();
        abort_if(
            $open >= Booking::MAX_OPEN_PER_ARTISAN,
            422,
            "You already have {$open} open requests with {$shop->name}. Wait for them to answer, or cancel one first.",
        );

        $booking = DB::transaction(function () use ($request, $me, $shop, $trade, $data, $wanted, $datetime) {
            // They have 48 hours to answer, or until the time asked for if that's sooner.
            $deadline = now()->addHours(Booking::ANSWER_WITHIN_HOURS);
            $booking = Booking::create([
                'customer_id' => $me->id,
                'shop_id' => $shop->id,
                'trade' => $trade,
                'mode' => $data['mode'],
                'details' => BookingForms::answers($trade, $data['details'] ?? []),
                'note' => trim($data['note']),
                'when_type' => $datetime ? 'datetime' : 'date',
                'wanted_at' => $wanted->copy()->utc(),
                'address' => $data['mode'] === 'home' ? trim($data['address']) : null,
                'landmark' => $data['mode'] === 'home' && ! empty($data['landmark']) ? trim($data['landmark']) : null,
                'expires_at' => $wanted->lt($deadline) && $wanted->isFuture() ? $wanted->copy()->utc() : $deadline,
            ]);

            foreach (array_values($request->file('photos', [])) as $i => $file) {
                $stored = ImageStore::store($file, "bookings/{$booking->id}", 1600, 80);
                $booking->photos()->create(['path' => $stored['path'], 'width' => $stored['width'], 'height' => $stored['height'], 'sort_order' => $i]);
            }

            return $booking;
        });

        $booking->load(['shop.user', 'shop.photos', 'shop.city', 'shop.state', 'customer', 'photos']);
        Emails::bookingRequested($booking);

        return response()->json([
            'data' => $this->present($booking, $me),
            'message' => "Request sent. {$shop->name} has up to ".Booking::ANSWER_WITHIN_HOURS.' hours to answer. We\'ll email you.',
        ], 201);
    }

    /** The customer's own requests, newest first. */
    public function mine(Request $request): JsonResponse
    {
        $me = $request->user();
        $page = Booking::where('customer_id', $me->id)
            ->with(['shop.photos', 'shop.city', 'shop.state', 'shop.user', 'customer', 'photos'])
            ->latest()
            ->paginate(20);

        return response()->json([
            'data' => collect($page->items())->map(fn (Booking $b) => $this->present($b, $me))->values(),
            'meta' => ['page' => $page->currentPage(), 'lastPage' => $page->lastPage()],
        ]);
    }

    /** Requests to the signed-in artisan: new (waiting for an answer), upcoming (accepted), past. */
    public function incoming(Request $request): JsonResponse
    {
        $me = $request->user();
        $shop = $me->shop()->first();
        abort_unless($shop && $shop->isArtisan(), 404);

        $tab = in_array($request->query('status'), ['new', 'upcoming', 'past'], true) ? $request->query('status') : 'new';
        $page = Booking::where('shop_id', $shop->id)
            ->when($tab === 'new', fn ($q) => $q->where('status', Booking::REQUESTED)->orderBy('expires_at'))
            ->when($tab === 'upcoming', fn ($q) => $q->where('status', Booking::ACCEPTED)->orderBy('wanted_at'))
            ->when($tab === 'past', fn ($q) => $q->whereNotIn('status', Booking::OPEN)->latest())
            ->with(['shop.photos', 'shop.city', 'shop.state', 'shop.user', 'customer', 'photos'])
            ->paginate(20);

        $counts = Booking::where('shop_id', $shop->id)->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');

        return response()->json([
            'data' => collect($page->items())->map(fn (Booking $b) => $this->present($b, $me))->values(),
            'meta' => [
                'page' => $page->currentPage(),
                'lastPage' => $page->lastPage(),
                'counts' => [
                    'new' => (int) ($counts[Booking::REQUESTED] ?? 0),
                    'upcoming' => (int) ($counts[Booking::ACCEPTED] ?? 0),
                ],
            ],
        ]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $me = $request->user();

        return response()->json(['data' => $this->present($this->findFor($me, $id), $me)]);
    }

    public function accept(Request $request, string $id): JsonResponse
    {
        $me = $request->user();
        $booking = $this->findFor($me, $id);
        abort_unless($booking->shop->user_id === $me->id, 403, 'Only the artisan can accept this request.');
        $this->ensureWaiting($booking);

        $data = $request->validate(['reply' => ['nullable', 'string', 'max:1000']]);
        $booking->forceFill([
            'status' => Booking::ACCEPTED,
            'reply' => isset($data['reply']) && trim($data['reply']) !== '' ? trim($data['reply']) : null,
            'responded_at' => now(),
        ])->save();
        Emails::bookingAccepted($booking);

        return response()->json(['data' => $this->present($booking, $me), 'message' => 'Accepted. We\'ve let '.$booking->customer->name.' know.']);
    }

    public function decline(Request $request, string $id): JsonResponse
    {
        $me = $request->user();
        $booking = $this->findFor($me, $id);
        abort_unless($booking->shop->user_id === $me->id, 403, 'Only the artisan can decline this request.');
        $this->ensureWaiting($booking);

        $data = $request->validate(
            ['reply' => ['required', 'string', 'min:5', 'max:1000']],
            ['reply.required' => 'Tell them why, so they can find someone else.', 'reply.min' => 'Tell them why, so they can find someone else.'],
        );
        $booking->forceFill(['status' => Booking::DECLINED, 'reply' => trim($data['reply']), 'responded_at' => now()])->save();
        Emails::bookingDeclined($booking);

        return response()->json(['data' => $this->present($booking, $me), 'message' => 'Declined. We\'ve let '.$booking->customer->name.' know.']);
    }

    public function cancel(Request $request, string $id): JsonResponse
    {
        $me = $request->user();
        $booking = $this->findFor($me, $id);
        abort_unless($booking->customer_id === $me->id, 403, 'Only the customer can cancel this request.');
        abort_unless(in_array($booking->status, Booking::OPEN, true), 409, 'This request is already closed.');

        $data = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);
        $wasAccepted = $booking->status === Booking::ACCEPTED;
        $booking->forceFill(['status' => Booking::CANCELLED, 'cancelled_at' => now()])->save();
        Emails::bookingCancelled($booking, $wasAccepted, isset($data['reason']) ? trim($data['reason']) : null);

        return response()->json(['data' => $this->present($booking, $me), 'message' => 'Request cancelled.']);
    }

    /* -------------------------------- helpers -------------------------------- */

    /** A live artisan business that can take bookings. */
    private function bookableShop(string $slug): Shop
    {
        $shop = Shop::query()->live()->where('slug', $slug)->with(['photos', 'city', 'state', 'user'])->first();
        abort_unless($shop && $shop->isArtisan() && $shop->trade, 404, 'This artisan is not taking bookings right now.');

        return $shop;
    }

    /** The booking, if the signed-in person is its customer or its artisan. */
    private function findFor(User $me, string $id): Booking
    {
        $booking = Booking::with(['shop.photos', 'shop.city', 'shop.state', 'shop.user', 'customer', 'photos'])->find($id);
        abort_unless($booking && ($booking->customer_id === $me->id || $booking->shop?->user_id === $me->id), 404);

        return $booking;
    }

    private function ensureWaiting(Booking $booking): void
    {
        abort_unless($booking->status === Booking::REQUESTED, 409, 'This request has already been answered or closed.');
        abort_if($booking->expires_at?->isPast(), 409, 'This request has expired. The customer can send a new one.');
    }

    private function present(Booking $b, User $me): array
    {
        $isArtisan = $b->shop?->user_id === $me->id;
        $shop = $b->shop;
        $customer = $b->customer;
        $waiting = $b->status === Booking::REQUESTED && ! $b->expires_at?->isPast();

        return [
            'id' => $b->id,
            'reference' => $b->reference,
            'status' => $b->status,
            'trade' => ['slug' => $b->trade, 'name' => $b->tradeName()],
            'mode' => $b->mode,
            'details' => $b->details ?? [],
            'note' => $b->note,
            'whenType' => $b->when_type,
            // Local time in Lagos, as the customer chose it ("2026-11-21T14:30").
            'wantedAt' => $b->wanted_at?->copy()->setTimezone('Africa/Lagos')->format($b->when_type === 'datetime' ? 'Y-m-d\TH:i' : 'Y-m-d'),
            'address' => $b->address,
            'landmark' => $b->landmark,
            'reply' => $b->reply,
            'photos' => $b->photos->map(fn ($p) => ['url' => $p->url(), 'width' => $p->width, 'height' => $p->height])->values(),
            'createdAt' => $b->created_at?->toIso8601String(),
            'expiresAt' => $b->expires_at?->toIso8601String(),
            'respondedAt' => $b->responded_at?->toIso8601String(),
            'viewer' => $isArtisan ? 'artisan' : 'customer',
            'shop' => [
                'slug' => $shop?->slug,
                'name' => $shop?->name,
                'coverUrl' => ($shop?->photos->firstWhere('is_cover', true) ?? $shop?->photos->first())?->url(),
                'place' => trim(($shop?->city?->name ?? '').', '.($shop?->state?->name ?? ''), ', '),
                // Where to go for "you go to them" / "drop off", once they've accepted.
                'address' => $b->status === Booking::ACCEPTED && $b->mode !== 'home' ? $shop?->address : null,
            ],
            'customer' => [
                'id' => $customer?->id,
                'name' => $customer?->name,
                'avatarUrl' => $customer?->avatar_url,
                'isVerified' => (bool) $customer?->isVerified(),
            ],
            'can' => [
                'accept' => $isArtisan && $waiting,
                'decline' => $isArtisan && $waiting,
                'cancel' => ! $isArtisan && in_array($b->status, Booking::OPEN, true),
            ],
        ];
    }
}
