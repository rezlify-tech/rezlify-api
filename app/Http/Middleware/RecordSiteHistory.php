<?php

namespace App\Http\Middleware;

use App\Support\OwnerSite;
use App\Support\SiteHistory;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Put on the builder's routes. "record" (the default) keeps how the website was before a change that worked, so it can be
 * undone. "read" and "move" keep nothing. On any of them, a JSON answer that carries the website also says how many steps
 * can be undone and redone (data.history).
 */
class RecordSiteHistory
{
    public function handle(Request $request, Closure $next, string $mode = 'record'): Response
    {
        $site = null;
        $before = null;
        try {
            $site = OwnerSite::resolve($request);
            if ($mode === 'record') {
                $before = SiteHistory::snapshot($site);
            }
        } catch (Throwable) {
            $site = null;
        }

        $response = $next($request);
        if (! $site || ! $response->isSuccessful()) {
            return $response;
        }

        if ($before !== null && json_encode($before) !== json_encode(SiteHistory::snapshot($site->fresh()))) {
            SiteHistory::remember($site, $before, $request->method().' '.$request->path(), $request->isMethod('PATCH'));
        }

        if ($response instanceof JsonResponse) {
            $body = $response->getData(true);
            if (is_array($body['data'] ?? null)) {
                $body['data']['history'] = SiteHistory::counts($site);
                $response->setData($body);
            }
        }

        return $response;
    }
}
