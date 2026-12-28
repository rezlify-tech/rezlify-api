<?php

namespace App\Support;

/**
 * What a team member may do on the owner's account. Everything is refused unless it is listed here, so a new action
 * stays the owner's alone until it is deliberately added. Money, payouts, payments and deleting a whole event or
 * website are never listed.
 */
class Team
{
    public const ROLES = ['manager', 'editor', 'door'];

    public const LIMIT = 20;

    /** The parts of the API that are about the owner's business. Elsewhere a member is simply themselves. */
    private const BUSINESS = '#^api/me/(events|event-ai-fill|short-link|sites?|products|money|ai-top-ups)(/|$)#';

    private const E = 'api/me/events';

    private const S = 'api/me/site';

    /** Changing what is on events, forms and websites. No guest, customer or money details. */
    private const EDITOR = [
        'GET '.self::E, 'POST '.self::E, 'GET '.self::E.'/{id}', 'PATCH '.self::E.'/{id}', 'POST '.self::E.'/{id}/duplicate',
        'POST '.self::E.'/{id}/images', 'DELETE '.self::E.'/{id}/images/{kind}',
        'POST '.self::E.'/{id}/flyer', 'DELETE '.self::E.'/{id}/flyer',
        'POST api/me/event-ai-fill', 'GET api/me/short-link',
        '* api/me/products*',
        'GET api/me/sites', 'GET '.self::S, 'POST '.self::S, 'PATCH '.self::S,
        'PUT '.self::S.'/social', 'POST '.self::S.'/template', 'POST '.self::S.'/template/undo',
        'POST '.self::S.'/undo', 'POST '.self::S.'/redo',
        'POST '.self::S.'/ai-fill', 'POST '.self::S.'/ai-build', 'POST '.self::S.'/ai-finish',
        'POST '.self::S.'/publish', 'GET '.self::S.'/publishing',
        '* '.self::S.'/preview-link',
        '* '.self::S.'/pages*', '* '.self::S.'/sections*',
        'POST '.self::S.'/photos', 'POST '.self::S.'/files',
        '* '.self::S.'/stock-photos*', 'GET '.self::S.'/store-products',
        '* '.self::S.'/products*', '* '.self::S.'/audios*',
        'GET '.self::S.'/galleries', 'POST '.self::S.'/galleries', 'GET '.self::S.'/galleries/{id}', 'PATCH '.self::S.'/galleries/{id}',
        'POST '.self::S.'/galleries/{id}/photos', 'DELETE '.self::S.'/galleries/{id}/photos/{photo}',
        'GET '.self::S.'/gallery-packs',
    ];

    /** What a manager does on top: guests, the door, orders and customers. */
    private const MANAGER = [
        'GET '.self::E.'/{id}/registrations', 'GET '.self::E.'/{id}/registrations.csv', 'GET '.self::E.'/{id}/flyer-guests',
        'POST '.self::E.'/{id}/checkin', 'POST '.self::E.'/{id}/door', 'DELETE '.self::E.'/{id}/door',
        'GET '.self::E.'/{id}/refunds',
        '* '.self::S.'/orders*', '* '.self::S.'/enquiries*', '* '.self::S.'/delivery', '* '.self::S.'/kitchen*',
        'GET '.self::S.'/card-fee', 'DELETE '.self::S.'/galleries/{id}',
    ];

    public static function isBusiness(string $uri): bool
    {
        return preg_match(self::BUSINESS, $uri) === 1;
    }

    public static function allows(string $role, string $method, string $uri): bool
    {
        $list = match ($role) {
            'manager' => [...self::EDITOR, ...self::MANAGER],
            'editor' => self::EDITOR,
            default => [],
        };
        $method = $method === 'HEAD' ? 'GET' : $method;

        foreach ($list as $rule) {
            [$verb, $path] = explode(' ', $rule, 2);
            if ($verb !== '*' && $verb !== $method) {
                continue;
            }
            // "pages*" covers the list itself and everything under it, not a neighbour that only starts alike.
            if (str_ends_with($path, '*')) {
                $base = substr($path, 0, -1);
                if ($uri === $base || str_starts_with($uri, $base.'/')) {
                    return true;
                }
            } elseif ($uri === $path) {
                return true;
            }
        }

        return false;
    }

    /** The role of the team member making this request, or null when it is the owner. */
    public static function acting(): ?string
    {
        return request()?->attributes->get('team_role');
    }
}
