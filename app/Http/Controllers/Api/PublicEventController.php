<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\EventOrder;
use App\Models\EventPage;
use App\Models\EventRegistration;
use App\Services\EventConfirmation;
use App\Services\Payments\EventTicketPayments;
use App\Services\Payments\PaymentUnavailable;
use App\Services\Payments\Paystack;
use App\Support\EventQuestions;
use App\Support\Phone;
use App\Support\Seating;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** What a visitor with the link can do: see the page, register and open their ticket. No account needed. */
class PublicEventController extends Controller
{
    public function short(string $code): JsonResponse
    {
        $event = EventPage::query()->where('short_code', strtolower($code))->where('status', '!=', 'draft')->live()->firstOrFail();

        return response()->json(['slug' => $event->slug]);
    }

    /**
     * GET /api/signup-cards?slugs=a,b  The events and forms a website shows, in the order asked for, while they still take people.
     * GET /api/signup-cards?site=name  Every upcoming event of that website's owner, soonest first.
     */
    public function cards(Request $request): JsonResponse
    {
        if (is_string($request->query('site'))) {
            return $this->upcoming($request->query('site'));
        }

        $asked = is_string($request->query('slugs')) ? $request->query('slugs') : '';
        $slugs = array_slice(array_values(array_unique(array_filter(explode(',', $asked), fn (string $s) => preg_match('/^[a-z0-9-]{3,90}$/', $s) === 1))), 0, 12);
        if ($slugs === []) {
            return response()->json(['data' => []]);
        }

        $found = EventPage::query()->with('tickets')->whereIn('slug', $slugs)->where('status', 'open')->where('kind', '!=', 'flyer')->live()->get()->keyBy('slug');
        $cards = collect($slugs)->map(fn (string $s) => $found->get($s))->filter(fn (?EventPage $e) => $e !== null && ! $e->isOver())->map(fn (EventPage $e) => $e->publicData())->values();

        return response()->json(['data' => $cards])->header('Cache-Control', 'public, max-age=60');
    }

    private function upcoming(string $name): JsonResponse
    {
        $site = preg_match('/^[a-z0-9-]{3,90}$/', $name) === 1 ? \App\Models\Site::query()->with('shop')->where('name', $name)->first() : null;
        $owner = $site?->user_id ?? $site?->shop?->user_id;

        // Only what anyone with the event's link could already see: open events that aren't over.
        $cards = $owner === null ? collect() : EventPage::query()->with('tickets')->where('user_id', $owner)->where('kind', 'event')->where('status', 'open')->live()
            ->orderByRaw('starts_at is null')->orderBy('starts_at')->orderBy('id')->limit(100)->get()
            ->reject(fn (EventPage $e) => $e->isOver())->take(12)->map(fn (EventPage $e) => $e->publicData())->values();

        return response()->json(['data' => $cards])->header('Cache-Control', 'public, max-age=60');
    }

    public function show(string $slug): JsonResponse
    {
        return response()->json(['data' => $this->find($slug)->publicData()]);
    }

