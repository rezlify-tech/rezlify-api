<?php

namespace App\Support;

/**
 * Connection helpers for voice calls.
 *
 * STUN lets two phones find each other; TURN relays the voice when a network blocks a direct
 * line (common on Nigerian mobile data), so set up TURN before launch.
 *
 * Two ways to configure TURN in .env:
 *   1. Your own coturn server (free, on Lightsail) with a shared secret:
 *        TURN_URLS="turn:turn.rezlify.com:3478,turns:turn.rezlify.com:5349"
 *        TURN_SECRET=the-same-static-auth-secret-as-coturn
 *   2. A hosted TURN service that gives you a fixed username and password:
 *        TURN_URLS=...   TURN_USERNAME=...   TURN_CREDENTIAL=...
 */
class IceServers
{
    /** @return array<int, array{urls: string|array<int,string>, username?: string, credential?: string}> */
    public static function for(string $userId): array
    {
        $servers = [
            ['urls' => array_values(array_filter(array_map('trim', explode(',', (string) config('services.turn.stun_urls')))))],
        ];

        $turnUrls = array_values(array_filter(array_map('trim', explode(',', (string) config('services.turn.urls')))));
        if (! $turnUrls) {
            return $servers;
        }

        if ($secret = config('services.turn.secret')) {
            // coturn "use-auth-secret": a password that expires, so it can't be reused if leaked.
            $username = (now()->timestamp + (int) config('services.turn.ttl', 3600)).':'.$userId;
            $credential = base64_encode(hash_hmac('sha1', $username, (string) $secret, true));
        } else {
            $username = (string) config('services.turn.username');
            $credential = (string) config('services.turn.credential');
        }

        $servers[] = ['urls' => $turnUrls, 'username' => $username, 'credential' => $credential];

        return $servers;
    }
}
