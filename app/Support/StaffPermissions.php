<?php

namespace App\Support;

/**
 * What staff can be allowed to do. Fixed here in code (each one guards real endpoints); roles are
 * named sets of these, made and edited by staff who can manage staff (see App\Models\StaffRole).
 */
class StaffPermissions
{
    public const ALL = [
        'ads.review' => ['group' => 'Content', 'label' => 'Review ads', 'hint' => 'Approve, reject and remove ads.'],
        'reports.handle' => ['group' => 'Content', 'label' => 'Handle reports', 'hint' => 'Read reports about ads and people, and close them.'],
        'towns.manage' => ['group' => 'Content', 'label' => 'Manage towns', 'hint' => 'Approve, merge and remove towns people add.'],

        'users.view' => ['group' => 'People', 'label' => 'See users', 'hint' => 'Search users and open their details, ads and orders.'],
        'users.suspend' => ['group' => 'People', 'label' => 'Suspend users', 'hint' => 'Suspend and reinstate accounts (not staff).'],

        'businesses.review' => ['group' => 'Businesses and checks', 'label' => 'Review businesses', 'hint' => 'Approve businesses, their services and their changes; check CAC certificates.'],
        'verifications.review' => ['group' => 'Businesses and checks', 'label' => 'Approve verifications', 'hint' => 'See selfies and approve or turn down people who want to get paid.'],

        'orders.disputes' => ['group' => 'Money', 'label' => 'Decide order disputes', 'hint' => 'Refund or release held Buy now payments.'],
        'bookings.disputes' => ['group' => 'Money', 'label' => 'Decide booking disputes', 'hint' => 'Refund, release or split held payments for jobs.'],
        'money.confirm' => ['group' => 'Money', 'label' => 'Confirm payments received', 'hint' => 'Confirm or decline bank transfers, e.g. business account renewals.'],
        'awards.gifts' => ['group' => 'Money', 'label' => 'Winners and gifts', 'hint' => 'See monthly winners and record gifts sent.'],

        'mailing.send' => ['group' => 'Admin', 'label' => 'Send emails to users', 'hint' => 'Write promotional emails and send them to all users or to a group.'],
        'settings.manage' => ['group' => 'Admin', 'label' => 'Change settings', 'hint' => 'Fees, time limits and on/off switches for the whole site.'],
        'staff.manage' => ['group' => 'Admin', 'label' => 'Manage staff', 'hint' => 'Add and remove staff, and create and edit roles.'],
    ];

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::ALL);
    }

    /** For the roles screen: [{key, group, label, hint}] in order. */
    public static function catalog(): array
    {
        return array_map(fn ($key, $p) => ['key' => $key] + $p, array_keys(self::ALL), self::ALL);
    }
}
