<?php

namespace App\Support;

use App\Models\Site;
use App\Models\SitePublishPayment;
use App\Notifications\RezlifyEmail;

/** The emails about paying to keep a website live. Never lets an email problem break the action. */
class PublishEmails
{
    public static function receipt(SitePublishPayment $payment): void
    {
        $payment->loadMissing('user');
        $sites = Site::query()->whereIn('id', $payment->site_ids)->get();
        $count = $sites->count();
        $first = $sites->first();
        $until = $first?->paid_until?->format('j F Y');
        $what = $count === 1 ? ($first->title ?: 'Your website') : "{$count} websites";

        self::send($payment->user, new RezlifyEmail(
            'site_publish_receipt',
            $count === 1 ? "Receipt: {$what} is live" : "Receipt: {$count} websites are live",
            'Your payment is confirmed',
            array_values(array_filter([
                $count === 1 ? "{$what} is live".($until ? " until {$until}." : '.') : "{$what} are live".($until ? ", the latest until {$until}." : '.'),
                'Paid: ₦'.number_format($payment->amount / 100).'. Reference: '.$payment->reference.'.',
                'You can keep editing for the whole time.',
            ])),
            'Open my websites',
            '/account/website',
        ));
    }

    /** $stage: 7 (days left), due (time is up, still live for a few days), or paused. */
    public static function reminder(Site $site, string $stage): void
    {
        $site->loadMissing('user');
        $name = $site->title ?: $site->name;
        $end = $site->paid_until?->format('j F Y');
        $grace = PublishingAccess::GRACE_DAYS;

        [$subject, $title, $lines] = match ($stage) {
            'paused' => [
                "{$name} is offline",
                'Your website is offline',
                ["{$name} went offline because its time ended on {$end} and was not renewed.", 'Nothing is deleted. Pay to bring it back online straight away.'],
            ],
            'due' => [
                "{$name} goes offline in {$grace} days",
                'Renew to keep your website online',
                ["The time for {$name} ended on {$end}.", "It stays online for {$grace} more days. Renew now so visitors never see it go."],
            ],
            default => [
                "{$name} ends in {$stage} days",
                "{$stage} days left",
                ["{$name} is online until {$end}.", 'Renew before then to keep it online without a break. Renewing early adds the months on to the end.'],
            ],
        };

        self::send($site->user, new RezlifyEmail('site_publish_reminder_'.$stage, $subject, $title, $lines, 'Renew my website', '/account/website'));
    }

    private static function send(?\App\Models\User $to, RezlifyEmail $email): void
    {
        if (! $to || ! $to->email) {
            return;
        }

        try {
            $to->notify($email);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
