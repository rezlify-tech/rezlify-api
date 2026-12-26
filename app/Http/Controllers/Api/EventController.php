<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\EventOrder;
use App\Models\EventPage;
use App\Models\EventRegistration;
use App\Support\EventQuestions;
use App\Support\ImageStore;
use App\Support\Seating;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** The organiser's side of free forms and event pages: /api/me/events. */
class EventController extends Controller
{
    private const PER_PERSON = 100;

    public function index(Request $request): JsonResponse
    {
        $events = EventPage::query()->where('user_id', $request->user()->id)->with('tickets')->latest()->get();

        return response()->json(['data' => $events->map->ownerData()]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return response()->json(['data' => $this->mine($request, $id)->ownerData()]);
    }

    public function store(Request $request): JsonResponse
    {
        abort_if(EventPage::query()->where('user_id', $request->user()->id)->count() >= self::PER_PERSON, 422, 'You have reached 100 forms and events. Delete an old draft first.');

        $data = $this->validated($request, null);

        $event = DB::transaction(function () use ($request, $data) {
            $event = new EventPage(collect($data)->except('tickets')->all());
            // A form doesn't ask for an email address unless its owner wants one sent.
            if ($event->kind === 'form' && ! array_key_exists('send_email', $data)) {
                $event->send_email = false;
            }
            // A flyer on its own is always on.
            if ($event->kind === 'flyer') {
                $event->flyer_on = true;
            }
            // Only events have a door.
            if ($event->kind !== 'event') {
                $event->live_tickets = false;
            }
            $event->user_id = $request->user()->id;
            $event->slug = $this->newSlug($data['title']);
            $event->save();
            $this->syncTickets($event, $data['tickets'] ?? []);

            return $event;
        });

        return response()->json(['data' => $event->refresh()->load('tickets')->ownerData()], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $event = $this->mine($request, $id);
        $data = $this->validated($request, $event);
        if ($event->kind !== 'event') {
            unset($data['live_tickets']);
        }
        // Pictures already saved would be turned away at the door.
        if (! empty($data['live_tickets']) && ! $event->live_tickets && ($event->registrations()->whereNull('cancelled_at')->exists()
            || EventOrder::query()->where('event_page_id', $event->id)->where('status', EventOrder::PENDING)->where('created_at', '>', now()->subMinutes(EventOrder::HOLD_MINUTES))->exists())) {
            throw ValidationException::withMessages(['live_tickets' => 'People already hold tickets, so live tickets can’t be turned on for this event now.']);
        }

        DB::transaction(function () use ($event, $data) {
            $event->fill(collect($data)->except('tickets')->all())->save();
            if (array_key_exists('tickets', $data)) {
                $this->syncTickets($event, $data['tickets'] ?? []);
            }
        });

        return response()->json(['data' => $event->refresh()->load('tickets')->ownerData()]);
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $event = $this->mine($request, $id);
        abort_if($event->registrations()->exists(), 422, 'People have registered, so this can’t be deleted. Close registration instead.');
        abort_if(EventOrder::query()->where('event_page_id', $event->id)->whereIn('status', [EventOrder::PENDING, EventOrder::PAID, EventOrder::REFUND_DUE, EventOrder::REFUNDED])->exists(), 422, 'Money has been paid for this event, so it can’t be deleted. Close registration instead.');
        $event->delete();

        return response()->json(['message' => 'Deleted.']);
    }

    /** "Host again": the same page, questions and tickets, with no dates and nobody registered. */
    public function duplicate(Request $request, string $id): JsonResponse
    {
        $old = $this->mine($request, $id);
        abort_if(EventPage::query()->where('user_id', $request->user()->id)->count() >= self::PER_PERSON, 422, 'You have reached 100 forms and events. Delete an old draft first.');

        $copy = DB::transaction(function () use ($old) {
            $copy = $old->replicate(['slug', 'starts_at', 'ends_at', 'closes_at', 'status', 'registrations_count', 'suspended_at', 'refunded_all_at', 'door_token', 'flyers_made', 'short_code', 'flyer_clean_at']);
            $copy->slug = $this->newSlug($old->title);
            $copy->status = 'draft';
            $copy->registrations_count = 0;
            $copy->flyers_made = 0;
            // A suspended page stays suspended in its copy.
            $copy->suspended_at = $old->suspended_at;
            $copy->save();
            foreach ($old->tickets as $ticket) {
                $copy->tickets()->create($ticket->only(['name', 'price_naira', 'capacity', 'position', 'seating', 'seat_plan']));
            }

            return $copy;
        });

        return response()->json(['data' => $copy->refresh()->load('tickets')->ownerData()], 201);
    }

    /** POST /api/me/events/{id}/images { kind: banner|logo, photo } */
    public function image(Request $request, string $id): JsonResponse
    {
        $event = $this->mine($request, $id);
        $data = $request->validate([
            'kind' => ['required', Rule::in(['banner', 'logo'])],
            'photo' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:8192'],
        ]);

        $saved = ImageStore::store($request->file('photo'), "events/{$event->id}", $data['kind'] === 'logo' ? 600 : 1600);
        $event->{$data['kind'].'_path'} = $saved['path'];
        $event->save();

        return response()->json(['data' => $event->load('tickets')->ownerData()]);
    }

    /** DELETE /api/me/events/{id}/images/{kind} */
    public function removeImage(Request $request, string $id, string $kind): JsonResponse
    {
        $event = $this->mine($request, $id);
        abort_unless(in_array($kind, ['banner', 'logo'], true), 404);
        // The file stays in storage, because a copy of this page may still be using it.
        $event->{$kind.'_path'} = null;
        $event->save();

        return response()->json(['data' => $event->load('tickets')->ownerData()]);
    }

    /** POST /api/me/events/{id}/flyer { photo } : the organiser's or designer's artwork. */
    public function flyerArt(Request $request, string $id): JsonResponse
    {
        $event = $this->mine($request, $id);
        $request->validate(['photo' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:8192']]);

        $event->flyer_path = ImageStore::store($request->file('photo'), "events/{$event->id}", 2160, 90)['path'];
        // New artwork needs the boxes placed again.
        $event->flyer_config = null;
        $event->save();

        return response()->json(['data' => $event->load('tickets')->ownerData()]);
    }

    /** DELETE /api/me/events/{id}/flyer : back to the ready-made flyer. */
    public function removeFlyerArt(Request $request, string $id): JsonResponse
    {
        $event = $this->mine($request, $id);
        $event->flyer_path = null;
        $event->flyer_config = null;
        $event->save();

        return response()->json(['data' => $event->load('tickets')->ownerData()]);
    }

    /** GET /api/me/events/{id}/registrations?search= */
    public function registrations(Request $request, string $id): JsonResponse
    {
        $event = $this->mine($request, $id);
        $search = trim((string) $request->query('search'));

        $page = $event->registrations()->with('ticket')
            ->when($search !== '', function ($query) use ($search) {
                $like = '%'.Str::lower(addcslashes(Str::limit($search, 60, ''), '%_\\')).'%';
                $query->where(fn ($q) => $q->whereRaw('lower(name) like ?', [$like])
                    ->orWhereRaw('lower(email) like ?', [$like])
                    ->orWhere('phone', 'like', $like)
                    ->orWhereRaw('lower(code) like ?', [$like]));
            })
            ->orderByDesc('id')->paginate(50);

        $orders = EventOrder::query()->whereIn('event_registration_id', collect($page->items())->pluck('id'))
            ->whereIn('status', [EventOrder::PAID, EventOrder::REFUND_DUE, EventOrder::REFUNDED])->with('payout')->get()->keyBy('event_registration_id');

        return response()->json([
            'data' => collect($page->items())->map(fn (EventRegistration $r) => $this->row($r) + ['payment' => $this->payment($orders->get($r->id))]),
            'total' => $page->total(),
            'page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'checked_in' => $event->registrations()->whereNotNull('checked_in_at')->count(),
        ]);
    }

    /** A spreadsheet of everyone who registered. */
    public function export(Request $request, string $id): StreamedResponse
    {
        $event = $this->mine($request, $id);
        $questions = $event->questions ?? [];

        return response()->streamDownload(function () use ($event, $questions) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            $head = array_merge(['Name', 'Email', 'Phone', 'Ticket', 'Seat', 'Code', 'Registered', 'Checked in', 'Wants updates', 'Refunded'], array_column($questions, 'label'));
            fputcsv($out, array_map([$this, 'cell'], $head));

            $event->registrations()->with('ticket')->chunkById(500, function ($rows) use ($out, $questions) {
                foreach ($rows as $r) {
                    $line = [$r->name, $r->email, $r->phone, $r->ticket?->name, $r->seat_label, $r->code,
                        $r->created_at?->timezone('Africa/Lagos')->format('Y-m-d H:i'),
                        $r->checked_in_at?->timezone('Africa/Lagos')->format('Y-m-d H:i'),
                        $r->wants_updates ? 'Yes' : 'No', $r->cancelled_at ? 'Yes' : 'No'];
                    foreach ($questions as $q) {
                        $answer = $r->answers[$q['id']] ?? '';
                        $line[] = is_array($answer) ? implode('; ', $answer) : $answer;
                    }
                    fputcsv($out, array_map([$this, 'cell'], $line));
                }
            });
            fclose($out);
        }, $event->slug.'-registrations.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** POST /api/me/events/{id}/checkin { code } : used at the door. */
    public function checkIn(Request $request, string $id): JsonResponse
    {
        $event = $this->mine($request, $id);
        $data = $request->validate(['code' => ['required', 'string', 'max:20']]);

        $registration = $event->registrations()->with('ticket')->where('code', Str::upper(trim($data['code'])))->first();
        abort_if($registration === null, 404, 'That ticket is not for this event.');
        abort_if($registration->cancelled_at !== null, 422, 'This ticket was refunded. Do not let them in.');

        // Only one of two phones scanning the same ticket gets "welcome".
        $first = EventRegistration::query()->whereKey($registration->id)->whereNull('checked_in_at')->whereNull('cancelled_at')->update(['checked_in_at' => now()]) === 1;

        return response()->json(['first_time' => $first, 'data' => $this->row($registration->refresh())]);
    }

    /** Keeps spreadsheet programs from running an answer as a formula. */
    private function cell(mixed $value): string
    {
        $value = (string) $value;

        return $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$value : $value;
    }

    private function row(EventRegistration $r): array
    {
        return [
            'id' => $r->id,
            'name' => $r->name,
            'email' => $r->email,
            'phone' => $r->phone,
            'ticket' => $r->ticket?->name,
            'seat' => $r->seat_label,
            'answers' => (object) ($r->answers ?? []),
            'code' => $r->code,
            'checked_in_at' => $r->checked_in_at?->toIso8601String(),
            'refunded' => $r->cancelled_at !== null,
            'created_at' => $r->created_at?->toIso8601String(),
        ];
    }

    /** What the organiser can see and do about one person's payment. */
    private function payment(?EventOrder $order): ?array
    {
        if (! $order) {
            return null;
        }
        $paid = $order->status === EventOrder::PAID;

        return [
            'id' => $order->id,
            'paid_naira' => (int) $order->amount / 100,
            'refund_naira' => ($order->refund_amount ?? \App\Services\Payments\EventRefunds::amount($order)) / 100,
            'refundable' => $paid && (! $order->event_payout_id || $order->payout?->status === \App\Models\EventPayout::FAILED),
            'state' => ! $paid ? 'refunded' : ($order->refund_declined_at ? 'declined' : ($order->refund_requested_at ? 'waiting' : 'paid')),
        ];
    }

    private function mine(Request $request, string $id): EventPage
    {
        return EventPage::query()->where('user_id', $request->user()->id)->with('tickets')->findOrFail($id);
    }

    /** GET /api/me/events/{id}/flyer-guests : people who made a flyer without registering. */
    public function flyerGuests(Request $request, string $id): JsonResponse
    {
        $event = $this->mine($request, $id);
        $guests = \Illuminate\Support\Facades\DB::table('event_flyer_guests')->where('event_page_id', $event->id);

        return response()->json([
            'total' => (clone $guests)->count(),
            'data' => $guests->orderByDesc('id')->limit(5000)->get()->map(fn ($g) => [
                'name' => $g->name,
                'phone' => $g->phone,
                'email' => $g->email,
                'times' => (int) $g->times,
                'created_at' => \Illuminate\Support\Carbon::parse($g->created_at)->toIso8601String(),
            ])->values(),
        ]);
    }

    private function newSlug(string $title): string
    {
        $base = Str::limit(Str::slug($title), 60, '') ?: 'event';
        do {
            $slug = trim($base, '-').'-'.Str::lower(Str::random(5));
        } while (EventPage::query()->where('slug', $slug)->exists());

        return $slug;
    }

    /** GET /api/me/short-link : can this short link be saved? */
    public function shortCheck(Request $request): \Illuminate\Http\JsonResponse
    {
        $code = strtolower(trim((string) $request->query('code')));
        $message = match (true) {
            strlen($code) < 3 => 'Use at least 3 letters or numbers.',
            strlen($code) > 40 => 'Keep it to 40 characters or fewer.',
            ! preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $code) => 'Use letters, numbers and single dashes only.',
            EventPage::query()->where('short_code', $code)->where('id', '!=', (string) $request->query('event'))->exists() => 'That short link is already taken.',
            default => null,
        };

        return response()->json(['available' => $message === null, 'message' => $message ?? 'This short link is free.']);
    }

    private function validated(Request $request, ?EventPage $event): array
    {
        $required = $event ? 'sometimes' : 'required';
        if (is_string($request->input('short_code'))) {
            $request->merge(['short_code' => strtolower(trim($request->input('short_code'))) ?: null]);
        }

        $data = $request->validate([
            'kind' => ['sometimes', Rule::in(EventPage::KINDS)],
            'title' => [$required, 'string', 'min:3', 'max:120'],
            'subtitle' => ['sometimes', 'nullable', 'string', 'max:160'],
            // No addresses or links in a name, and nobody poses as Rezlify's own staff.
            'sender_name' => ['sometimes', 'nullable', 'string', 'max:60', 'not_regex:~[@<>"\\r\\n]|://|rezlify.*(support|admin|security|billing|team)~i'],
            'reply_to' => ['sometimes', 'nullable', 'email', 'max:160'],
            'short_code' => ['sometimes', 'nullable', 'string', 'min:3', 'max:40', 'regex:/^[a-z0-9]+(-[a-z0-9]+)*$/', Rule::unique('event_pages', 'short_code')->ignore($event?->id)],
            'contact_phone' => ['sometimes', 'nullable', 'string', 'max:30'],
            'max_per_booking' => ['sometimes', 'integer', 'min:1', 'max:20'],
            'group_fields' => ['sometimes', 'array'],
            'group_fields.email' => ['sometimes', Rule::in(['off', 'optional', 'required'])],
            'group_fields.phone' => ['sometimes', Rule::in(['off', 'optional', 'required'])],
            'group_fields.questions' => ['sometimes', 'boolean'],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'venue' => ['sometimes', 'nullable', 'string', 'max:160'],
            'is_online' => ['sometimes', 'boolean'],
            'thanks_message' => ['sometimes', 'nullable', 'string', 'max:500'],
            'redirect_url' => ['sometimes', 'nullable', 'string', 'max:500', 'url:https'],
            'redirect_label' => ['sometimes', 'nullable', 'string', 'max:40'],
            'join_url' => ['sometimes', 'nullable', 'string', 'max:500', 'url:https'],
            'city' => ['sometimes', 'nullable', 'string', 'max:80'],
            'starts_at' => ['sometimes', 'nullable', 'date'],
            'ends_at' => ['sometimes', 'nullable', 'date'],
            'closes_at' => ['sometimes', 'nullable', 'date'],
            'capacity' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:1000000'],
            'design' => ['sometimes', Rule::in(EventPage::DESIGNS)],
            'theme' => ['sometimes', 'nullable', 'array'],
            'theme.accent' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'theme.dark' => ['nullable', 'boolean'],
            'theme.rounded' => ['nullable', 'boolean'],
            'theme.header' => ['nullable', 'boolean'],
            'theme.ticket' => ['nullable', Rule::in(['aurora', 'sky', 'wrapped', 'festival', 'pass', 'badge', 'date'])],
            'theme.tone' => ['nullable', Rule::in(['sunset', 'emerald', 'ocean', 'fire', 'night'])],
            'questions' => ['sometimes', 'nullable', 'array', 'max:30'],
            'flyer_on' => ['sometimes', 'boolean'],
            'send_email' => ['sometimes', 'boolean'],
            'live_tickets' => ['sometimes', 'boolean'],
            'one_per_person' => ['sometimes', 'boolean'],
            'refunds' => ['sometimes', 'boolean'],
            'refund_days' => ['sometimes', Rule::in([1, 3, 7])],
            'flyer_when' => ['sometimes', Rule::in(['after', 'both'])],
            'flyer_config' => ['sometimes', 'nullable', 'array'],
            'flyer_config.photo.x' => ['required_with:flyer_config', 'numeric', 'between:0,1'],
            'flyer_config.photo.y' => ['required_with:flyer_config', 'numeric', 'between:0,1'],
            'flyer_config.photo.w' => ['required_with:flyer_config', 'numeric', 'between:0.05,1'],
            'flyer_config.photo.shape' => ['required_with:flyer_config', Rule::in(['circle', 'square', 'rounded', 'portrait'])],
            'flyer_config.name.x' => ['required_with:flyer_config', 'numeric', 'between:0,1'],
            'flyer_config.name.y' => ['required_with:flyer_config', 'numeric', 'between:0,1'],
            'flyer_config.name.w' => ['required_with:flyer_config', 'numeric', 'between:0.05,1'],
            'flyer_config.name.h' => ['required_with:flyer_config', 'numeric', 'between:0.02,0.5'],
            'flyer_config.name.color' => ['required_with:flyer_config', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'flyer_config.name.align' => ['required_with:flyer_config', Rule::in(['left', 'center', 'right'])],
            'flyer_config.name.caps' => ['nullable', 'boolean'],
            'status' => ['sometimes', Rule::in(['draft', 'open', 'closed'])],
            'tickets' => ['sometimes', 'nullable', 'array', 'max:10'],
            'tickets.*.id' => ['nullable', 'integer'],
            'tickets.*.name' => ['required', 'string', 'max:60'],
            'tickets.*.price_naira' => ['nullable', 'integer', 'min:0', 'max:5000000'],
            'tickets.*.seating' => ['nullable', Rule::in(['open', 'seats', 'tables'])],
            'tickets.*.seat_plan' => ['nullable', 'array'],
            'tickets.*.seat_plan.section' => ['nullable', 'string', 'max:20'],
            'tickets.*.seat_plan.rows' => ['nullable', 'integer'],
            'tickets.*.seat_plan.per_row' => ['nullable', 'integer'],
            'tickets.*.seat_plan.tables' => ['nullable', 'integer'],
            'tickets.*.seat_plan.per_table' => ['nullable', 'integer'],
            'tickets.*.seat_plan.first' => ['nullable', 'integer'],
            'tickets.*.seat_plan.whole' => ['nullable', 'boolean'],
            'tickets.*.capacity' => ['nullable', 'integer', 'min:1', 'max:1000000'],
        ], [
            'tickets.*.price_naira.max' => 'A whole table can cost at most ₦5,000,000.',
        ]);

        // An empty ticket list means "remove them all"; validation drops it otherwise.
        if ($request->exists('tickets') && ! isset($data['tickets'])) {
            $data['tickets'] = [];
        }

        $starts = array_key_exists('starts_at', $data) ? $data['starts_at'] : $event?->starts_at;
        $ends = array_key_exists('ends_at', $data) ? $data['ends_at'] : $event?->ends_at;
        if ($starts && $ends && strtotime((string) $ends) < strtotime((string) $starts)) {
            throw ValidationException::withMessages(['ends_at' => 'The event can’t end before it starts.']);
        }

        $prices = array_key_exists('tickets', $data)
            ? array_map(fn ($t) => (int) ($t['price_naira'] ?? 0), $data['tickets'] ?? [])
            : ($event?->tickets->pluck('price_naira')->all() ?? []);
        foreach ($prices as $price) {
            if ($price > 0 && $price < 100) {
                throw ValidationException::withMessages(['tickets' => 'A payment starts from ₦100. Use 0 for a free one.']);
            }
        }
        if ($prices && max($prices) > 0 && ($data['kind'] ?? $event?->kind ?? 'event') === 'flyer') {
            throw ValidationException::withMessages(['tickets' => 'A flyer is free. Make an event or a form to take payments.']);
        }
        // Money is released by the event's date, so a paid event must have one. A form has no date.
        if ($prices && max($prices) > 0 && ($data['kind'] ?? $event?->kind ?? 'event') === 'event' && ($data['status'] ?? $event?->status) === 'open' && ! $starts) {
            throw ValidationException::withMessages(['starts_at' => 'Add the event date before selling tickets.']);
        }

        // A new or changed date for a paid event has to be still to come, so money can't be taken for a day already gone.
        $moved = fn (string $key) => array_key_exists($key, $data) && strtotime((string) $data[$key]) !== ($event?->{$key}?->getTimestamp() ?? false);
        if ($prices && max($prices) > 0 && ($data['kind'] ?? $event?->kind ?? 'event') === 'event' && ($data['status'] ?? $event?->status) === 'open' && $starts
            && (! $event || $event->status !== 'open' || $moved('starts_at') || $moved('ends_at'))) {
            $until = \Illuminate\Support\Carbon::parse($ends ?: $starts);
            if (($ends ? $until : $until->endOfDay())->isPast()) {
                throw ValidationException::withMessages(['starts_at' => 'That date has passed. Give a date still to come before selling tickets.']);
            }
        }

        // Keep times in the app's own time zone, whatever offset the browser sent.
        foreach (['starts_at', 'ends_at', 'closes_at'] as $key) {
            if (! empty($data[$key])) {
                $data[$key] = \Illuminate\Support\Carbon::parse($data[$key])->setTimezone(config('app.timezone'));
            }
        }

        if (array_key_exists('questions', $data)) {
            $data['questions'] = EventQuestions::clean($data['questions'] ?? []);
        }
        if (! empty($data['contact_phone'])) {
            $data['contact_phone'] = \App\Support\Phone::normalize($data['contact_phone'])
                ?? throw \Illuminate\Validation\ValidationException::withMessages(['contact_phone' => 'Enter a Nigerian WhatsApp number, such as 0803 123 4567.']);
        }
        if (array_key_exists('theme', $data) && $data['theme'] !== null) {
            $data['theme'] = collect($data['theme'])->only(['accent', 'dark', 'rounded', 'header', 'ticket', 'tone'])->all();
        }

        // An online event has no street address.
        if ($data['is_online'] ?? $event?->is_online) {
            $data['venue'] = 'Online';
            $data['city'] = null;
        }

        return $data;
    }

    private function syncTickets(EventPage $event, array $rows): void
    {
        $existing = $event->tickets()->get()->keyBy('id');
        $kept = [];

        foreach (array_values($rows) as $position => $row) {
            $values = [
                'name' => trim($row['name']),
                'price_naira' => (int) ($row['price_naira'] ?? 0),
                'capacity' => $row['capacity'] ?? null,
                'position' => $position,
            ];
            $ticket = isset($row['id']) ? $existing->get((int) $row['id']) : null;
            // Seating is only touched when the screen sends it.
            $sent = array_key_exists('seating', $row);
            $mode = $sent ? ($row['seating'] === 'open' ? null : $row['seating']) : $ticket?->seating;
            $plan = $sent ? Seating::plan($mode, $row['seat_plan'] ?? null, $values['name']) : $ticket?->seat_plan;
            // Only events have seats.
            if ($event->kind !== 'event') {
                $mode = $plan = null;
            }
            if ($ticket) {
                Seating::keepsNumbers($ticket, $mode, $plan);
            }
            if ($mode) {
                $values['capacity'] = Seating::capacity($mode, $plan);
            }
            $values += ['seating' => $mode, 'seat_plan' => $plan];
            if ($values['price_naira'] > 1_000_000 && ! ($mode === 'tables' && $plan['whole'])) {
                throw ValidationException::withMessages(['tickets' => 'A ticket can cost at most ₦1,000,000. A whole table can cost up to ₦5,000,000.']);
            }
            if ($ticket) {
                $ticket->update($values);
            } else {
                $ticket = $event->tickets()->create($values);
            }
            $kept[] = $ticket->id;
        }

        foreach ($existing->except($kept) as $gone) {
            if ($gone->registrations_count > 0) {
                throw ValidationException::withMessages(['tickets' => "People already hold “{$gone->name}” tickets, so it can’t be removed."]);
            }
            $gone->delete();
        }
    }
}
