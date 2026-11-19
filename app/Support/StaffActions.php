<?php

namespace App\Support;

/**
 * What each admin change is called on the Activity page, keyed by the route it came through.
 * [area, label, subject type]. A route that isn't listed still gets logged, under its address.
 */
class StaffActions
{
    public const ROUTES = [
        'POST api/admin/listings/{id}/approve' => ['ads', 'Approved an ad', 'listing'],
        'POST api/admin/listings/{id}/reject' => ['ads', 'Rejected an ad', 'listing'],
        'POST api/admin/listings/{id}/remove' => ['ads', 'Removed an ad', 'listing'],

        'POST api/admin/reports/resolve' => ['reports', 'Handled a report', 'report'],

        'POST api/admin/users/{id}/suspend' => ['users', 'Suspended an account', 'user'],
        'POST api/admin/users/{id}/reinstate' => ['users', 'Reinstated an account', 'user'],
        'POST api/admin/users/{id}/role' => ['staff', 'Changed a role', 'user'],

        'POST api/admin/businesses/{id}/approve' => ['businesses', 'Approved a business', 'business'],
        'POST api/admin/businesses/{id}/reject' => ['businesses', 'Rejected a business', 'business'],
        'POST api/admin/businesses/{id}/suspend' => ['businesses', 'Suspended a business', 'business'],
        'POST api/admin/businesses/{id}/reinstate' => ['businesses', 'Reinstated a business', 'business'],
        'POST api/admin/businesses/{id}/cac' => ['businesses', 'Changed a CAC badge', 'business'],
        'POST api/admin/businesses/{id}/services/approve' => ['businesses', 'Approved services', 'business'],
        'POST api/admin/businesses/{id}/services/reject' => ['businesses', 'Rejected services', 'business'],
        'POST api/admin/businesses/{id}/changes/approve' => ['businesses', 'Approved business changes', 'business'],
        'POST api/admin/businesses/{id}/changes/reject' => ['businesses', 'Rejected business changes', 'business'],
        'POST api/admin/businesses/{id}/renew' => ['payments', 'Confirmed a payment (renewal)', 'business'],
        'POST api/admin/businesses/{id}/renewal/decline' => ['payments', 'Declined a payment', 'business'],

        'POST api/admin/lawyers/{id}/approve' => ['lawyers', 'Approved a lawyer', 'lawyer'],
        'POST api/admin/lawyers/{id}/reject' => ['lawyers', 'Turned down a lawyer', 'lawyer'],
        'POST api/admin/lawyers/{id}/payment/confirm' => ['payments', 'Confirmed a payment (lawyer listing)', 'lawyer'],
        'POST api/admin/lawyers/{id}/payment/decline' => ['payments', 'Declined a payment (lawyer listing)', 'lawyer'],

        'POST api/admin/verifications/{id}/approve' => ['verifications', 'Approved a verification', 'verification'],
        'POST api/admin/verifications/{id}/reject' => ['verifications', 'Turned down a verification', 'verification'],

        'POST api/admin/orders/{id}/resolve' => ['orders', 'Decided an order dispute', 'order'],
        'POST api/admin/bookings/{id}/resolve' => ['bookings', 'Decided a booking dispute', 'booking'],
        'POST api/admin/awards/{id}/gift' => ['winners', 'Recorded a gift', 'award'],

        'POST api/admin/towns/{id}/approve' => ['towns', 'Approved a town', 'town'],
        'POST api/admin/towns/{id}/merge' => ['towns', 'Merged a town', 'town'],
        'DELETE api/admin/towns/{id}' => ['towns', 'Removed a town', 'town'],

        'PATCH api/admin/settings' => ['settings', 'Changed settings', null],

        'POST api/admin/staff' => ['staff', 'Added staff', null],
        'PATCH api/admin/staff/{id}' => ['staff', 'Changed a staff role', 'user'],
        'DELETE api/admin/staff/{id}' => ['staff', 'Removed from staff', 'user'],
        'POST api/admin/roles' => ['staff', 'Created a role', null],
        'PATCH api/admin/roles/{id}' => ['staff', 'Edited a role', 'role'],
        'DELETE api/admin/roles/{id}' => ['staff', 'Deleted a role', 'role'],
    ];

    /** For the Activity page's filter. */
    public const AREAS = [
        'ads' => 'Ads', 'reports' => 'Reports', 'users' => 'Users', 'businesses' => 'Businesses',
        'verifications' => 'Verifications', 'payments' => 'Payments', 'orders' => 'Orders', 'bookings' => 'Bookings',
        'winners' => 'Winners', 'lawyers' => 'Lawyers', 'towns' => 'Towns', 'settings' => 'Settings', 'staff' => 'Staff & roles', 'sign_in' => 'Sign-ins',
    ];

    /** @return array{0: string, 1: string, 2: string|null} */
    public static function describe(string $method, string $uri): array
    {
        return self::ROUTES["{$method} {$uri}"] ?? ['other', "{$method} /".preg_replace('#^api/#', '', $uri), null];
    }
}
