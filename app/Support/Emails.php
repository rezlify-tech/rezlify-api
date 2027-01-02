<?php

namespace App\Support;

use App\Models\Conversation;
use App\Models\Listing;
use App\Models\Message;
use App\Models\Order;
use App\Models\Shop;
use App\Models\SiteOrder;
use App\Models\User;
use App\Notifications\RezlifyEmail;
use Illuminate\Support\Facades\Cache;

/**
 * What Rezlify emails people, and when. One place for all the wording.
 * Sending never breaks the action that caused it: problems are logged and skipped.
 */
class Emails
{
    private const SAFETY = 'Rezlify will never ask you to pay outside the app or share your password.';

    /* --------------------------------- orders --------------------------------- */

    /** News about a Rezlify AI monthly plan. */
    public static function rezaiPlan(\App\Models\User $user, string $subject, string $line): void
    {
        self::send($user, new RezlifyEmail('rezai_plan', $subject, $subject, [$line], 'Open Rezlify AI', (string) config('rezai.url')));
    }

    /** Someone filled a form on a website made with Rezlify AI. The words are a stranger's, so nothing in them is made a link. */
    public static function rezaiEnquiry(\App\Models\HostedSite $site, \App\Models\RezaiEnquiry $entry, bool $last): void
    {
        $plain = fn (string $words) => str_replace(['://', 'www.'], [': //', 'www .'], preg_replace('/[\[\]()<>*_`#|!\\\\]+/', ' ', preg_replace('/\s+/', ' ', $words)));
        $lines = ["Someone wrote to you from {$site->name}.".config('hosting.domain')];
        foreach ($entry->fields as [$label, $value]) {
            $lines[] = $plain($label).': '.$plain($value);
        }
        if ($last) {
            $lines[] = 'More messages today will not be emailed. You will find them all in Rezlify AI.';
        }

        self::send($site->user, new RezlifyEmail('rezai_enquiry', 'New message from your website', 'You have a new message', $lines));
    }

    /* ----------------------------- website orders ----------------------------- */

