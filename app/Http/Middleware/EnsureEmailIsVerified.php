<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Posting ads, messaging sellers and Buy now need a confirmed email,
 * so throwaway accounts can't be used for spam or scams.
 * The website sees code "email_unverified" and sends the person to confirm it.
 */
class EnsureEmailIsVerified
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user() && ! $request->user()->email_verified_at) {
            return response()->json([
                'message' => 'Please confirm your email address first. We sent you a code.',
                'code' => 'email_unverified',
            ], 403);
        }

        return $next($request);
    }
}