    /** POST /api/events/{slug}/register { ticket_id?, name?, email?, phone?, answers{}, wants_updates?, website (must stay empty) } */
    public function register(Request $request, string $slug): JsonResponse
    {
        $event = $this->find($slug);
        abort_if($event->kind === 'flyer', 404);
        if (is_array($request->input('others'))) {
            $request->merge(['others' => array_map(fn ($o) => is_string($o) ? ['name' => $o] : $o, $request->input('others'))]);
        }

        $data = $request->validate([
            'ticket_id' => ['nullable', 'integer'],
            'name' => [$event->kind === 'event' ? 'required' : 'nullable', 'string', 'min:2', 'max:80'],
            'email' => ['nullable', 'email', 'max:160'],
            'phone' => ['nullable', 'string', 'max:30'],
            'answers' => ['nullable', 'array', 'max:30'],
            'wants_updates' => ['nullable', 'boolean'],
            'website' => ['nullable', 'string', 'max:200'],
            'table_guests' => ['nullable', 'array', 'max:49'],
            'table_guests.*' => ['nullable', 'string', 'max:80', 'not_regex:~://|www\\.~i'],
            'others' => ['nullable', 'array', 'max:19'],
            'others.*.name' => ['required', 'string', 'min:2', 'max:80', 'not_regex:~://|www\\.~i'],
            'others.*.email' => ['nullable', 'email', 'max:160'],
            'others.*.phone' => ['nullable', 'string', 'max:30'],
            'others.*.answers' => ['nullable', 'array', 'max:30'],
        ], ['name.required' => 'Tell us your name.', 'others.*.name.required' => 'Give the name of each person.', 'others.*.name.min' => 'Give the name of each person.', 'others.*.email.email' => 'Check the email address of each person.', 'others.max' => 'That is too many people for one booking.']);

        // Bots fill the hidden "website" field: accept quietly, keep nothing.
        if (! empty($data['website'])) {
            return response()->json(['message' => 'Thank you.'], 201);
        }

        $phone = null;
        if (filled($data['phone'] ?? null)) {
            $phone = Phone::normalize($data['phone']);
            if ($phone === null) {
                throw ValidationException::withMessages(['phone' => 'Enter a Nigerian mobile number, like 0803 123 4567.']);
            }
        }
        $email = filled($data['email'] ?? null) ? Str::lower(trim($data['email'])) : null;
        if ($event->kind === 'event' && ! $phone && ! $email) {
            throw ValidationException::withMessages(['phone' => 'Give a phone number or an email address.']);
        }

        $answers = EventQuestions::answers($event->questions ?? [], $data['answers'] ?? []);

        if ($event->one_per_person) {
            // A form may ask for these as its own questions.
            foreach ($event->questions ?? [] as $q) {
                $given = $answers[$q['id']] ?? null;
                if (! is_string($given)) {
                    continue;
                }
                if ($q['type'] === 'email' && ! $email) {
                    $email = Str::lower($given);
                }
                if ($q['type'] === 'phone' && ! $phone) {
                    $phone = Phone::normalize($given) ?? Str::limit(preg_replace('/\D/', '', $given), 20, '');
                }
            }
            if (! $email && ! $phone) {
                throw ValidationException::withMessages(['phone' => 'Give a phone number or an email address.']);
            }
        }

        // Other people this person is registering or paying for.
        $others = $event->kind === 'event' ? array_values($data['others'] ?? []) : [];
        if ($others && $event->one_per_person) {
            throw ValidationException::withMessages(['others' => 'This event allows one ticket per person.']);
        }
        $most = (int) ($event->max_per_booking ?? 1);
        if (count($others) >= $most) {
            throw ValidationException::withMessages(['others' => $most === 1 ? 'This event allows one ticket per booking.' : "You can book up to {$most} tickets at once."]);
        }
        $others = array_map(fn ($o) => $this->person($event, $o), $others);
        $data['others'] = $others;

        $chosen = $event->tickets->firstWhere('id', (int) ($data['ticket_id'] ?? 0));
        // A whole table: one payment, a ticket for every seat.
        if ($chosen?->wholeTable()) {
            $others = Seating::guests((string) ($data['name'] ?? ''), (int) $chosen->seat_plan['per_table'], array_values($data['table_guests'] ?? []));
            $data['others'] = $others;
        }
        // A busy sale: wait for your turn.
        if ($wait = \App\Support\Line::guard($request, $event->slug)) {
            return $wait;
        }
        if ($chosen && $chosen->price_naira > 0) {
            return $this->buy($event, $chosen->id, $data, $email, $phone, $answers);
        }

        $registration = DB::transaction(function () use ($event, $data, $email, $phone, $answers, $others) {
            // Lock the page so the last place can't be given to two people at once.
            $locked = EventPage::query()->lockForUpdate()->findOrFail($event->id);
            abort_if($locked->closedReason() !== null, 422, (string) $locked->closedReason());

            $ticket = null;
            $tickets = $locked->tickets()->get();
            if ($tickets->isNotEmpty()) {
                $ticket = $tickets->firstWhere('id', (int) ($data['ticket_id'] ?? 0));
                if (! $ticket) {
                    throw ValidationException::withMessages(['ticket_id' => $locked->kind === 'form' ? 'Choose what you are paying for.' : 'Choose a ticket.']);
                }
                abort_if($ticket->price_naira > 0, 422, 'That ticket has to be paid for.');
                abort_if($ticket->capacity !== null && $ticket->registrations_count + EventOrder::held($locked->id, $ticket->id) + count($others) >= $ticket->capacity, 422, $others ? 'There aren’t enough tickets left for everyone.' : 'Those tickets have all been taken.');
            }
            abort_if($locked->capacity !== null && $locked->registrations_count + EventOrder::held($locked->id) + count($others) >= $locked->capacity, 422, $others ? 'There aren’t enough places left for everyone.' : 'All places have been taken.');

            if (($locked->kind === 'event' || $locked->one_per_person) && $locked->alreadyHas($email, $phone)) {
                throw ValidationException::withMessages(['phone' => $locked->kind === 'form'
                    ? 'This form has already been filled with that phone number or email.'
                    : 'This phone number or email is already registered for this event.']);
            }

            $registration = new EventRegistration([
                'event_ticket_type_id' => $ticket?->id,
                'name' => filled($data['name'] ?? null) ? trim($data['name']) : null,
                'email' => $email,
                'phone' => $phone,
                'answers' => $answers,
                'wants_updates' => (bool) ($data['wants_updates'] ?? false),
            ]);
            $registration->event_page_id = $locked->id;
            $registration->code = EventRegistration::newCode();
            $registration->save();

            foreach ($others as $person) {
                $extra = new EventRegistration(['event_ticket_type_id' => $ticket?->id, 'wants_updates' => false] + $person);
                $extra->event_page_id = $locked->id;
                $extra->code = EventRegistration::newCode();
                $extra->booked_with = $registration->id;
                $extra->save();
            }

            $locked->increment('registrations_count', 1 + count($others));
            $ticket?->increment('registrations_count', 1 + count($others));
            if ($ticket) {
                Seating::give($ticket, $registration);
            }

            return $registration;
        });

        if ($event->send_email) {
            // A form may collect the address as one of its own questions.
            $asked = $event->kind === 'form' ? collect($event->questions ?? [])->firstWhere('type', 'email') : null;
            $to = $email ?? ($asked ? ($answers[$asked['id']] ?? null) : null);
            if (is_string($to) && filter_var($to, FILTER_VALIDATE_EMAIL)) {
                EventConfirmation::send($event, $registration, Str::lower($to));
            }
        }

        if ($event->send_email) {
            EventConfirmation::sendToOthers($event, $registration);
        }

        return response()->json(['message' => 'You’re registered.', 'data' => $this->ticket($registration)], 201);
    }