    /** A visitor wrote to the business from its website: the owner hears at once, and the sender gets a short thank-you if they left an email. */
    public static function siteEnquiryReceived(\App\Models\SiteEnquiry $enquiry): void
    {
        $enquiry->loadMissing('site.user');
        $site = $enquiry->site;

        self::send($site?->user, new RezlifyEmail(
            'site_enquiry_owner',
            "New enquiry from {$enquiry->name}",
            'You have a new enquiry',
            array_values(array_filter([
                "{$enquiry->name} wrote to you from your website.",
                $enquiry->service ? "They are asking about: {$enquiry->service}" : null,
                $enquiry->wanted_on ? 'They would like: '.$enquiry->wanted_on->format('l, j F Y').($enquiry->wanted_time ? ' at '.$enquiry->wanted_time : '') : null,
                $enquiry->details ? 'Their message: '.$enquiry->details : null,
                $enquiry->phone !== '' ? "Phone: {$enquiry->phone}".($enquiry->email ? " · Email: {$enquiry->email}" : '') : "Email: {$enquiry->email}",
                'Call or message them soon. People usually go with whoever replies first.',
            ])),
        ));

        $sample = $enquiry->email && $enquiry->service === 'Email signup' && ! \App\Models\SiteEnquiry::query()
            ->where('site_id', $enquiry->site_id)->where('email', $enquiry->email)->where('service', 'Email signup')->where('id', '<', $enquiry->id)->exists()
            ? self::freeSampleFor($site) : null;

        if ($enquiry->email) {
            try {
                \Illuminate\Support\Facades\Notification::route('mail', $enquiry->email)->notify(new RezlifyEmail(
                    'site_enquiry_customer',
                    "We got your message, {$enquiry->name}",
                    'Thank you for writing to us',
                    array_values(array_filter([
                        $enquiry->phone !== '' ? "{$site?->title} received your message and will contact you on {$enquiry->phone}." : "{$site?->title} added you to its list. Thank you for joining us.",
                        $sample ? "Here is your free sample of {$sample['title']}. Tap the button to read it." : null,
                    ])),
                    $sample ? 'Read the free sample' : null,
                    $sample['url'] ?? null,
                ));
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }

    /** The free sample a new subscriber is sent: the first book on the published website that has a link to read it. Null when there is none. */
    private static function freeSampleFor(?\App\Models\Site $site): ?array
    {
        foreach ((array) ($site?->published['pages'] ?? []) as $page) {
            foreach ((array) ($page['sections'] ?? []) as $section) {
                if (($section['type'] ?? null) !== 'books' || ($section['is_visible'] ?? true) === false) {
                    continue;
                }
                foreach ((array) ($section['content']['items'] ?? []) as $book) {
                    $title = trim((string) ($book['title'] ?? ''));
                    $url = self::sampleUrl(trim((string) ($book['readUrl'] ?? '')));
                    if ($title !== '' && $url !== null) {
                        return ['title' => $title, 'url' => $url];
                    }
                }
            }
        }

        return null;
    }

    /** A link to read a book is only sent when it is on Rezlify (a path, or an address on Rezlify's own website). */
    private static function sampleUrl(string $url): ?string
    {
        if ($url === '') {
            return null;
        }
        $web = (string) config('rezlify.web_url');
        if (str_starts_with($url, '/') && ! str_starts_with($url, '//')) {
            return $web.$url;
        }
        if (! filter_var($url, FILTER_VALIDATE_URL) || ! in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true)) {
            return null;
        }
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $own = strtolower((string) parse_url($web, PHP_URL_HOST));

        return $own !== '' && ($host === $own || str_ends_with($host, '.'.$own)) ? $url : null;
    }

    /** An enquiry has sat unanswered: one friendly reminder to the owner, with how many are waiting. */
    public static function siteEnquiryReminder(\App\Models\SiteEnquiry $enquiry, int $waiting): void
    {
        $enquiry->loadMissing('site.user');
        $others = $waiting - 1;

        self::send($enquiry->site?->user, new RezlifyEmail(
            'site_enquiry_reminder',
            "{$enquiry->name} is still waiting for your reply",
            'Someone is waiting to hear from you',
            array_values(array_filter([
                "{$enquiry->name} wrote to you from your website and has not heard back yet.",
                $enquiry->service ? "They are asking about: {$enquiry->service}" : null,
                "Phone: {$enquiry->phone}",
                $others > 0 ? "You have {$others} other ".($others === 1 ? 'enquiry' : 'enquiries').' waiting too.' : null,
                'Open your Enquiries page, call or message them, and mark it contacted so we stop reminding you.',
            ])),
        ));
    }

    /** The business moved a website order on: the customer is told if they left an email. A paid cancellation is covered by the refund email. */
    public static function siteOrderStatus(SiteOrder $order): void
    {
        if (! $order->email || ! in_array($order->status, [SiteOrder::CONFIRMED, SiteOrder::COMPLETED, SiteOrder::CANCELLED], true)) {
            return;
        }
        if ($order->status === SiteOrder::CANCELLED && in_array($order->payment_status, [SiteOrder::REFUND_DUE, SiteOrder::REFUNDED], true)) {
            return;
        }
        $order->loadMissing('site');
        $shop = $order->site?->title;
        $pickup = $order->delivery_method === 'pickup';

        [$subject, $title, $lines] = match ($order->status) {
            SiteOrder::CONFIRMED => [
                "{$shop} confirmed your order {$order->code}",
                'Your order is confirmed',
                ["{$shop} has confirmed order {$order->code}.", $pickup ? 'They will tell you when it is ready to pick up.' : 'They will arrange delivery with you.'],
            ],
            SiteOrder::COMPLETED => [
                "Your order {$order->code} with {$shop} is done",
                'Your order is done',
                ["{$shop} has marked order {$order->code} as done.", 'If something is not right, contact them on the phone number on their website.'],
            ],
            default => [
                "Your order {$order->code} with {$shop} was cancelled",
                'Your order was cancelled',
                ["{$shop} could not complete order {$order->code}, so it was cancelled.", 'Nothing was charged on the website. You can order again or contact them.'],
            ],
        };

        try {
            \Illuminate\Support\Facades\Notification::route('mail', $order->email)->notify(new RezlifyEmail('site_order_status', $subject, $title, $lines));
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** The customer's money for a website order is on its way back to them. */
    public static function siteOrderRefunded(SiteOrder $order): void
    {
        if (! $order->email) {
            return;
        }
        $order->loadMissing('site');
        $total = self::naira((int) $order->amount_paid);

        try {
            \Illuminate\Support\Facades\Notification::route('mail', $order->email)->notify(new RezlifyEmail(
                'site_order_refund',
                "Your refund for order {$order->code}",
                'Your money is on its way back',
                [
                    "Order {$order->code} with {$order->site?->title} could not be completed, so we are refunding your {$total}.",
                    'It goes back to the card or bank account you paid with. Your bank can take a few days to show it.',
                ],
            ));
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** One sentence on the delivery fee, or nothing when there is none. */
    private static function deliveryFeeNote(SiteOrder $order): string
    {
        if ((int) $order->delivery_fee <= 0) {
            return '';
        }
        $fee = self::naira((int) $order->delivery_fee);

        return $order->delivery_fee_online ? ". The delivery fee of {$fee} is in the total." : ". The customer pays the rider {$fee} on delivery.";
    }

    /** The business sent the order out: the customer is told, with the rider if there is one. */
    public static function siteOrderDispatched(SiteOrder $order): void
    {
        if (! $order->email) {
            return;
        }
        $order->loadMissing('site');
        $shop = $order->site?->title;
        $rider = $order->rider_name ? 'Your rider is '.$order->rider_name.($order->rider_phone ? ', on '.$order->rider_phone : '').'.' : null;
        $fee = $order->delivery_method === 'delivery' && ! $order->delivery_fee_online && (int) $order->delivery_fee > 0
            ? 'Please have '.self::naira((int) $order->delivery_fee).' ready for the rider.'
            : null;

        try {
            \Illuminate\Support\Facades\Notification::route('mail', $order->email)->notify(new RezlifyEmail(
                'site_order_dispatched',
                "Your order {$order->code} from {$shop} is on its way",
                'Your order is on its way',
                array_values(array_filter(["{$shop} has sent out order {$order->code} for delivery.", $rider, $fee, $order->delivery_eta ? "Expected: {$order->delivery_eta}." : null])),
            ));
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** A visitor ordered on a business website: the owner hears at once; the customer gets their code if they left an email. */
    public static function siteOrderPlaced(SiteOrder $order, bool $paid = false): void
    {
        $order->loadMissing(['items', 'site.user']);
        $site = $order->site;
        $total = self::naira($order->chargeable());
        $count = $order->items->count();
        $what = $order->items->first()?->name.($count > 1 ? ' and '.($count - 1).' more' : '');
        $how = $order->delivery_method === 'delivery' ? 'Deliver to: '.$order->address.($order->delivery_area ? " ({$order->delivery_area})" : '').self::deliveryFeeNote($order) : 'They will pick it up.';

        self::send($site?->user, new RezlifyEmail(
            'site_order_owner',
            ($paid ? 'New paid order ' : 'New order ').$order->code.": {$total}",
            $paid ? 'You have a new paid order' : 'You have a new order',
            array_values(array_filter([
                "{$order->customer_name} ordered {$what} on your website, {$total} in all (order {$order->code}).",
                "Phone: {$order->phone}".($order->email ? " · Email: {$order->email}" : ''),
                $paid ? 'They paid online. Rezlify holds the money and pays it out to you.' : null,
                $how,
                $order->needed_on ? 'They need it on '.$order->needed_on->format('D j M Y').'.' : null,
                $order->delivery_slot ? 'Delivery time they chose: '.\App\Support\SiteDeliverySlots::label($order->delivery_slot).'.' : null,
                $order->note ? 'Their note: '.$order->note : null,
                'Contact them to confirm the order, then mark it as confirmed so they know it is on its way.',
            ])),
            'See the order',
            '/account/website/orders',
        ));

        if ($order->email) {
            try {
                \Illuminate\Support\Facades\Notification::route('mail', $order->email)->notify(new RezlifyEmail(
                    'site_order_customer',
                    "Your order {$order->code} with {$site?->title}",
                    'Thank you for your order',
                    [
                        $paid ? "We received your payment of {$total} for order {$order->code} with {$site?->title}." : "{$site?->title} has your order {$order->code}, {$total} in all.",
                        ...($order->needed_on ? ['You asked for it on '.$order->needed_on->format('D j M Y').'.'] : []),
                        ...($order->delivery_slot ? ['Delivery time you chose: '.\App\Support\SiteDeliverySlots::label($order->delivery_slot).'.'] : []),
                        'They will contact you on '.$order->phone.' to confirm it.'.($paid ? '' : ' You pay them directly. Nothing was charged on the website.'),
                        'Keep your order code: you will need it if you get in touch.',
                    ],
                ));
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }

    /** The buyer paid: the seller should hand the item over; the buyer gets a receipt. */
    public static function orderPaid(Order $order): void
    {
        [$buyer, $seller, $title] = self::parties($order);
        $amount = self::naira($order->item_amount);

        self::send($seller, new RezlifyEmail(
            'order_paid_seller',
            "You've sold {$title}",
            'You have a sale',
            [
                "{$buyer?->name} paid {$amount} for {$title} with Buy now (order {$order->reference}).",
                'The money is held safely by Rezlify. Hand the item over, then mark it in the order. You\'re paid when the buyer confirms.',
                $order->delivery_method->value === 'meetup'
                    ? 'At the meetup, ask the buyer for their 6-digit code and enter it to get paid straight away.'
                    : 'Send the item, then tap "Mark as sent" in the order.',
            ],
            'Open the order',
            "/orders/{$order->id}",
            self::SAFETY,
        ));

        self::send($buyer, new RezlifyEmail(
            'order_paid_buyer',
            "Payment received for {$title}",
            'Your money is safe',
            [
                "We received {$amount} for {$title} (order {$order->reference}).",
                "Rezlify holds it until you confirm you've got the item. If anything is wrong, report a problem in the order and we'll step in.",
                $order->delivery_method->value === 'meetup'
                    ? 'Your release code is in the order. Only give it to the seller after you\'ve checked the item.'
                    : 'Confirm in the order when the item arrives.',
            ],
            'View your order',
            "/orders/{$order->id}",
        ));
    }

    public static function orderHandedOver(Order $order, int $hours): void
    {
        [$buyer, , $title] = self::parties($order);

        self::send($buyer, new RezlifyEmail(
            'order_handed_over',
            "Did you get {$title}?",
            'The seller says it\'s handed over',
            [
                "The seller marked {$title} as ".($order->delivery_method->value === 'meetup' ? 'handed over' : 'sent').'.',
                "If it's all good, confirm in the order. If something's wrong, report a problem within {$hours} hours. After that, the money goes to the seller automatically.",
            ],
            'Confirm or report a problem',
            "/orders/{$order->id}",
        ));
    }

    /** Money sent to the seller; the buyer is invited to rate them. */
    public static function orderCompleted(Order $order): void
    {
        [$buyer, $seller, $title] = self::parties($order);

        self::send($seller, new RezlifyEmail(
            'payout_sent',
            self::naira($order->seller_amount).' is on its way to you',
            'You\'ve been paid',
            [
                'We sent '.self::naira($order->seller_amount)." to your bank account for {$title} (order {$order->reference}).",
                'Rezlify fee: '.self::naira($order->fee_amount).'. Transfers usually arrive within minutes.',
            ],
            'View the order',
            "/orders/{$order->id}",
        ));

        self::send($buyer, new RezlifyEmail(
            'order_completed',
            "How was {$seller?->name}?",
            'Order complete',
            [
                "Thanks for buying {$title} with Buy now.",
                'A quick rating helps other buyers choose who to trust.',
            ],
            'Rate the seller',
            "/orders/{$order->id}",
        ));
    }

    public static function orderRefunded(Order $order, string $why): void
    {
        [$buyer, $seller, $title] = self::parties($order);
        $amount = self::naira($order->item_amount);

        self::send($buyer, new RezlifyEmail(
            'refund_sent',
            "Refund of {$amount} sent",
            'You\'ve been refunded',
            ["{$amount} for {$title} (order {$order->reference}) is on its way back to your bank account.", $why],
            'View the order',
            "/orders/{$order->id}",
        ));

        self::send($seller, new RezlifyEmail(
            'refund_seller',
            "Order {$order->reference} was refunded",
            'Order refunded',
            ["The buyer was refunded for {$title}.", $why, 'If the ad was sold through Rezlify, it\'s live again.'],
            'View the order',
            "/orders/{$order->id}",
        ));
    }

    public static function disputeOpened(Order $order, string $reasonLabel): void
    {
        [$buyer, $seller, $title] = self::parties($order);

        self::toAdmins(new RezlifyEmail(
            'order_disputed_admin',
            "Order problem reported: {$order->reference}",
            'A buyer reported a problem',
            [
                "{$buyer?->name} reported a problem with {$title}, sold by {$seller?->name}: {$reasonLabel}.",
                'The money is held until you decide.',
            ],
            'Review the order',
            self::adminUrl('/orders'),
        ));

        self::send($seller, new RezlifyEmail(
            'dispute_seller',
            "Problem reported on order {$order->reference}",
            'The buyer reported a problem',
            [
                "{$buyer?->name} reported a problem with {$title}: {$reasonLabel}.",
                'The money is on hold while our team looks into it. Reply to the buyer in chat and keep any proof (photos, receipts, delivery notes). We may contact you.',
            ],
            'View the order',
            "/orders/{$order->id}",
        ));

        self::send($buyer, new RezlifyEmail(
            'dispute_buyer',
            "We've got your report on order {$order->reference}",
            'We\'re on it',
            [
                "Your money for {$title} is on hold and won't go to the seller while we look into this.",
                'Keep any photos or messages that show the problem. Our team will contact you.',
            ],
            'View the order',
            "/orders/{$order->id}",
        ));
    }

    /**
     * To staff: payouts that haven't reached their owners.
     *
     * @param  list<string>  $lines
     */
    public static function moneyStuck(array $lines): void
    {
        $count = count($lines);
        $shown = array_slice($lines, 0, 15);
        if ($count > 15) {
            $shown[] = 'And '.($count - 15).' more.';
        }

        self::toAdmins(new RezlifyEmail(
            'money_stuck_admin',
            $count === 1 ? 'A payout needs your attention' : "{$count} payouts need your attention",
            'Money that hasn\'t reached its owner',
            [...$shown, 'Failed payouts are retried automatically once the cause is fixed, such as a missing bank account or a low Paystack balance.'],
            'Open admin',
            self::adminUrl('/orders'),
        ));
    }

    /* --------------------------------- chats --------------------------------- */

    /**
     * New chat message, only if the other person isn't on the site right now,
     * and at most once per chat every 30 minutes.
     */
    public static function newMessage(Message $message, Conversation $conversation): void
    {
        $toId = $message->sender_id === $conversation->buyer_id ? $conversation->seller_id : $conversation->buyer_id;
        $to = User::find($toId);
        if (! $to || ! $to->email_chat_notifications) {
            return; // turned off in Settings
        }

        $awayMinutes = (int) config('rezlify.emails.chat_if_away_minutes', 5);
        if ($to->last_seen_at && $to->last_seen_at->gt(now()->subMinutes($awayMinutes))) {
            return; // they're online and will see it
        }

        $key = "email:chat:{$conversation->id}:{$to->id}";
        if (! Cache::add($key, true, now()->addMinutes((int) config('rezlify.emails.chat_once_per_minutes', 30)))) {
            return;
        }

        $from = User::find($message->sender_id);
        $listing = $conversation->listing_id ? Listing::withTrashed()->find($conversation->listing_id) : null;
        $booking = $conversation->booking_id ? \App\Models\Booking::find($conversation->booking_id) : null;
        $preview = $message->type->value === 'image'
            ? 'Sent you a photo'
            : '"'.mb_strimwidth(trim((string) $message->body), 0, 140, '…').'"';

        self::send($to, new RezlifyEmail(
            'chat_message',
            "{$from?->name} sent you a message",
            'New message',
            [
                "{$from?->name} wrote about ".($booking
                    ? "the {$booking->tradeName()} job ({$booking->reference})"
                    : ($listing?->title ?? ($conversation->site_id ? 'your website' : ($conversation->post_id ? 'a post in the feed' : 'an ad')))).':',
                $preview,
            ],
            'Reply',
            "/messages/{$conversation->id}",
            'Never pay before seeing the item, and never pay outside Rezlify. Use Buy now to keep your money safe. You can turn off message emails in Settings.',
        ));
    }

    /* ---------------------------- custom websites ---------------------------- */

    /** "Talk to our experts": our team gets the details, the customer a copy with the reference. */
    public static function siteRequestReceived(\App\Models\SiteRequest $request): void
    {
        $contact = \App\Models\SiteRequest::CONTACT_BY[$request->contact_by] ?? $request->contact_by;
        self::toAdmins(new RezlifyEmail(
            'site_request_admin',
            "Custom website request {$request->reference()}: ".($request->business_name ?? $request->name),
            'A custom website request',
            array_values(array_filter([
                "{$request->name}".($request->business_name ? " ({$request->business_name})" : '').' wants a custom website.',
                'Needs: '.implode(', ', $request->needLabels()).'.',
                'Budget: '.(\App\Models\SiteRequest::BUDGETS[$request->budget] ?? $request->budget).'. When: '.(\App\Models\SiteRequest::TIMELINES[$request->timeline] ?? $request->timeline).'.',
                "Reach them by {$contact}: ".($request->phone ? "{$request->phone}, " : '')."{$request->email}.",
                $request->details ? "Details: \"{$request->details}\"" : null,
            ])),
            'Open requests',
            self::adminUrl('/site-requests'),
        ));

        try {
            \Illuminate\Support\Facades\Notification::route('mail', $request->email)->notify(new RezlifyEmail(
                'site_request_received',
                "We've got your website request ({$request->reference()})",
                'Thanks, we\'ll be in touch',
                [
                    "Hi {$request->name}, thanks for telling us about the website you need.",
                    "Someone from our team will reach you by {$contact} within one working day to talk it through and send a quote.",
                    'You asked for: '.implode(', ', $request->needLabels()).'.',
                    "Your reference is {$request->reference()}.",
                ],
            ));
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /* ------------------------------ meetings ------------------------------ */

    /** A meeting was scheduled with you (from a booking or its chat): the link, straight away. */
    public static function meetingScheduled(\App\Models\Meeting $meeting, User $by, ?User $to, ?\App\Models\Booking $booking = null): void
    {
        if (! $to || ! $meeting->scheduled_for) {
            return;
        }
        $when = $meeting->scheduled_for->copy()->setTimezone('Africa/Lagos')->format('l j F, g:ia');

        self::send($to, new RezlifyEmail(
            'meeting_scheduled',
            "{$by->name} scheduled a video meeting with you",
            'Video meeting scheduled',
            array_values(array_filter([
                "{$by->name} scheduled a video meeting".($booking ? " about the {$booking->tradeName()} job ({$booking->reference})" : '').'.',
                $meeting->title ? "Title: {$meeting->title}" : null,
                "When: {$when} (Nigeria time).",
                "Link: {$meeting->url()}",
                'We\'ll remind you 15 minutes before. A computer works best for sharing screens.',
            ])),
            'Open the meeting',
            $meeting->url(),
        ));
    }

    /**
     * A reminder about a scheduled meeting.
     * $stage: "day" (the morning of the day) or "soon" (15 minutes before).
     */
    public static function meetingReminder(\App\Models\Meeting $meeting, User $to, string $stage): void
    {
        if (! $meeting->scheduled_for) {
            return;
        }
        $time = $meeting->scheduled_for->copy()->setTimezone('Africa/Lagos')->format('g:ia');
        $what = $meeting->title ?: 'Your video meeting';

        self::send($to, new RezlifyEmail(
            'meeting_reminder_'.$stage,
            $stage === 'soon' ? "Starting in 15 minutes: {$what}" : "Today at {$time}: {$what}",
            $stage === 'soon' ? 'Your meeting starts soon' : 'You have a meeting today',
            [
                $stage === 'soon'
                    ? "{$what} starts at {$time}. Join a minute early to check your camera and mic."
                    : "{$what} is today at {$time} (Nigeria time).",
                "Link: {$meeting->url()}",
            ],
            $stage === 'soon' ? 'Join the meeting' : 'Open the meeting',
            $meeting->url(),
        ));
    }

    /* -------------------------------- ads -------------------------------- */

    public static function listingApproved(Listing $listing): void
    {
        self::send(User::find($listing->user_id), new RezlifyEmail(
            'listing_approved',
            "Your ad is live: {$listing->title}",
            'Your ad is live',
            ["{$listing->title} passed review and buyers can see it now."],
            'View your ad',
            "/item/{$listing->slug}-{$listing->id}",
        ));
    }

    public static function listingRejected(Listing $listing, string $reason): void
    {
        self::send(User::find($listing->user_id), new RezlifyEmail(
            'listing_rejected',
            "Your ad needs changes: {$listing->title}",
            'Your ad wasn\'t approved',
            ["{$listing->title} wasn't approved.", "Why: {$reason}", 'You can post it again after fixing this.'],
            'Go to My ads',
            '/account/ads',
        ));
    }

    public static function listingRemoved(Listing $listing, string $reason): void
    {
        self::send(User::find($listing->user_id), new RezlifyEmail(
            'listing_removed',
            "Your ad was taken down: {$listing->title}",
            'Your ad was taken down',
            ["{$listing->title} was removed because it breaks our rules.", "Why: {$reason}"],
            'Go to My ads',
            '/account/ads',
        ));
    }

    public static function accountSuspended(User $user, string $reason): void
    {
        self::send($user, new RezlifyEmail(
            'account_suspended',
            'Your Rezlify account has been suspended',
            'Account suspended',
            [
                'Your account was suspended after a review by our team, and your live ads have been paused.',
                "Reason: {$reason}",
                'If you think this is a mistake, reply to this email.',
            ],
        ), evenIfInactive: true);
    }

    public static function accountReinstated(User $user): void
    {
        self::send($user, new RezlifyEmail(
            'account_reinstated',
            'Your Rezlify account is active again',
            'Welcome back',
            ['Your account has been reinstated after a review by our team. You can sign in again.', 'Please keep to our rules so it stays that way.'],
            'Sign in',
            '/login',
        ));
    }

    /* ------------------------ business services (artisans) ------------------------ */

    /** An approved business asked to add services: tell the admins, and confirm to the owner. */
    public static function businessServicesRequested(Shop $shop): void
    {
        $details = $shop->artisanDetails();
        $trades = collect([$details['trade'] ?? null, ...($details['extraTrades'] ?? [])])->filter()->pluck('name')->implode(', ');
        $owner = $shop->user;

        self::toAdmins(new RezlifyEmail(
            'business_services_admin',
            "{$shop->name} wants to offer services",
            'Services to check',
            [
                "{$shop->name}, an approved business, wants to be listed among artisans as: {$trades}.",
                'Owner: '.($owner?->name ?? 'unknown').($owner?->isVerified() ? ' (ID verified)' : ' (ID not verified)').'.',
                'Check the trade makes sense for this business, then approve or reject.',
            ],
            'Check the services',
            self::adminUrl('/businesses?status=services'),
        ));

        self::send($owner, new RezlifyEmail(
            'business_services_requested',
            'We got your request to offer services',
            'Thanks, we\'re checking',
            [
                "We'll check the services you added to {$shop->name} ({$trades}), usually within a working day.",
                "Once they're approved, customers can find you among artisans and book you. You can keep selling as normal.",
            ],
            'See your business',
            '/account/business',
        ));
    }

    public static function businessServicesApproved(Shop $shop): void
    {
        self::send($shop->user, new RezlifyEmail(
            'business_services_approved',
            'Your services are live on Rezlify',
            'Customers can now book you',
            [
                "{$shop->name} now shows among artisans, and customers near you can send you booking requests.",
                'Answer requests quickly: every job paid through Rezlify counts towards your ranking in your town.',
            ],
            'See your business page',
            "/shops/{$shop->slug}",
        ));
    }

    public static function businessServicesRejected(Shop $shop): void
    {
        self::send($shop->user, new RezlifyEmail(
            'business_services_rejected',
            "Your services weren't approved yet",
            'Please check your services',
            [
                "We couldn't approve the services you added to {$shop->name}.",
                "Reason: {$shop->services_reason}",
                'Fix it and send them again. Your business keeps selling as normal.',
            ],
            'Add services again',
            '/account/business/services',
        ));
    }

    /* ------------------------- business edits (checked) ------------------------- */

    /** A business changed its name, address, trades, storefront or CAC: staff check before it shows. */
    public static function businessChangesRequested(Shop $shop, \App\Models\ShopChange $change): void
    {
        $what = collect($change->describe($shop))->pluck('label')->implode(', ');

        self::toAdmins(new RezlifyEmail(
            'business_changes_admin',
            "{$shop->name} changed their business details",
            'Changes to check',
            [
                "{$shop->name} wants to change: {$what}.",
                'Compare the old and new details, then approve or reject.',
            ],
            'Check the changes',
            self::adminUrl('/businesses?status=changes'),
        ));
    }

    /** @param  list<string>  $labels */
    public static function businessChangesApproved(Shop $shop, array $labels): void
    {
        self::send($shop->user, new RezlifyEmail(
            'business_changes_approved',
            'Your business changes are live',
            'Changes approved',
            ['We checked and approved the changes to '.implode(', ', array_map('mb_strtolower', $labels))." for {$shop->name}. They now show on your page."],
            'See your business page',
            "/shops/{$shop->slug}",
        ));
    }

    /** @param  list<string>  $labels */
    public static function businessChangesRejected(Shop $shop, array $labels, ?string $reason): void
    {
        self::send($shop->user, new RezlifyEmail(
            'business_changes_rejected',
            "Your business changes weren't approved",
            'Please check your changes',
            [
                'We couldn\'t approve the changes to '.implode(', ', array_map('mb_strtolower', $labels))." for {$shop->name}.",
                "Reason: {$reason}",
                'Your page still shows your previous details. You can fix it and send the changes again.',
            ],
            'Edit your business',
            '/account/business/edit',
        ));
    }

    /* -------------------------------- bookings -------------------------------- */

    /** A customer asked an artisan to do a job: tell the artisan, and confirm to the customer. */
    public static function bookingRequested(\App\Models\Booking $booking): void
    {
        $shop = $booking->shop;
        $customer = $booking->customer;
        $when = self::bookingWhen($booking);
        $hours = \App\Models\Booking::ANSWER_WITHIN_HOURS;

        self::send($shop?->user, new RezlifyEmail(
            'booking_requested_artisan',
            "New booking request: {$booking->tradeName()}",
            'You have a booking request',
            [
                "{$customer?->name} wants to book you ({$booking->tradeName()}) for {$when}.",
                '"'.\Illuminate\Support\Str::limit($booking->note, 200).'"',
                match ($booking->mode) {
                    'home' => 'They want you to come to them.',
                    'drop_off' => 'They will drop it off with you.',
                    'online' => 'You will work online: chat, calls and files through Rezlify.',
                    default => 'They will come to you.',
                },
                "Accept or decline within {$hours} hours, or the request closes.",
            ],
            'Answer the request',
            '/account/bookings?tab=requests',
            self::SAFETY,
        ));

        self::send($customer, new RezlifyEmail(
            'booking_requested',
            "Your request to {$shop?->name} was sent",
            'Request sent',
            [
                "We've sent your {$booking->tradeName()} request to {$shop?->name} for {$when} (reference {$booking->reference}).",
                "They have up to {$hours} hours to accept. We'll email you as soon as they answer.",
            ],
            'See your request',
            '/account/bookings',
        ));
    }

    public static function bookingAccepted(\App\Models\Booking $booking): void
    {
        $shop = $booking->shop;
        self::send($booking->customer, new RezlifyEmail(
            'booking_accepted',
            "{$shop?->name} accepted your request",
            'Your request was accepted',
            array_values(array_filter([
                "{$shop?->name} accepted your {$booking->tradeName()} request for ".self::bookingWhen($booking).'.',
                $booking->reply ? "Their message: \"{$booking->reply}\"" : null,
                $booking->mode === 'home'
                    ? 'They will come to the address you gave.'
                    : ($shop?->address ? "Their address: {$shop->address}." : null),
            ])),
            'See the booking',
            '/account/bookings',
            self::SAFETY,
        ));
    }

    /** The artisan opened the project chat (or replied in it) instead of answering yes or no. */
    public static function bookingDiscussing(\App\Models\Booking $booking): void
    {
        $shop = $booking->shop;
        $chat = \App\Models\Conversation::where('booking_id', $booking->id)->value('id');
        self::send($booking->customer, new RezlifyEmail(
            'booking_discussing',
            "{$shop?->name} wants to talk about your request",
            'Let\'s talk it through',
            [
                "{$shop?->name} replied to your {$booking->tradeName()} request ({$booking->reference}) and wants to agree the details with you first.",
                'Chat, share photos or start a video meeting. When you\'re both happy, they\'ll send a quote; you agree to it by paying, and Rezlify holds the money until the work is done.',
            ],
            'Open the chat',
            $chat ? "/messages/{$chat}" : '/account/bookings?tab=mine',
            self::SAFETY,
        ));
    }

    public static function bookingDeclined(\App\Models\Booking $booking): void
    {
        $shop = $booking->shop;
        self::send($booking->customer, new RezlifyEmail(
            'booking_declined',
            "{$shop?->name} can't take your request",
            'Your request was declined',
            [
                "{$shop?->name} can't take your {$booking->tradeName()} request for ".self::bookingWhen($booking).'.',
                "Their reason: \"{$booking->reply}\"",
                'There are other artisans near you on Rezlify.',
            ],
            'Find another '.mb_strtolower($booking->tradeName()),
            "/hire/{$booking->trade}",
        ));
    }

    public static function bookingCancelled(\App\Models\Booking $booking, bool $wasAccepted, ?string $reason): void
    {
        self::send($booking->shop?->user, new RezlifyEmail(
            'booking_cancelled',
            "{$booking->customer?->name} cancelled a booking",
            'A booking was cancelled',
            array_values(array_filter([
                "{$booking->customer?->name} cancelled their {$booking->tradeName()} ".($wasAccepted ? 'booking' : 'request').' for '.self::bookingWhen($booking).'.',
                $reason ? "Their reason: \"{$reason}\"" : null,
            ])),
            'See your bookings',
            '/account/bookings?tab=requests',
        ));
    }

    /** Nobody answered in time. */
    public static function bookingExpired(\App\Models\Booking $booking): void
    {
        self::send($booking->customer, new RezlifyEmail(
            'booking_expired',
            "No answer from {$booking->shop?->name}",
            'Your request has closed',
            [
                "{$booking->shop?->name} didn't answer your {$booking->tradeName()} request in time, so it has closed.",
                'You can try them again, or book someone else near you.',
            ],
            'Find another '.mb_strtolower($booking->tradeName()),
            "/hire/{$booking->trade}",
        ));
    }

    /** The artisan sent an invoice: the customer can pay (Rezlify holds the money). */
    public static function bookingInvoiced(\App\Models\Booking $booking): void
    {
        $shop = $booking->shop;
        self::send($booking->customer, new RezlifyEmail(
            'booking_invoiced',
            "Invoice from {$shop?->name}: ".self::naira($booking->customerTotal()),
            'Your invoice is ready',
            array_values(array_filter([
                "{$shop?->name} sent an invoice of ".self::naira((int) $booking->invoice_total)." for your {$booking->tradeName()} booking ({$booking->reference}).",
                $booking->charge_amount ? 'Plus a payment charge of '.self::naira((int) $booking->charge_amount).'.' : null,
                'Pay on Rezlify: we hold the money until the job is done, and you can report a problem before they\'re paid.',
            ])),
            'See the invoice and pay',
            '/account/bookings',
            self::SAFETY,
        ));
    }

    public static function bookingPaid(\App\Models\Booking $booking): void
    {
        $shop = $booking->shop;
        self::send($shop?->user, new RezlifyEmail(
            'booking_paid_artisan',
            "{$booking->customer?->name} paid: ".self::naira((int) $booking->invoice_total),
            'You can start the job',
            [
                "{$booking->customer?->name} paid ".self::naira((int) $booking->invoice_total)." for booking {$booking->reference} (".self::bookingWhen($booking).').',
                'Rezlify holds the money. When the job is done, tap "Job done" in the booking. You\'re paid when the customer confirms, or automatically if they report no problem in time.',
            ],
            'Open the booking',
            '/account/bookings?tab=requests',
            self::SAFETY,
        ));

        self::send($booking->customer, new RezlifyEmail(
            'booking_paid',
            "Payment received for {$shop?->name}",
            'Your money is safe',
            [
                'We received '.self::naira($booking->customerTotal())." for booking {$booking->reference}.",
                "Rezlify holds it until the job is done. If something goes wrong, report a problem in the booking before {$shop?->name} is paid.",
            ],
            'View your booking and receipt',
            '/account/bookings',
        ));
    }

    public static function bookingDone(\App\Models\Booking $booking, int $hours): void
    {
        $shop = $booking->shop;
        self::send($booking->customer, new RezlifyEmail(
            'booking_done',
            "{$shop?->name} says the job is done",
            'Is everything fine?',
            [
                "{$shop?->name} marked your {$booking->tradeName()} job as done (booking {$booking->reference}).",
                "If you're happy, confirm in the booking so they're paid. If something's wrong, report it within {$hours} hours. After that, they're paid automatically.",
            ],
            'Confirm or report a problem',
            '/account/bookings',
        ));
    }

    /** A customer ordered a package: the provider hears now, and again once it's paid. */
    public static function packageOrdered(\App\Models\Booking $booking, \App\Models\ServicePackage $package): void
    {
        $customer = $booking->customer;
        self::send($booking->shop?->user, new RezlifyEmail(
            'package_ordered',
            "New order: {$package->title}",
            'Someone ordered your package',
            [
                "{$customer?->name} ordered \"{$package->title}\" (".self::naira($package->price_naira * 100).", booking {$booking->reference}).",
                "We'll tell you when they pay. Your {$package->delivery_days} day".($package->delivery_days === 1 ? '' : 's')." start then. Read what they need in the booking.",
            ],
            'See the order',
            '/account/bookings?tab=requests',
        ));
    }

    /** Work handed over online: the customer checks it, accepts or asks for a change. */
    public static function bookingDelivered(\App\Models\Booking $booking, \App\Models\BookingDelivery $delivery, int $hours): void
    {
        $shop = $booking->shop;
        $files = $delivery->files()->count();
        $links = count($delivery->links ?? []);
        $what = trim(($files ? $files.' file'.($files === 1 ? '' : 's') : '').($files && $links ? ' and ' : '').($links ? $links.' link'.($links === 1 ? '' : 's') : ''));

        self::send($booking->customer, new RezlifyEmail(
            'booking_delivered',
            "{$shop?->name} has handed over your work",
            'Your work is ready',
            [
                "{$shop?->name} handed over {$what} for your {$booking->tradeName()} job (booking {$booking->reference}).",
                "Check it, then accept it so they're paid, or ask for a change. If you don't answer within {$hours} hours, they're paid automatically.",
            ],
            'See the work',
            '/account/bookings',
        ));
    }

    /** The customer asked for a change: back to the provider. */
    public static function bookingChangesRequested(\App\Models\Booking $booking, \App\Models\BookingDelivery $delivery, int $round, int $allowed): void
    {
        $customer = $booking->customer;
        self::send($booking->shop?->user, new RezlifyEmail(
            'booking_changes_requested',
            "{$customer?->name} asked for a change",
            'A change is needed',
            [
                "{$customer?->name} asked for a change to booking {$booking->reference} (round {$round} of {$allowed}):",
                '"'.\Illuminate\Support\Str::limit((string) $delivery->response, 400).'"',
                'Make the change and hand over again. The money stays held until they accept.',
            ],
            'See the booking',
            '/account/bookings?tab=requests',
        ));
    }

    public static function bookingCompleted(\App\Models\Booking $booking): void
    {
        $shop = $booking->shop;
        self::send($shop?->user, new RezlifyEmail(
            'booking_completed_artisan',
            'You\'ve been paid '.self::naira((int) $booking->artisan_amount),
            'Job complete',
            [
                self::naira((int) $booking->artisan_amount)." is on its way to your bank account for booking {$booking->reference}.",
                'That\'s '.self::naira((int) $booking->invoice_total - (int) ($booking->refunded_amount ?? 0)).' less the Rezlify fee of '.self::naira((int) $booking->fee_amount).'. This job counts towards your ranking.',
            ],
            'See your receipt',
            "/bookings/{$booking->id}/receipt",
        ));

        self::send($booking->customer, new RezlifyEmail(
            'booking_completed',
            "Booking {$booking->reference} is complete",
            'Thanks for booking on Rezlify',
            [
                "Your {$booking->tradeName()} booking with {$shop?->name} is complete. Your receipt is ready on your bookings page.",
                "How did it go? Rate {$shop?->name} and add a photo of the finished work. It helps other customers choose, and helps good artisans get found.",
            ],
            "Rate {$shop?->name}",
            "/account/bookings?tab=mine&review={$booking->id}",
        ));
    }

    public static function bookingDisputed(\App\Models\Booking $booking): void
    {
        $dispute = $booking->dispute;
        self::toAdmins(new RezlifyEmail(
            'booking_disputed_admin',
            "Booking problem reported: {$booking->reference}",
            'A customer reported a problem',
            [
                "{$booking->customer?->name} reported a problem with {$booking->shop?->name} ({$booking->tradeName()}): ".($dispute?->reasonLabel() ?? '').'.',
                '"'.\Illuminate\Support\Str::limit((string) $dispute?->description, 300).'"',
                self::naira($booking->customerTotal()).' is held until you decide.',
            ],
            'Review the booking',
            self::adminUrl('/bookings'),
        ));

        self::send($booking->shop?->user, new RezlifyEmail(
            'booking_disputed',
            "A problem was reported on booking {$booking->reference}",
            'The customer reported a problem',
            [
                "{$booking->customer?->name} reported: ".($dispute?->reasonLabel() ?? '').'.',
                'The money stays held while our team looks into it. Reply in the chat or to this email with anything that helps, like photos of the finished work.',
            ],
            'Open the booking',
            '/account/bookings?tab=requests',
        ));
    }

    public static function bookingRefunded(\App\Models\Booking $booking, string $why): void
    {
        $amount = (int) ($booking->refunded_amount ?? $booking->invoice_total);
        self::send($booking->customer, new RezlifyEmail(
            'booking_refunded',
            self::naira($amount)." refunded for booking {$booking->reference}",
            'Your refund is on its way',
            array_values(array_filter([
                self::naira($amount).' is on its way back to the account you paid from.',
                "Why: {$why}.",
                $booking->charge_amount ? 'The payment charge of '.self::naira((int) $booking->charge_amount).' went to the bank and can\'t be refunded.' : null,
            ])),
            'See your bookings',
            '/account/bookings',
        ));
    }

    /** The artisan gets a new review of their work. */
    public static function bookingReviewed(\App\Models\Review $review): void
    {
        $booking = $review->booking;
        $name = preg_split('/\s+/', trim((string) $review->reviewer?->name))[0] ?? 'Your customer';
        self::send($booking?->shop?->user, new RezlifyEmail(
            'booking_reviewed',
            "{$name} rated you ".str_repeat('★', $review->rating).str_repeat('☆', 5 - $review->rating),
            'You have a new review',
            array_values(array_filter([
                "{$name} rated your {$booking?->tradeName()} job {$review->rating} out of 5 (booking {$booking?->reference}).",
                $review->comment ? '"'.\Illuminate\Support\Str::limit($review->comment, 300).'"' : null,
                'You can reply once, publicly. A short, polite thank-you (or a calm answer to a complaint) goes a long way with future customers.',
            ])),
            'Read and reply',
            '/account/bookings?tab=requests',
        ));
    }

    /** Admin app sign-in: the 6-digit code (second step after the password). */
    public static function adminSignInCode(User $user, string $code, int $minutes): void
    {
        self::send($user, new RezlifyEmail(
            'admin_sign_in_code',
            "{$code} is your Rezlify admin code",
            'Your admin sign-in code',
            [
                "Enter this code to finish signing in to the Rezlify admin: {$code}",
                "It works for {$minutes} minutes, once.",
                "If you didn't just try to sign in, someone may know your password. Change it on rezlify.com straight away and tell a Super admin.",
            ],
        ));
    }

    /** Staff: a getting-paid check passed the automatic steps and needs a person to look. */
    public static function verificationSubmitted(\App\Models\IdentityVerification $check): void
    {
        self::toAdmins(new RezlifyEmail(
            'verification_submitted',
            "Check needed: {$check->user?->name} wants to get paid",
            'A verification is waiting for you',
            [
                "{$check->user?->name} passed the automatic BVN and live selfie checks (face match ".round((float) $check->selfie_score).'%).',
                'Look at the selfie and approve, or turn it down with a reason.',
            ],
            'Review it',
            self::adminUrl('/verifications'),
        ));
    }

    public static function verificationApproved(\App\Models\IdentityVerification $check): void
    {
        $user = $check->user;
        $ready = $user?->fresh()?->isVerified();
        self::send($user, new RezlifyEmail(
            'verification_approved',
            "You're verified on Rezlify",
            "You're verified, {$check->first_name}",
            array_values(array_filter([
                'Our team has confirmed your details.',
                $ready
                    ? 'You can now take payments: Buy now on your ads, and invoices for jobs. We pay into your bank account.'
                    : 'One more step: add your bank account, so we know where to pay you.',
                $user?->shop ? 'Your selfie is now the profile picture on your business page.' : null,
            ])),
            $ready ? 'See your account' : 'Add your bank account',
            $ready ? '/account' : '/verify',
        ));
    }

    public static function verificationRejected(\App\Models\IdentityVerification $check): void
    {
        self::send($check->user, new RezlifyEmail(
            'verification_rejected',
            'We couldn\'t confirm your details',
            'Please try again',
            [
                'Our team couldn\'t approve your verification.',
                "Why: {$check->rejection_reason}",
                'Your selfie has been deleted. You can try again any time.',
            ],
            'Try again',
            '/verify',
        ));
    }

    /** An artisan finished No. 1 somewhere (town, state, Nigeria) for a month or year. */
    public static function artisanWon(\App\Models\Shop $shop, \Illuminate\Support\Collection $awards): void
    {
        $first = $awards->first();
        $lines = $awards->map(fn ($a) => "🏆 {$a->title()} ({$a->stars} stars)")->all();
        self::send($shop->user, new RezlifyEmail(
            'artisan_won',
            "Congratulations! You're No. 1: {$first->title()}",
            "You're No. 1, {$shop->name}!",
            array_merge(
                ['Customers who booked you through Rezlify were happy, and it shows. You finished on top:'],
                $lines,
                [
                    'The badge is now on your business page for everyone to see.',
                    'Our team may reach out about a gift. Keep up the good work, and good luck this month!',
                ],
            ),
            'See your business page',
            "/shops/{$shop->slug}",
        ));
    }

    /** Staff: winners are in, gifts to send. */
    public static function awardsDecided(int $count, string $periodLabel): void
    {
        self::toAdmins(new RezlifyEmail(
            'awards_decided',
            "Artisan winners for {$periodLabel}: {$count}",
            "{$count} new winner".($count === 1 ? '' : 's')." for {$periodLabel}",
            ['The No. 1 artisans for each trade in each town, state and Nigeria are in. Decide who gets a gift and mark them as sent.'],
            'See the winners',
            self::adminUrl('/winners'),
        ));
    }

    /** "Sat 21 Nov, 2:30pm" or "Sat 21 Nov". */
    private static function bookingWhen(\App\Models\Booking $booking): string
    {
        $at = $booking->wanted_at?->copy()->setTimezone('Africa/Lagos');
        if (! $at) {
            return 'a date to agree';
        }

        return $booking->when_type === 'datetime' ? $at->format('D j M, g:ia') : $at->format('D j M Y');
    }

    /* -------------------------------- helpers -------------------------------- */

    /* --------------------------- business accounts --------------------------- */

    /** Someone applied for a business account: tell the admins, and confirm to the applicant. */
    public static function businessApplied(Shop $shop): void
    {
        $owner = $shop->user;
        $place = trim(($shop->city?->name ?? '').', '.($shop->state?->name ?? ''), ', ');

        self::toAdmins(new RezlifyEmail(
            'business_applied_admin',
            "New business account request: {$shop->name}",
            'A business wants to join',
            [
                "{$shop->name}".($place ? " in {$place}" : '').' has asked to become a business account.',
                'Applied by '.($owner?->name ?? 'a user').($owner?->email ? " ({$owner->email})" : '').'.',
                $shop->cac_number ? "They added CAC details ({$shop->cac_number}). Check the document before giving the CAC badge." : 'They did not add CAC details.',
                'Check the shop photos (including the storefront) and the address, then approve or reject.',
            ],
            'Review the request',
            self::adminUrl('/businesses'),
        ));

        self::send($owner, new RezlifyEmail(
            'business_applied',
            'We got your business account request',
            'Thanks for applying',
            [
                "We've received your request to make {$shop->name} a business account on Rezlify.",
                "Our team checks every business by hand, usually within 1–2 working days. We'll email you as soon as it's done.",
                'You can keep selling as normal in the meantime.',
            ],
            'See your request',
            '/account/business',
        ));
    }

    public static function businessApproved(Shop $shop): void
    {
        $until = $shop->subscription_ends_at;
        $free = $until && $until->isFuture()
            ? 'Your business account is free until '.$until->format('j F Y').'.'
            : null;

        self::send($shop->user, new RezlifyEmail(
            'business_approved',
            "{$shop->name} is now a business on Rezlify",
            'You\'re approved!',
            array_values(array_filter([
                "Good news: {$shop->name} is now a business account on Rezlify.",
                'Your ads now show your business name, and buyers can visit your business page with your shop photos and directions.',
                $shop->cac_verified_at ? 'We also checked your CAC certificate, so your page shows the "CAC registered" badge.' : null,
                $free,
            ])),
            'See your business page',
            "/shops/{$shop->slug}",
        ));
    }

    public static function businessRejected(Shop $shop): void
    {
        self::send($shop->user, new RezlifyEmail(
            'business_rejected',
            'Your business account request needs a change',
            'Almost there',
            [
                "We couldn't approve {$shop->name} as a business account yet.",
                'Reason: '.$shop->rejection_reason,
                'Fix this and send your request again. You can keep selling as normal in the meantime.',
            ],
            'Update your request',
            '/account/business',
        ));
    }

    public static function businessSuspended(Shop $shop): void
    {
        self::send($shop->user, new RezlifyEmail(
            'business_suspended',
            "{$shop->name}'s business account is suspended",
            'Your business account is on hold',
            [
                "We've suspended the business account for {$shop->name}.",
                'Reason: '.$shop->rejection_reason,
                'If you think this is a mistake, reply to this email or contact support.',
            ],
            'Contact us',
            '/contact',
        ));
    }

    /* ------------------------- business renewals ------------------------- */

    /** A business says it has paid by transfer: ask the admins to check the bank and confirm. */
    public static function businessRenewalRequested(Shop $shop, \App\Models\ShopRenewal $renewal): void
    {
        self::toAdmins(new RezlifyEmail(
            'business_renewal_requested_admin',
            "Payment to confirm: {$shop->name}",
            'A business says it has paid',
            array_values(array_filter([
                "{$shop->name} says it has paid ₦".number_format($renewal->amount_naira)." to renew for {$renewal->months} months.",
                'Look for a transfer with the reference '.$shop->paymentReference().($renewal->payer_name ? " or from {$renewal->payer_name}" : '').'.',
                $renewal->note ? 'Their note: '.$renewal->note : null,
                'When you find it, press Renew on their business. If you can\'t find it, decline it with a reason.',
            ])),
            'Confirm the payment',
            self::adminUrl('/payments'),
        ));
    }

    public static function sponsorSuggest(\App\Models\Listing $listing): void
    {
        $views = (int) $listing->views_count;
        self::send($listing->user, new RezlifyEmail(
            'sponsor_suggest',
            'Want more people to see your ad?',
            'Get more eyes on it',
            [
                "\"{$listing->title}\" has had {$views} ".($views === 1 ? 'view' : 'views').' so far.',
                'Sponsor it to show it in the Sponsored section as people browse. Open My ads and tap Sponsor.',
                'To stop tips like this: '.MailSender::unsubscribeUrl($listing->user),
            ],
            'Open My ads',
            '/account/ads',
        ));
    }

    public static function sponsorEnding(\App\Models\Listing $listing): void
    {
        $gained = max(0, (int) $listing->views_count - (int) $listing->sponsor_views_from);
        self::send($listing->user, new RezlifyEmail(
            'sponsor_ending',
            'Your sponsored days are about to end',
            'Ending soon',
            [
                "\"{$listing->title}\" stops being sponsored within a day.",
                "It has had {$gained} ".($gained === 1 ? 'view' : 'views').' since it was sponsored. To keep it showing, open My ads and tap Add days.',
            ],
            'Add days',
            '/account/ads',
        ));
    }

    public static function propertyStillAvailable(\App\Models\Listing $listing): void
    {
        self::send($listing->user, new RezlifyEmail(
            'property_still_available',
            'Is your property still available?',
            'Is it still available?',
            [
                "Your ad \"{$listing->title}\" has been up for a while.",
                'Open My ads and tell us within '.\App\Support\Property::GRACE_DAYS.' days, or we will hide it. Confirming is free.',
            ],
            'Confirm it',
            '/account/ads',
        ));
    }

    public static function propertyHidden(\App\Models\Listing $listing): void
    {
        self::send($listing->user, new RezlifyEmail(
            'property_hidden',
            'Your property ad is hidden for now',
            'We hid your ad',
            [
                "We didn't hear whether \"{$listing->title}\" is still available, so people can't see it for now.",
                'If it is still available, open My ads and confirm. It comes back at once, and it is free.',
            ],
            'Show it again',
            '/account/ads',
        ));
    }

    public static function businessRenewed(Shop $shop): void
    {
        self::send($shop->user, new RezlifyEmail(
            'business_renewed',
            "{$shop->name} is renewed",
            'Thank you, you\'re renewed',
            [
                "We've received your payment. {$shop->name}'s business account is now active until ".$shop->subscription_ends_at->format('j F Y').'.',
                'Your business page and the business badge on your ads are showing as normal.',
            ],
            'See your business account',
            '/account/business',
        ));
    }

    public static function businessRenewalDeclined(Shop $shop, string $reason): void
    {
        self::send($shop->user, new RezlifyEmail(
            'business_renewal_declined',
            "We couldn't confirm your payment for {$shop->name}",
            'We couldn\'t find your payment',
            [
                "We checked, but we couldn't confirm your renewal payment for {$shop->name}.",
                'Reason: '.$reason,
                'If you have paid, reply to this email with your transfer receipt and we\'ll sort it out.',
            ],
            'See your business account',
            '/account/business',
        ));
    }

    /**
     * Reminders as the end date gets close, and once it has passed.
     * $stage: 14 or 3 (days left), ended (today or just now), hidden (grace over, ads hidden).
     */
    public static function businessRenewalReminder(Shop $shop, string $stage): void
    {
        $end = $shop->subscription_ends_at;
        $grace = $shop->graceEndsAt();
        $fee = '₦'.number_format((int) AppSettings::get('business_fee_naira'));
        $months = (int) AppSettings::get('business_period_months');
        $renewLine = "Renew for {$fee} to keep it going for another {$months} months.";

        [$subject, $title, $lines] = match ($stage) {
            '14', '3' => [
                "{$shop->name}'s business account ends in {$stage} days",
                "{$stage} days left",
                ["{$shop->name}'s business account ends on ".$end->format('j F Y').'.', $renewLine],
            ],
            'ended' => [
                "{$shop->name}'s business account has ended",
                'Your business account has ended',
                [
                    "{$shop->name}'s business account ended on ".$end->format('j F Y').'.',
                    'Your ads will stay up until '.$grace->format('j F Y').'. After that they will be hidden from buyers until you renew.',
                    $renewLine,
                ],
            ],
            default => [
                "{$shop->name}'s ads are now hidden",
                'Your ads are hidden',
                [
                    "Because {$shop->name}'s business account wasn't renewed, your ads and business page are now hidden from buyers.",
                    "Nothing is deleted. Renew for {$fee} and everything shows again straight away after we confirm your payment.",
                ],
            ],
        };

        self::send($shop->user, new RezlifyEmail('business_reminder_'.$stage, $subject, $title, $lines, 'Renew now', '/account/business'));
    }

    /* ---------------------------- gallery room packs ---------------------------- */

    /** The receipt for a pack the person has just paid for. */
    public static function galleryPackReceipt(\App\Models\SiteGalleryPurchase $purchase): void
    {
        $purchase->loadMissing('user', 'gallery');
        $project = $purchase->gallery?->title ?: 'your project';
        $until = $purchase->valid_until?->timezone('Africa/Lagos')->format('j F Y');

        self::send($purchase->user, new RezlifyEmail(
            'gallery_pack_receipt',
            "Receipt: room for {$purchase->photos} pictures",
            'Your payment is confirmed',
            array_values(array_filter([
                "{$project} now has room for ".number_format($purchase->photos).' pictures'.($until ? ", until {$until}." : '.'),
                'Paid: ₦'.number_format($purchase->amount / 100).'. Reference: '.$purchase->reference.'.',
                'Your clients can keep viewing and downloading everything for as long as the project is open.',
            ])),
            'Open your galleries',
            '/account/website/galleries',
        ));
    }

    /**
     * A heads-up as a pack runs out. $stage: 7 (days left) or ended.
     * Pictures are never deleted; only new uploads go back to the free size.
     */
    public static function galleryPackReminder(\App\Models\SiteGallery $gallery, string $stage): void
    {
        $gallery->loadMissing('user');
        $free = GalleryPacks::freePhotos();
        $end = $gallery->limit_expires_at?->timezone('Africa/Lagos')->format('j F Y');

        [$subject, $title, $lines] = $stage === 'ended'
            ? [
                "Room for {$gallery->title} has ended",
                'Your extra room has ended',
                [
                    "The extra room for {$gallery->title} ended on {$end}.",
                    "Nothing is deleted and your clients can still view and download their pictures. You can add new ones only up to {$free} pictures until you add room again.",
                ],
            ]
            : [
                "Room for {$gallery->title} ends in {$stage} days",
                "{$stage} days left",
                [
                    "The extra room for {$gallery->title} ends on {$end}.",
                    "After that, nothing is deleted, but new uploads are limited to {$free} pictures until you add room again.",
                ],
            ];

        self::send($gallery->user, new RezlifyEmail('gallery_pack_reminder_'.$stage, $subject, $title, $lines, 'Add more room', '/account/website/galleries'));
    }

    /** Admin emails go to everyone in config rezlify.admin_emails. */
    /* ------------------------------- lawyers ------------------------------- */

    public static function lawyerSubmitted(\App\Models\LawyerProfile $lawyer): void
    {
        $shop = $lawyer->shop;
        self::toAdmins(new RezlifyEmail(
            'lawyer_submitted_admin',
            "Lawyer to check: {$shop->name}",
            'A lawyer wants to be listed',
            [
                "{$shop->name} sent their lawyer details: enrolment number {$lawyer->enrolment_number}, called to the bar in {$lawyer->call_year}, {$lawyer->nba_branch} branch.",
                'Check the enrolment number with the Supreme Court list or the NBA, and look at their call-to-bar certificate, then approve or turn it down.',
            ],
            'Check the lawyer',
            self::adminUrl('/lawyers'),
        ));
    }

    public static function lawyerApproved(\App\Models\LawyerProfile $lawyer): void
    {
        $fee = number_format((int) AppSettings::get('lawyer_fee_naira'));
        $months = (int) AppSettings::get('lawyer_period_months');
        self::send($lawyer->shop->user, new RezlifyEmail(
            'lawyer_approved',
            "You're verified as a lawyer on Rezlify",
            'Your lawyer details are confirmed',
            [
                "We've checked your enrolment and call to the bar. {$lawyer->shop->name} now has the Verified lawyer badge.",
                "To appear in the Lawyers directory, pay ₦{$fee} for {$months} months. Clients contact you directly; we never charge them or take anything from your fees.",
            ],
            'Pay and get listed',
            "/shops/{$lawyer->shop->slug}#lawyer",
        ));
    }

    public static function lawyerRejected(\App\Models\LawyerProfile $lawyer): void
    {
        self::send($lawyer->shop->user, new RezlifyEmail(
            'lawyer_rejected',
            "We couldn't confirm your lawyer details",
            'Please check your lawyer details',
            [
                "We couldn't confirm the lawyer details for {$lawyer->shop->name}.",
                'Reason: '.$lawyer->reason,
                'You can fix them and send them again from your business page.',
            ],
            'Send them again',
            "/shops/{$lawyer->shop->slug}#lawyer",
        ));
    }

    public static function lawyerPaymentRequested(\App\Models\LawyerProfile $lawyer, \App\Models\LawyerPayment $payment): void
    {
        self::toAdmins(new RezlifyEmail(
            'lawyer_payment_requested_admin',
            "Lawyer payment to confirm: {$lawyer->shop->name}",
            'A lawyer says they have paid',
            array_values(array_filter([
                "{$lawyer->shop->name} says they've paid ₦".number_format($payment->amount_naira)." for a {$payment->months}-month listing.",
                'Look for a transfer with the reference '.$lawyer->paymentReference().($payment->payer_name ? " or from {$payment->payer_name}" : '').'.',
                $payment->note ? 'Their note: '.$payment->note : null,
            ])),
            'Confirm the payment',
            self::adminUrl('/lawyers?status=payments'),
        ));
    }

    public static function lawyerListed(\App\Models\LawyerProfile $lawyer): void
    {
        self::send($lawyer->shop->user, new RezlifyEmail(
            'lawyer_listed',
            "You're listed in the Lawyers directory",
            'Thank you, you\'re listed',
            [
                "We've received your payment. {$lawyer->shop->name} shows in the Lawyers directory until ".$lawyer->listed_until->format('j F Y').'.',
                "We'll remind you a week before it ends.",
            ],
            'See your page',
            "/shops/{$lawyer->shop->slug}",
        ));
    }

    public static function lawyerPaymentDeclined(\App\Models\LawyerProfile $lawyer, string $reason): void
    {
        self::send($lawyer->shop->user, new RezlifyEmail(
            'lawyer_payment_declined',
            "We couldn't confirm your listing payment",
            'We couldn\'t find your payment',
            [
                "We couldn't confirm the listing payment for {$lawyer->shop->name}.",
                'Reason: '.$reason,
                'If you paid, reply to this email with your receipt and we\'ll sort it out.',
            ],
            'See your page',
            "/shops/{$lawyer->shop->slug}#lawyer",
        ));
    }

    public static function lawyerEndingSoon(\App\Models\LawyerProfile $lawyer): void
    {
        self::send($lawyer->shop->user, new RezlifyEmail(
            'lawyer_ending_soon',
            'Your Lawyers directory listing ends soon',
            'Your listing ends soon',
            [
                "{$lawyer->shop->name} leaves the Lawyers directory on ".$lawyer->listed_until->format('j F Y').'.',
                'Pay for another period to stay listed. Your business page and badge stay either way.',
            ],
            'Renew your listing',
            "/shops/{$lawyer->shop->slug}#lawyer",
        ));
    }

    /** The check on hosted websites found something. */
    public static function hostedSiteFlagged(\App\Models\HostedSite $site, string $doubt, bool $refused): void
    {
        $owner = $site->user()->first();
        self::toAdmins(new RezlifyEmail(
            'hosted_site_flagged_admin',
            ($refused ? 'Website refused: ' : 'Website to check: ').$site->name,
            $refused ? 'A website was refused' : 'A website needs a look',
            [
                $site->url().' by '.($owner?->name ?? 'an account').' ('.($owner?->email ?? 'no email').').',
                $doubt,
                $refused ? 'It did not go live.' : 'It is live. Open the hosted websites list to remove it or dismiss this.',
            ],
            'Open hosted websites',
            self::adminUrl('/hosted-sites'),
        ));
    }

    private static function toAdmins(RezlifyEmail $email): void
    {
        foreach (config('rezlify.admin_emails', []) as $address) {
            try {
                \Illuminate\Support\Facades\Notification::route('mail', $address)->notify(clone $email);
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }

    /** A book was bought: the reader gets a receipt with the way back to the download, and the author hears about the sale. */
    public static function bookSalePaid(\App\Models\BookSale $sale): void
    {
        $sale->loadMissing('book', 'author');
        $title = $sale->book?->title ?: 'your book';
        $price = '₦'.number_format($sale->amount / 100);
        $back = '/buy/'.($sale->book?->share_token ?? '').'?paid='.$sale->reference;

        if ($sale->buyer_email) {
            try {
                \Illuminate\Support\Facades\Notification::route('mail', $sale->buyer_email)->notify(new RezlifyEmail(
                    'book_sale_buyer',
                    "Your book: {$title}",
                    'Thank you for your purchase',
                    [
                        "You bought \"{$title}\" for {$price}. Reference: {$sale->reference}.",
                        'Use the button below to download your PDF. Keep this email: you can come back to the same page and download it again whenever you like.',
                    ],
                    'Download my book',
                    $back,
                ));
            } catch (\Throwable $e) {
                report($e);
            }
        }

        self::send($sale->author, new RezlifyEmail(
            'book_sale_author',
            "You sold a copy of {$title}",
            'You made a sale',
            [
                "Someone bought \"{$title}\" for {$price}.",
                'You will receive ₦'.number_format($sale->author_amount / 100).' after Rezlify\'s fee. It is paid into your bank account shortly.',
            ],
            'See my sales',
            '/account/website/books/'.$sale->sermon_book_id,
        ));
    }

    /**
     * "Write it as a book" and "Tidy with AI" take minutes, so the author is emailed when the result is ready to review,
     * or when it stopped. $what is 'write' or 'tidy'. Nothing replaces the author's own text until they choose.
     */
    public static function bookWritten(?\App\Models\SermonBook $book, string $what, bool $ok, string $why = ''): void
    {
        if (! $book) {
            return;
        }
        $book->loadMissing('user');
        $title = $book->title ?: 'your book';
        $path = '/account/website/books/'.$book->id;
        $write = $what === 'write';

        if ($ok) {
            self::send($book->user, new RezlifyEmail(
                'book_ai_ready',
                $write ? "Your book is ready: {$title}" : "Your tidied text is ready: {$title}",
                $write ? 'Your book is written' : 'Your text is tidied',
                [
                    $write
                        ? "\"{$title}\" has been written from your teaching. Open it to read it and make changes."
                        : "The tidied text for \"{$title}\" is ready. Open it to see what changed.",
                    'Nothing replaces your own text until you choose to keep the new version.',
                ],
                $write ? 'Review my book' : 'Review my text',
                $path,
            ));

            return;
        }

        self::send($book->user, new RezlifyEmail(
            'book_ai_failed',
            $write ? "We could not finish your book: {$title}" : "We could not tidy your text: {$title}",
            $write ? 'Your book stopped' : 'Your text could not be tidied',
            array_values(array_filter([
                $why !== '' ? $why : null,
                'Your own text is safe and unchanged.'.($write ? ' The chapters written so far are saved, so you can carry on writing from where it stopped.' : ''),
            ])),
            'Open my book',
            $path,
        ));
    }

    private static function send(?User $to, RezlifyEmail $email, bool $evenIfInactive = false): void
    {
        if (! $to || ! $to->email || (! $evenIfInactive && ! $to->isActive())) {
            return;
        }

        try {
            $to->notify($email);
        } catch (\Throwable $e) {
            report($e); // never let an email problem break the action
        }
    }

    /** @return array{0: ?User, 1: ?User, 2: string} */
    private static function parties(Order $order): array
    {
        $users = User::whereIn('id', [$order->buyer_id, $order->seller_id])->get()->keyBy('id');
        $title = Listing::withTrashed()->whereKey($order->listing_id)->value('title') ?? 'your item';

        // A cart: "iPhone 13 and 2 more".
        return [$users[$order->buyer_id] ?? null, $users[$order->seller_id] ?? null, $order->summaryTitle($title)];
    }

    /** A page in the admin app (radiustechdash.rezlify.com), for emails to staff. */
    private static function adminUrl(string $path): string
    {
        return rtrim((string) config('rezlify.admin.app_url'), '/').$path;
    }

    private static function naira(int $kobo): string
    {
        return '₦'.number_format(intdiv($kobo, 100));
    }
}
