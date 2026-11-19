<?php

namespace App\Http\Middleware;

use App\Support\AppSettings;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** The feed and its posts only exist while staff have the feed switched on (Settings → Feed). */
class EnsureFeedOn
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! AppSettings::feedOn()) {
            return response()->json(['message' => 'The feed is not available right now.'], 404);
        }

        return $next($request);
    }
}
