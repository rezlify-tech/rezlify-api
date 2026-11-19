<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * After EnsureStaff: the staff member's role must give this permission (any of several, with
 * EnsurePermission::class.':a,b'). See App\Support\StaffPermissions.
 */
class EnsurePermission
{
    public function handle(Request $request, Closure $next, string ...$permissions): Response
    {
        $user = $request->user();
        foreach ($permissions as $permission) {
            if ($user?->hasPermission($permission)) {
                return $next($request);
            }
        }

        abort(403, "Your role doesn't include this. Ask a Super admin if you need it.");
    }
}
