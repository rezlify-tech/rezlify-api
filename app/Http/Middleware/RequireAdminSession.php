<?php

namespace App\Http\Middleware;

use App\Http\Controllers\Api\Admin\AdminAuthController;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * With ADMIN_REQUIRE_2FA on, the admin API only accepts sessions from the admin app's two-step
 * sign-in (password + emailed code), not the main website's login. Off until every admin page
 * has moved to the admin app.
 */
class RequireAdminSession
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('rezlify.admin.require_2fa')) {
            return $next($request);
        }

        $token = $request->user()?->currentAccessToken();
        // Granted this ability on purpose (an everything-token, "*", doesn't count).
        $twoStep = $token && $token->can(AdminAuthController::ABILITY) && ! $token->can('no-such-ability-'.bin2hex(random_bytes(4)));

        if (! $twoStep) {
            abort(401, 'Sign in to the admin app to continue.');
        }

        return $next($request);
    }
}
