<?php

namespace App\Support;

use Illuminate\Support\Str;

/** Cleans up what the visit beacon sends: the page without ids, which part of Rezlify it belongs to, the device, and where the visitor came from. */
class PageViews
{
    public static function normalise(string $path): string
    {
        $p = strtolower((string) (parse_url($path, PHP_URL_PATH) ?: '/'));
        $segments = array_values(array_filter(explode('/', $p), fn ($s) => $s !== ''));
        $segments = array_map(function (string $s) {
            $looksLikeId = preg_match('/^\d+$/', $s) || preg_match('/^[0-9a-z]{26}$/', $s) || (strlen($s) >= 10 && preg_match('/\d/', $s));

            return $looksLikeId ? ':id' : $s;
        }, array_slice($segments, 0, 4));

        return substr('/'.implode('/', $segments), 0, 190);
    }

    public static function ignored(string $path): bool
    {
        return (bool) preg_match('#^/(api|_next|admin)(/|$)#', $path);
    }

    public static function section(string $host, string $path): string
    {
        $first = explode('/', trim($path, '/'))[0] ?? '';

        if ($host === 'studio') {
            if ($path === '/' || $path === '/studio') {
                return 'Studio home';
            }
            foreach ([
                'login' => 'Sign in', 'forgot' => 'Sign in', 'reset-password' => 'Sign in', 'verify-email' => 'Sign in',
                'books' => 'Books', 'galleries' => 'Galleries', 'earnings' => 'Earnings', 'payouts' => 'Get paid', 'verify' => 'Get paid',
                'orders' => 'Orders', 'enquiries' => 'Enquiries', 'products' => 'Products', 'audio' => 'Audio', 'publish' => 'Publish',
                'websites' => 'Website builder', 'website' => 'Website builder',
            ] as $word => $label) {
                if (str_contains($path, $word)) {
                    return $label;
                }
            }

            return 'Other Studio pages';
        }

        return match ($first) {
            '' => 'Home',
            'search' => 'Search',
            'read' => 'Book reader',
            'buy' => 'Book buying',
            'account' => 'Account',
            'login', 'register', 'signup', 'forgot-password', 'reset-password' => 'Sign in',
            default => mb_substr(Str::headline($first), 0, 40),
        };
    }

    public static function device(?int $width): string
    {
        return match (true) {
            $width === null => 'unknown',
            $width < 640 => 'mobile',
            $width < 1024 => 'tablet',
            default => 'desktop',
        };
    }

    /** The site a visitor came from, or null when they came from Rezlify itself or sent nothing. */
    public static function referrerHost(?string $referrer): ?string
    {
        $host = strtolower((string) parse_url((string) $referrer, PHP_URL_HOST));
        $host = preg_replace('/^www\./', '', $host);
        if ($host === '' || $host === 'rezlify.com' || str_ends_with($host, '.rezlify.com')) {
            return null;
        }

        return substr($host, 0, 80);
    }
}
