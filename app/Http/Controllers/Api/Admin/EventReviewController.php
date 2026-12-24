<?php

namespace App\Http\Controllers\Api\Admin;

use App\Enums\UserStatus;
use App\Http\Controllers\Controller;
use App\Models\EventOrder;
use App\Models\EventPage;
use App\Models\EventPayout;
use App\Models\ModerationLog;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

/** Every event and form people made, what money each holds, and a way to stop one. */
class EventReviewController extends Controller
{
    /** GET /api/admin/events?filter=all|money|stopped&search=&page= */
    public function index(Request $request): JsonResponse
    {
        $filter = in_array($request->query('filter'), ['money', 'stopped'], true) ? $request->query('filter') : 'all';
        $search = is_string($request->query('search')) ? trim(Str::limit($request->query('search'), 60, '')) : '';

        $page = EventPage::query()
            ->with(['tickets', 'user.identityVerification'])
            ->when($filter === 'money', fn ($q) => $q->whereIn('id', EventOrder::query()->where('status', EventOrder::PAID)->select('event_page_id')))
            ->when($filter === 'stopped', fn ($q) => $q->where(fn ($w) => $w->whereNotNull('suspended_at')->orWhereHas('user', fn ($u) => $u->where('status', '!=', UserStatus::Active->value))))
            ->when($search !== '', function ($q) use ($search) {
                $like = '%'.Str::lower(addcslashes($search, '%_\\')).'%';
                $q->where(fn ($w) => $w->whereRaw('lower(title) like ?', [$like])
                    ->orWhereRaw('lower(slug) like ?', [$like])
                    ->orWhereHas('user', fn ($u) => $u->whereRaw('lower(name) like ?', [$like])->orWhereRaw('lower(email) like ?', [$like])));
            })
            ->orderByDesc('created_at')->orderByDesc('id')->paginate(30);

        return response()->json([
            'data' => $this->rows(collect($page->items())),
            'total' => $page->total(),
            'page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
        ]);
    }

    /** POST /api/admin/events/{id}/stop { note } : the page goes offline and its money is held. */
    public function stop(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['note' => ['required', 'string', 'min:5', 'max:500']], ['note.required' => 'Say why, so the team knows later.', 'note.min' => 'Say a little more.']);
        $event = EventPage::query()->with('user')->findOrFail($id);
        abort_if($event->suspended_at !== null, 422, 'This is already stopped.');

        $this->halt($event, $request->user(), $data['note']);

        return response()->json(['message' => 'Stopped.', 'data' => $this->row($id)]);
    }

    /** Takes a page offline and tells its organiser. Also used from the reports list. */
    public function halt(EventPage $event, User $staff, string $note): void
    {
        if ($event->suspended_at !== null) {
            return;
        }
        DB::transaction(function () use ($event, $staff, $note) {
            $event->forceFill(['suspended_at' => now()])->save();
            ModerationLog::record($staff, 'event', (string) $event->id, 'suspended', $note);
        });
        $this->tell($event, "Your page \"{$event->title}\" has been stopped on Rezlify while we check it. It is offline and any money not yet sent is held.\n\nReply to this email if you think this is a mistake.");
    }

    /** POST /api/admin/events/{id}/restore */
    public function restore(Request $request, string $id): JsonResponse
    {
        $event = EventPage::query()->with('user')->findOrFail($id);
        abort_if($event->suspended_at === null, 422, 'This is not stopped.');

        DB::transaction(function () use ($request, $event) {
            $event->forceFill(['suspended_at' => null])->save();
            ModerationLog::record($request->user(), 'event', (string) $event->id, 'reinstated');
        });
        $this->tell($event, "Your page \"{$event->title}\" is back on Rezlify.");

        return response()->json(['message' => 'Back online.', 'data' => $this->row($id)]);
    }

    private function tell(EventPage $event, string $text): void
    {
        $email = $event->user?->email;
        if (! $email) {
            return;
        }
        try {
            Mail::raw($text, fn ($message) => $message->to($email)->subject('About your page on Rezlify'));
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function row(string $id): array
    {
        return $this->rows(EventPage::query()->with(['tickets', 'user.identityVerification'])->whereKey($id)->get())[0];
    }

    private function rows(Collection $events): array
    {
        $ids = $events->pluck('id')->all();
        $paid = EventOrder::query()->whereIn('event_page_id', $ids)->where('status', EventOrder::PAID)
            ->selectRaw('event_page_id, sum(amount) as collected, sum(organiser_amount) as due, count(*) as sales')
            ->groupBy('event_page_id')->get()->keyBy('event_page_id');
        // Money already sent, or with the bank, can no longer be held.
        $sent = EventPayout::query()->whereIn('event_page_id', $ids)->whereIn('status', [EventPayout::SUCCESSFUL, EventPayout::PROCESSING])
            ->selectRaw('event_page_id, sum(amount) as total')->groupBy('event_page_id')->pluck('total', 'event_page_id');
        $why = ModerationLog::query()->where('subject_type', 'event')->whereIn('subject_id', array_map('strval', $ids))->where('action', 'suspended')
            ->orderBy('id')->get()->keyBy('subject_id');
        $web = rtrim((string) config('rezlify.web_url'), '/');

        return $events->map(function (EventPage $e) use ($paid, $sent, $why, $web) {
            $money = $paid->get($e->id);
            $gone = (int) ($sent[$e->id] ?? 0);
            $owner = $e->user;
            $stoppedBy = $e->suspended_at !== null ? 'team' : ($owner && $owner->status !== UserStatus::Active ? 'account' : null);

            return [
                'id' => $e->id,
                'title' => $e->title,
                'kind' => $e->kind,
                'link' => "{$web}/e/{$e->slug}",
                'status' => $e->status,
                'stopped_by' => $stoppedBy,
                'reason' => $stoppedBy === 'team' ? $why->get((string) $e->id)?->reason : null,
                'description' => Str::limit((string) $e->description, 400),
                'questions' => collect($e->questions ?? [])->pluck('label')->values()->all(),
                'tickets' => $e->tickets->map(fn ($t) => ['name' => $t->name, 'price_naira' => (int) $t->price_naira])->values()->all(),
                'people' => (int) $e->registrations_count,
                'sales' => (int) ($money->sales ?? 0),
                'collected_naira' => intdiv((int) ($money->collected ?? 0), 100),
                'held_naira' => intdiv(max(0, (int) ($money->due ?? 0) - $gone), 100),
                'sent_naira' => intdiv($gone, 100),
                'starts_at' => $e->starts_at?->toIso8601String(),
                'created_at' => $e->created_at?->toIso8601String(),
                'organiser' => [
                    'id' => $owner?->id,
                    'name' => $owner?->name,
                    'email' => $owner?->email,
                    'joined_at' => $owner?->created_at?->toIso8601String(),
                    'id_approved' => $owner?->identityVerification !== null,
                ],
            ];
        })->values()->all();
    }
}
