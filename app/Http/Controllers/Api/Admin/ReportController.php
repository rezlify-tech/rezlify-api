<?php

namespace App\Http\Controllers\Api\Admin;

use App\Enums\ListingStatus;
use App\Enums\ReportStatus;
use App\Enums\UserStatus;
use App\Http\Controllers\Controller;
use App\Models\Conversation;
use App\Models\EventOrder;
use App\Models\EventPage;
use App\Models\Listing;
use App\Models\Message;
use App\Models\ModerationLog;
use App\Models\Report;
use App\Models\User;
use App\Services\Moderation\UserModeration;
use App\Support\Emails;
use App\Support\MessagePayload;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The reports queue. Reports are grouped by what was reported, so five people reporting
 * the same ad is one item with five reports, and one decision closes them all.
 */
class ReportController extends Controller
{
    private const OPEN = ['open', 'reviewing'];

    /** GET /api/admin/reports?status=open|closed&type=all|listing|user|message&page= */
    public function index(Request $request): JsonResponse
    {
        $closed = $request->query('status') === 'closed';
        $type = in_array($request->query('type'), ['listing', 'user', 'message', 'event'], true) ? $request->query('type') : null;
        $statuses = $closed ? ['actioned', 'dismissed'] : self::OPEN;

        $grouped = DB::table('reports')
            ->select('reportable_type', 'reportable_id')
            ->selectRaw('COUNT(*) AS total, MIN(created_at) AS first_at, MAX(created_at) AS last_at, MAX(handled_at) AS handled_at')
            ->whereIn('status', $statuses)
            ->when($type, fn ($q) => $q->where('reportable_type', $type))
            ->groupBy('reportable_type', 'reportable_id');

        $page = DB::query()->fromSub($grouped, 'g')
            // Open: most-reported first, then oldest waiting. Closed: most recently handled first.
            ->when(! $closed, fn ($q) => $q->orderByDesc('total')->orderBy('first_at'))
            ->when($closed, fn ($q) => $q->orderByDesc('handled_at'))
            ->paginate(20)
            ->withQueryString();

        $items = collect($page->items());

        // All the individual reports for these targets, in one query.
        $reports = $items->isEmpty() ? collect() : Report::query()
            ->with(['reporter:id,name', 'handler:id,name'])
            ->whereIn('status', $statuses)
            ->where(function ($q) use ($items) {
                foreach ($items as $g) {
                    $q->orWhere(fn ($w) => $w->where('reportable_type', $g->reportable_type)->where('reportable_id', $g->reportable_id));
                }
            })
            ->latest('id')
            ->get()
            ->groupBy(fn (Report $r) => $r->reportable_type.':'.$r->reportable_id);

        $targets = $this->targets($items);

        $data = $items->map(function ($g) use ($reports, $targets) {
            $key = $g->reportable_type.':'.$g->reportable_id;
            $list = $reports[$key] ?? collect();

            return [
                'type' => $g->reportable_type,
                'id' => $g->reportable_id,
                'count' => (int) $g->total,
                'firstAt' => $this->iso($g->first_at),
                'lastAt' => $this->iso($g->last_at),
                'target' => $targets[$key] ?? null,
                'reports' => $list->map(fn (Report $r) => [
                    'id' => $r->id,
                    'reason' => $r->reason->value,
                    'reasonLabel' => $r->reportable_type === 'event' && $r->reason->value === 'fake_item' ? 'Not real, or pretending to be someone else' : $r->reason->label(),
                    'details' => $r->details,
                    'reporter' => $r->reporter?->name ?? ($r->reportable_type === 'event' ? ($r->reporter_email ?? 'A visitor') : 'Deleted user'),
                    'status' => $r->status->value,
                    'handledBy' => $r->handler?->name,
                    'at' => $r->created_at->toIso8601String(),
                ])->values(),
            ];
        })->values();

        return response()->json([
            'data' => $data,
            'counts' => [
                'open' => DB::table('reports')->whereIn('status', self::OPEN)->distinct()->count(DB::raw("reportable_type || ':' || reportable_id")),
            ],
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    /**
     * POST /api/admin/reports/resolve { type, id, action, note }
     *   dismiss         nothing wrong; an ad hidden by reports goes live again
     *   remove_listing  take the ad down (ads only)
     *   delete_message  remove the message for both people (messages only)
     *   suspend_user    suspend the person responsible (signs them out, pauses their live ads)
     */
    public function resolve(Request $request): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', 'in:listing,user,message,event'],
            'id' => ['required', 'string', 'max:26'],
            'action' => ['required', 'in:dismiss,remove_listing,delete_message,suspend_user,stop_event'],
            'note' => ['required', 'string', 'min:3', 'max:1000'],
        ], ['note.required' => 'Add a short note for the record.']);

        $me = $request->user();
        $open = Report::query()
            ->where('reportable_type', $data['type'])
            ->where('reportable_id', $data['id'])
            ->whereIn('status', self::OPEN);

        abort_unless((clone $open)->exists(), 422, 'These reports have already been handled.');

        $action = $data['action'];
        abort_if($action === 'remove_listing' && $data['type'] !== 'listing', 422, 'Only ads can be taken down.');
        abort_if($action === 'delete_message' && $data['type'] !== 'message', 422, 'Only messages can be deleted.');
        abort_if($action === 'stop_event' && $data['type'] !== 'event', 422, 'Only events and forms can be stopped.');
        abort_if($action === 'stop_event' && ! $me->hasPermission('users.suspend'), 403, "Your role can't stop pages. Ask a colleague who can.");
        // Beyond handling reports, some outcomes need their own permission.
        abort_if($action === 'suspend_user' && ! $me->hasPermission('users.suspend'), 403, "Your role can't suspend accounts. Ask a colleague who can.");
        abort_if($action === 'remove_listing' && ! $me->hasPermission('ads.review'), 403, "Your role can't take ads down. Ask a colleague who can.");

        DB::transaction(function () use ($data, $action, $me, $open) {
            $target = $this->find($data['type'], $data['id']);

            match ($action) {
                'dismiss' => $this->dismiss($target, $me, $data['note']),
                'remove_listing' => $this->removeListing($target, $me, $data['note']),
                'delete_message' => $this->deleteMessage($target, $me, $data['note']),
                'suspend_user' => $this->suspend($this->responsible($target), $me, $data['note']),
                'stop_event' => app(EventReviewController::class)->halt($target ?? abort(404, 'Page not found.'), $me, $data['note']),
            };

            (clone $open)->update([
                'status' => $action === 'dismiss' ? ReportStatus::Dismissed->value : ReportStatus::Actioned->value,
                'handled_by' => $me->id,
                'handled_at' => now(),
                'updated_at' => now(),
            ]);
        });

        return response()->json(['ok' => true]);
    }

