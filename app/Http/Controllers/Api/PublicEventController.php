<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\EventPage;
use App\Models\EventRegistration;
use App\Support\EventQuestions;
use App\Support\Phone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** What a visitor with the link can do: see the page, register and open their ticket. No account needed. */
class PublicEventController extends Controller
{
    public function show(string $slug): JsonResponse
    {
        return response()->json(['data' => $this->find($slug)->publicData()]);
    }

    /** POST /api/events/{slug}/register { ticket_id?, name?, email?, phone?, answers{}, wants_updates?, website (must stay empty) } */
    public function register(Request $request, string $slug): JsonResponse
    {
        $event = $this->find($slug);

        $data = $request->validate([
            'ticket_id' => ['nullable', 'integer'],
            'name' => [$event->kind === 'event' ? 'required' : 'nullable', 'string', 'min:2', 'max:80'],
            'email' => ['nullable', 'email', 'max:160'],
            'phone' => ['nullable', 'string', 'max:30'],
            'answers' => ['nullable', 'array', 'max:30'],
            'wants_updates' => ['nullable', 'boolean'],
            'website' => ['nullable', 'string', 'max:200'],
        ], ['name.required' => 'Tell us your name.']);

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

        $registration = DB::transaction(function () use ($event, $data, $email, $phone, $answers) {
            // Lock the page so the last place can't be given to two people at once.
            $locked = EventPage::query()->lockForUpdate()->findOrFail($event->id);
            abort_if($locked->closedReason() !== null, 422, (string) $locked->closedReason());

            $ticket = null;
            $tickets = $locked->tickets()->get();
            if ($tickets->isNotEmpty()) {
                $ticket = $tickets->firstWhere('id', (int) ($data['ticket_id'] ?? 0));
                if (! $ticket) {
                    throw ValidationException::withMessages(['ticket_id' => 'Choose a ticket.']);
                }
                abort_if($ticket->price_naira > 0, 422, 'Paid tickets are coming soon.');
                abort_if($ticket->capacity !== null && $ticket->registrations_count >= $ticket->capacity, 422, 'Those tickets have all been taken.');
            }

            if ($locked->kind === 'event') {
                $already = $locked->registrations()->where(function ($q) use ($email, $phone) {
                    if ($email) {
                        $q->orWhere('email', $email);
                    }
                    if ($phone) {
                        $q->orWhere('phone', $phone);
                    }
                })->exists();
                if ($already) {
                    throw ValidationException::withMessages(['phone' => 'This phone number or email is already registered for this event.']);
                }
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

            $locked->increment('registrations_count');
            $ticket?->increment('registrations_count');

            return $registration;
        });

        return response()->json(['message' => 'You’re registered.', 'data' => $this->ticket($registration)], 201);
    }

    /** POST /api/events/{slug}/flyer-made : counts a saved or shared flyer. No photo or name is sent. */
    public function flyerMade(string $slug): JsonResponse
    {
        $event = $this->find($slug);
        abort_unless($event->flyer_on, 404);
        EventPage::query()->whereKey($event->id)->increment('flyers_made');

        return response()->json(['message' => 'Counted.']);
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
        return [
            'code' => $r->code,
            'name' => $r->name,
            'ticket' => $r->ticket?->name,
            'checked_in' => $r->checked_in_at !== null,
        ];
    }

    private function find(string $slug): EventPage
    {
        return EventPage::query()->with('tickets')
            ->where('slug', $slug)->where('status', '!=', 'draft')->whereNull('suspended_at')
            ->firstOrFail();
    }
}