    /** One extra person, with only what the organiser asks for. */
    private function person(EventPage $event, array $given): array
    {
        $fields = $event->groupFields();
        $name = trim((string) $given['name']);
        $email = $fields['email'] !== 'off' && filled($given['email'] ?? null) ? Str::lower(trim($given['email'])) : null;
        $phone = null;
        if ($fields['phone'] !== 'off' && filled($given['phone'] ?? null)) {
            $phone = Phone::normalize($given['phone']);
            if ($phone === null) {
                throw ValidationException::withMessages(['others' => "{$name}: enter a Nigerian mobile number, like 0803 123 4567."]);
            }
        }
        if ($fields['email'] === 'required' && ! $email) {
            throw ValidationException::withMessages(['others' => "Give an email address for {$name}."]);
        }
        if ($fields['phone'] === 'required' && ! $phone) {
            throw ValidationException::withMessages(['others' => "Give a phone number for {$name}."]);
        }
        $answers = [];
        if ($fields['questions']) {
            try {
                $answers = EventQuestions::answers($event->questions ?? [], $given['answers'] ?? []);
            } catch (ValidationException $e) {
                throw ValidationException::withMessages(['others' => "{$name}: ".collect($e->errors())->flatten()->first()]);
            }
        }

        return ['name' => $name, 'email' => $email, 'phone' => $phone, 'answers' => $answers];
    }

