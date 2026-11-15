<?php

namespace App\Support;

use Illuminate\Http\Request;

class ClientIp
{
    /**
     * The visitor's real IP address.
     *
     * Requests from the website's server carry the visitor's IP in X-Client-IP, plus a secret
     * X-Proxy-Key. We only trust that header when the key matches, so nobody can fake their IP
     * to get around rate limits.
     */
    public static function from(Request $request): string
    {
        $key = (string) config('services.proxy.key');
        $forwarded = (string) $request->header('X-Client-IP');

        if ($key !== '' && hash_equals($key, (string) $request->header('X-Proxy-Key')) && filter_var($forwarded, FILTER_VALIDATE_IP)) {
            return $forwarded;
        }

        return (string) $request->ip();
    }
}
