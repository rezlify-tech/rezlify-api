<?php

namespace App\Http\Middleware;

use App\Enums\UserStatus;
use App\Models\TeamMember;
use App\Support\Team;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * A team member working on the owner's account sends the owner in X-Team. For the actions their role allows, the
 * request then runs as the owner; for other business actions it is refused.
 */
class ActForTeam
{
    public function handle(Request $request, Closure $next): Response
    {
        $owner = (string) $request->header('X-Team');
        $uri = (string) $request->route()?->uri();
        if ($owner === '' || ! Team::isBusiness($uri)) {
            return $next($request);
        }

        $guard = Auth::guard('sanctum');
        $member = $guard->user();
        if (! $member || (string) $member->getAuthIdentifier() === $owner) {
            return $next($request);
        }

        $row = TeamMember::query()->where('owner_id', $owner)->where('user_id', $member->id)->whereNotNull('accepted_at')->with('owner')->first();
        if (! $row || ! $row->owner || $row->owner->status !== UserStatus::Active) {
            return response()->json(['message' => 'You are no longer on this team.', 'code' => 'team_gone'], 403);
        }
        if (! Team::allows($row->role, $request->method(), $uri)) {
            return response()->json(['message' => 'Your role on this team can’t do that. Ask the owner.', 'code' => 'team_role'], 403);
        }

        $request->attributes->set('team_role', $row->role);
        $guard->setUser($row->owner);
        try {
            return $next($request);
        } finally {
            $guard->setUser($member);
        }
    }
}