    /** A paid ticket: keep a seat and send the buyer to Paystack. The ticket is made when the money is confirmed. */
    private function buy(EventPage $event, int $ticketId, array $data, ?string $email, ?string $phone, array $answers): JsonResponse
    {
        if (blank($data['name'] ?? null)) {
            throw ValidationException::withMessages(['name' => 'Tell us your name.']);
        }
        if (! $email) {
            throw ValidationException::withMessages(['email' => 'Give your email address, to pay and get your receipt.']);
        }
        abort_unless(Paystack::enabled(), 503, 'Online payments are not switched on yet. Please try again later.');

        $order = DB::transaction(function () use ($event, $ticketId, $data, $email, $phone, $answers) {
            $locked = EventPage::query()->lockForUpdate()->findOrFail($event->id);
            abort_if($locked->closedReason() !== null, 422, (string) $locked->closedReason());
            $ticket = $locked->tickets()->whereKey($ticketId)->firstOrFail();
            if ($locked->one_per_person && $locked->alreadyHas($email, $phone)) {
                throw ValidationException::withMessages(['email' => 'This email or phone number already has '.($locked->kind === 'form' ? 'a response' : 'a ticket').' here, so you have not been charged.']);
            }
            $more = count($data['others']);
            abort_if($locked->capacity !== null && $locked->registrations_count + EventOrder::held($locked->id) + $more >= $locked->capacity, 422, $more ? 'There aren’t enough places left for everyone.' : 'All places have been taken.');
            abort_if($ticket->capacity !== null && $ticket->registrations_count + EventOrder::held($locked->id, $ticket->id) + $more >= $ticket->capacity, 422, $more ? 'There aren’t enough tickets left for everyone.' : 'Those tickets have all been taken.');

            return EventOrder::create([
                'event_page_id' => $locked->id,
                'event_ticket_type_id' => $ticket->id,
                'name' => trim((string) $data['name']),
                'email' => $email,
                'phone' => $phone,
                'answers' => $answers,
                'wants_updates' => (bool) ($data['wants_updates'] ?? false),
                'reference' => 'EV-'.Str::upper(Str::random(12)),
                'amount' => $ticket->price_naira * 100 * ($ticket->wholeTable() ? 1 : 1 + $more),
                'quantity' => 1 + $more,
                'people' => $data['others'],
                'refund_days' => $locked->refunds ? $locked->refund_days : null,
                'status' => EventOrder::PENDING,
            ]);
        });

        try {
            $started = app(EventTicketPayments::class)->start($order, $event);
        } catch (PaymentUnavailable $e) {
            report($e);

            return response()->json(['message' => 'We could not reach the payment service. Please try again in a moment.'], 503);
        }

        return response()->json(['pay_url' => $started['url'], 'reference' => $order->reference], 201);
    }

    /** POST /api/events/{slug}/orders/{reference}/check : the buyer is back from paying. */
    public function checkOrder(string $slug, string $reference, EventTicketPayments $payments): JsonResponse
    {
        $event = $this->find($slug);
        $order = EventOrder::query()->where('event_page_id', $event->id)->where('reference', $reference)->firstOrFail();
        $order = $payments->sync($order);

        return response()->json([
            'status' => $order->status,
            'data' => $order->status === EventOrder::PAID && $order->registration ? $this->ticket($order->registration) : null,
        ]);
    }

    /**
     * POST /api/events/{slug}/flyer-made : counts a saved or shared flyer. No photo is ever sent. Someone who
     * hasn't registered is listed for the organiser by name, with a phone or email if they chose to give one.
     */
    public function flyerMade(Request $request, string $slug): JsonResponse
    {
        $event = $this->find($slug);
        abort_unless($event->flyer_on, 404);
        $data = $request->validate([
            'name' => ['nullable', 'string', 'max:80'],
            'contact' => ['nullable', 'string', 'max:160'],
            'registered' => ['nullable', 'boolean'],
        ]);
        EventPage::query()->whereKey($event->id)->increment('flyers_made');

        $name = trim((string) ($data['name'] ?? ''));
        if (mb_strlen($name) >= 2 && empty($data['registered'])) {
            $this->keepFlyerGuest($event, $name, trim((string) ($data['contact'] ?? '')));
        }

        return response()->json(['message' => 'Counted.']);
    }