    /* ------------------------------- actions ------------------------------- */

    private function dismiss(Listing|User|Message|EventPage|null $target, User $me, string $note): void
    {
        // An ad that was hidden only because of reports goes back up.
        if ($target instanceof Listing && $target->status === ListingStatus::PendingReview
            && collect($target->risk_flags ?? [])->pluck('code')->contains('reported')) {
            $flags = collect($target->risk_flags)->reject(fn ($f) => ($f['code'] ?? null) === 'reported')->values()->all();
            $target->forceFill(['status' => ListingStatus::Active, 'risk_flags' => $flags ?: null])->save();
            ModerationLog::record($me, 'listing', $target->id, 'restored', $note);
        }
    }

    private function removeListing(?Listing $listing, User $me, string $note): void
    {
        abort_unless($listing, 404, 'Ad not found.');
        $listing->takeDown($me, $note);
        ModerationLog::record($me, 'listing', $listing->id, 'removed', $note, ['from' => 'reports']);
        Emails::listingRemoved($listing, $note);
    }

    private function deleteMessage(?Message $message, User $me, string $note): void
    {
        abort_unless($message, 404, 'Message not found.');
        if (! $message->isUnsent()) {
            $message->forceFill(['unsent_at' => now()])->save();
        }
        ModerationLog::record($me, 'message', (string) $message->id, 'deleted', $note);
    }

    private function suspend(?User $user, User $me, string $note): void
    {
        abort_unless($user, 404, 'Person not found.');
        app(UserModeration::class)->suspend($user, $me, $note);
    }

    /* ------------------------------- helpers ------------------------------- */

    private function find(string $type, string $id): Listing|User|Message|EventPage|null
    {
        return match ($type) {
            'listing' => Listing::find($id),
            'user' => User::find($id),
            'message' => ctype_digit($id) ? Message::find((int) $id) : null,
            'event' => EventPage::find($id),
        };
    }

