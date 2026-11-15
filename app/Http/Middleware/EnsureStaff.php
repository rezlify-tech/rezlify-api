<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Only moderators and admins get past this. Everyone else gets "not found", so the admin area stays hidden. */
class EnsureStaff
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user || ! $user->isStaff() || ! $user->isActive()) {
            abort(404);
        }

        return $next($request);
    }
}