    private function keepFlyerGuest(EventPage $event, string $name, string $contact): void
    {
        $email = str_contains($contact, '@') && filter_var($contact, FILTER_VALIDATE_EMAIL) ? Str::lower($contact) : null;
        // Something that is neither is left out rather than stopping the flyer.
        $phone = ! $email && $contact !== '' ? Phone::normalize($contact) : null;

        // Already on the guest list.
        if (($email && $event->registrations()->where('email', $email)->exists()) || ($phone && $event->registrations()->where('phone', $phone)->exists())) {
            return;
        }

        $guests = fn () => DB::table('event_flyer_guests')->where('event_page_id', $event->id);
        $same = $guests()->where('name', $name)
            ->when($email, fn ($q) => $q->where('email', $email))
            ->when($phone, fn ($q) => $q->where('phone', $phone))
            ->first();
        if ($same) {
            $guests()->where('id', $same->id)->update(['times' => $same->times + 1, 'updated_at' => now()]);
        } elseif ($guests()->count() < 10000) {
            DB::table('event_flyer_guests')->insert([
                'event_page_id' => $event->id, 'name' => $name, 'email' => $email, 'phone' => $phone,
                'times' => 1, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    /** GET /api/events/{slug}/tickets/{code} : the person's own ticket. The code is the key. */
    public function showTicket(string $slug, string $code): JsonResponse
    {
        $event = $this->find($slug);
        $registration = EventRegistration::query()->where('event_page_id', $event->id)->where('code', Str::upper($code))->firstOrFail();

        return response()->json(['data' => $this->ticket($registration), 'event' => $event->publicData()]);
    }

    private function ticket(EventRegistration $r): array
    {
        // What was paid for the whole booking, shared between its people.
        $order = EventOrder::query()->where('event_registration_id', $r->booked_with ?? $r->id)->where('status', EventOrder::PAID)->first();
        // Only the person who booked sees the others' tickets.
        $others = $r->booked_with ? collect() : EventRegistration::query()->where('booked_with', $r->id)->orderBy('id')->get(['name', 'code', 'seat_label']);

        return [
            'others' => $others->map(fn ($o) => ['name' => $o->name, 'code' => $o->code, 'seat' => $o->seat_label])->all(),
            'seat' => $r->seat_label,
            // The secret the phone makes its changing code with.
            'live' => $r->event?->live_tickets ? ['id' => $r->id, 'secret' => \App\Support\LiveCode::secret($r), 'every' => \App\Support\LiveCode::EVERY, 'now' => now()->getTimestamp()] : null,
            'table_guest' => $order !== null && $r->booked_with !== null && (bool) $r->ticket?->wholeTable(),
            'group' => $r->booked_with !== null || $others->isNotEmpty(),
            'code' => $r->code,
            'name' => $r->name,
            'ticket' => $r->ticket?->name,
            // What this person actually paid, whatever the price is now.
            'paid_naira' => ! $order ? 0 : ($r->ticket?->wholeTable()
                ? ($r->booked_with ? 0 : intdiv((int) $order->amount, 100))
                : intdiv((int) $order->amount, 100 * max(1, (int) $order->quantity))),
            'checked_in' => $r->checked_in_at !== null,
            'cancelled' => $r->cancelled_at !== null,
            'refund' => $r->event ? \App\Services\Payments\EventRefunds::forBuyer($r, $r->event) : null,
            'join_url' => $r->event?->is_online ? $r->event->join_url : null,
            'after' => [
                'message' => $r->event?->thanks_message,
                'url' => $r->event?->redirect_url,
                'label' => $r->event?->redirect_label,
            ],
        ];
    }

    private function find(string $slug): EventPage
    {
        return EventPage::query()->with('tickets')
            ->where('slug', $slug)->where('status', '!=', 'draft')->live()
            ->firstOrFail();
    }
}
