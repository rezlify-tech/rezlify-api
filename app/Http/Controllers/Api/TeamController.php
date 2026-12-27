<?php

namespace App\Http\Controllers\Api;

use App\Enums\UserStatus;
use App\Http\Controllers\Controller;
use App\Models\EventPage;
use App\Models\TeamMember;
use App\Notifications\RezlifyEmail;
use App\Support\Team;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\Rule;

/*
 *   GET    /api/me/team                         my members, invites waiting for me, and the teams I work on
 *   POST   /api/me/team        { email, role }  invite someone (they accept when signed in with that email)
 *   PATCH  /api/me/team/{id}   { role }
 *   DELETE /api/me/team/{id}                    remove a member or cancel an invite
 *   POST   /api/me/team/invites/{id}/accept
 *   DELETE /api/me/team/memberships/{id}        leave a team, or turn an invite down
 *   GET    /api/me/team/doors                   door links of the teams I work on
 *
 * Always about the signed-in person: the X-Team header has no effect here.
 */
class TeamController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $members = TeamMember::query()->where('owner_id', $user->id)->with('member')->oldest('id')->get();
        // Invites are only shown once the email is confirmed, so nobody can sign up as someone else and take theirs.
        $mine = TeamMember::query()->with('owner')->whereHas('owner', fn ($q) => $q->where('status', UserStatus::Active->value))
            ->where(function ($q) use ($user) {
                $q->where('user_id', $user->id);
                if ($user->email_verified_at !== null) {
                    $q->orWhere(fn ($invite) => $invite->whereNull('accepted_at')->where('email', mb_strtolower($user->email)));
                }
            })->oldest('id')->get();
        $shown = fn (TeamMember $m) => ['id' => $m->id, 'owner_id' => $m->owner_id, 'owner_name' => $m->owner->name, 'role' => $m->role];

        return response()->json(['data' => [
            'members' => $members->map(fn (TeamMember $m) => [
                'id' => $m->id, 'email' => $m->email, 'name' => $m->member?->name, 'role' => $m->role,
                'joined' => $m->accepted_at !== null, 'two_step' => (bool) $m->member?->two_step,
            ])->all(),
            'limit' => Team::LIMIT,
            'invites' => $mine->whereNull('accepted_at')->map($shown)->values()->all(),
            'teams' => $mine->whereNotNull('accepted_at')->map($shown)->values()->all(),
            'email_verified' => $user->email_verified_at !== null,
            'two_step' => (bool) $user->two_step,
        ]]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_if($user->email_verified_at === null, 422, 'Confirm your email address first.');
        $request->merge(['email' => mb_strtolower(trim((string) $request->input('email')))]);
        $data = $request->validate(['email' => ['required', 'email', 'max:190'], 'role' => ['required', Rule::in(Team::ROLES)]]);
        abort_if($data['email'] === mb_strtolower($user->email), 422, 'That is your own email address.');
        abort_if(TeamMember::query()->where('owner_id', $user->id)->where('email', $data['email'])->exists(), 422, 'They are already on your team list.');
        abort_if(TeamMember::query()->where('owner_id', $user->id)->count() >= Team::LIMIT, 422, 'A team can have up to '.Team::LIMIT.' people.');

        TeamMember::create(['owner_id' => $user->id, 'email' => $data['email'], 'role' => $data['role']]);
        Notification::route('mail', $data['email'])->notify(new RezlifyEmail(
            'team_invite',
            "{$user->name} added you to their team on Rezlify",
            'You are invited',
            [
                "{$user->name} wants you to work with them on Rezlify as ".self::called($data['role']).'.',
                "Sign in, or create an account, with this email address ({$data['email']}). Then open Team and tap Accept.",
                'If you weren\'t expecting this, ignore this email.',
            ],
            'Open Team',
            '/account/team',
        ));

        return response()->json(['message' => 'Invite sent.'], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['role' => ['required', Rule::in(Team::ROLES)]]);
        TeamMember::query()->where('owner_id', $request->user()->id)->findOrFail($id)->update($data);

        return response()->json(['message' => 'Role changed.']);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        TeamMember::query()->where('owner_id', $request->user()->id)->findOrFail($id)->delete();

        return response()->json(['message' => 'Removed.']);
    }

    public function accept(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        abort_if($user->email_verified_at === null, 422, 'Confirm your email address first.');
        $invite = TeamMember::query()->where('email', mb_strtolower($user->email))->whereNull('accepted_at')->findOrFail($id);
        $invite->update(['user_id' => $user->id, 'accepted_at' => now()]);

        return response()->json(['message' => 'You have joined the team.', 'owner_id' => $invite->owner_id]);
    }

    public function leave(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $row = TeamMember::query()->findOrFail($id);
        abort_unless($row->user_id === $user->id || ($row->accepted_at === null && $user->email_verified_at !== null && $row->email === mb_strtolower($user->email)), 404);
        $row->delete();

        return response()->json(['message' => 'Done.']);
    }

    /** The door link of each open event, for people the owner put on the door. The owner still makes each link. */
    public function doors(Request $request): JsonResponse
    {
        $rows = TeamMember::query()->with('owner')->where('user_id', $request->user()->id)->whereNotNull('accepted_at')
            ->whereIn('role', ['door', 'manager'])->whereHas('owner', fn ($q) => $q->where('status', UserStatus::Active->value))->get();

        $events = EventPage::query()->live()->whereIn('user_id', $rows->pluck('owner_id'))->where('kind', 'event')->where('status', '!=', 'draft')
            ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '>=', now()->subDays(3)))
            ->orderBy('starts_at')->limit(50)->get();

        return response()->json(['data' => $events->map(fn (EventPage $e) => [
            'title' => $e->title,
            'owner_name' => $rows->firstWhere('owner_id', $e->user_id)?->owner->name,
            'starts_at' => $e->starts_at?->toIso8601String(),
            'door_token' => $e->door_token,
        ])->all()]);
    }

    private static function called(string $role): string
    {
        return ['manager' => 'a manager', 'editor' => 'an editor', 'door' => 'door staff'][$role];
    }
}