    /** Who to suspend: the person, the ad's seller, or the message's sender. */
    private function responsible(Listing|User|Message|EventPage|null $target): ?User
    {
        return match (true) {
            $target instanceof User => $target,
            $target instanceof Listing => User::find($target->user_id),
            $target instanceof Message => User::find($target->sender_id),
            $target instanceof EventPage => User::find($target->user_id),
            default => null,
        };
    }

    /** A short summary of each reported thing, keyed "type:id". */
    private function targets(Collection $groups): array
    {
        $ids = fn (string $t) => $groups->where('reportable_type', $t)->pluck('reportable_id')->all();
        $out = [];

        $owners = fn (array $userIds) => User::whereIn('id', $userIds)->get(['id', 'name', 'status', 'verified_at'])->keyBy('id');

        $listings = Listing::withTrashed()->with('coverPhoto')->whereIn('id', $ids('listing'))->get();
        $listingOwners = $owners($listings->pluck('user_id')->all());
        foreach ($listings as $l) {
            $o = $listingOwners[$l->user_id] ?? null;
            $out["listing:{$l->id}"] = [
                'title' => $l->title,
                'slug' => $l->slug,
                'price' => $l->price,
                'status' => $l->status->value,
                'photoUrl' => $l->coverPhoto?->url,
                'description' => mb_strimwidth((string) $l->description, 0, 300, '…'),
                'owner' => $o ? $this->person($o) : null,
            ];
        }

        foreach (User::withCount('listings')->whereIn('id', $ids('user'))->get() as $u) {
            $out["user:{$u->id}"] = $this->person($u) + [
                'email' => $u->email,
                'memberSince' => $u->created_at?->toIso8601String(),
                'listings' => (int) $u->getAttributes()['listings_count'],
            ];
        }

        $messageIds = array_map('intval', array_filter($ids('message'), 'ctype_digit'));
        $messages = Message::with('replyTo')->whereIn('id', $messageIds)->get();
        $senders = $owners($messages->pluck('sender_id')->all());
        $conversations = Conversation::with('listing:id,title,slug')->whereIn('id', $messages->pluck('conversation_id'))->get()->keyBy('id');
        foreach ($messages as $m) {
            $conversation = $conversations[$m->conversation_id] ?? null;
            // A few messages either side, so moderators see it in context.
            $context = $conversation
                ? Message::with('replyTo')->where('conversation_id', $conversation->id)
                    ->whereBetween('id', [$m->id - 200, $m->id + 200])
                    ->orderBy('id')->get()
                    ->pipe(function ($all) use ($m) {
                        $i = $all->search(fn ($x) => $x->id === $m->id);

                        return $i === false ? collect([$m]) : $all->slice(max(0, $i - 5), 8);
                    })
                : collect([$m]);

            $sender = $senders[$m->sender_id] ?? null;
            $out["message:{$m->id}"] = [
                'sender' => $sender ? $this->person($sender) : null,
                'listing' => $conversation?->listing ? ['title' => $conversation->listing->title, 'slug' => $conversation->listing->slug, 'id' => $conversation->listing->id] : null,
                'context' => $context->map(fn (Message $x) => MessagePayload::make($x) + [
                    'isReported' => $x->id === $m->id,
                    'originalBody' => $x->isUnsent() ? $x->body : null,
                ])->values(),
            ];
        }

        $events = EventPage::query()->with('user')->whereIn('id', $ids('event'))->get();
        $paid = EventOrder::query()->whereIn('event_page_id', $events->pluck('id'))->where('status', EventOrder::PAID)
            ->selectRaw('event_page_id, sum(amount) as total')->groupBy('event_page_id')->pluck('total', 'event_page_id');
        foreach ($events as $e) {
            $out["event:{$e->id}"] = [
                'title' => $e->title,
                'kind' => $e->kind,
                'link' => rtrim((string) config('rezlify.web_url'), '/')."/e/{$e->slug}",
                'stopped' => $e->isStopped(),
                'description' => mb_strimwidth((string) $e->description, 0, 300, '…'),
                'people' => (int) $e->registrations_count,
                'collectedNaira' => intdiv((int) ($paid[$e->id] ?? 0), 100),
                'owner' => $e->user ? $this->person($e->user) : null,
            ];
        }

        return $out;
    }

    private function person(User $u): array
    {
        return [
            'id' => $u->id,
            'name' => $u->name,
            'status' => $u->status->value,
            'isVerified' => $u->verified_at !== null,
        ];
    }

    private function iso(?string $value): ?string
    {
        return $value ? \Illuminate\Support\Carbon::parse($value)->toIso8601String() : null;
    }
}
