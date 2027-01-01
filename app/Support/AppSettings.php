<?php

namespace App\Support;

use App\Models\Setting;

/**
 * Business settings an admin can change from the website, without a deploy.
 * Each one has a safe range, so a typo can't break checkout (e.g. a 150% fee).
 * If an admin never saved a value, the default below (or config/rezlify.php) applies.
 */
class AppSettings
{
    /** @return array<string, array{group: string, label: string, hint: string, type: string, min?: float, max?: float, options?: array<string, string>, default: mixed}> */
    public static function definitions(): array
    {
        return [
            'fee_percent' => [
                'group' => 'Buy now fee',
                'label' => 'Fee (%)',
                'hint' => 'Taken from the seller when an order completes. Buyers pay nothing extra.',
                'type' => 'decimal', 'min' => 0, 'max' => 10,
                'default' => 1.5,
            ],
            'fee_cap_naira' => [
                'group' => 'Buy now fee',
                'label' => 'Maximum fee (₦)',
                'hint' => 'The fee never goes above this. 0 means no maximum.',
                'type' => 'integer', 'min' => 0, 'max' => 1_000_000,
                'default' => 3000,
            ],
            'buy_now_paystack' => [
                'group' => 'Buy now orders',
                'label' => 'Take Buy now payments on Paystack',
                'hint' => 'Buyers pay on Paystack, Rezlify holds the money, and sellers are paid by Paystack transfer. Only verified sellers with a bank account get the button.',
                'type' => 'choice',
                'options' => ['off' => 'Off', 'on' => 'On'],
                'default' => 'off',
            ],
            'buy_now_fee_payer' => [
                'group' => 'Buy now orders',
                'label' => 'Who pays Paystack\'s charge',
                'hint' => 'Paystack charges about 1.5% plus ₦100 on each payment, and does not return it on a refund.',
                'type' => 'choice',
                'options' => ['seller' => 'The seller (taken from the payout)', 'rezlify' => 'Rezlify'],
                'default' => 'seller',
            ],
            'payment_expires_minutes' => [
                'group' => 'Buy now orders',
                'label' => 'Time to pay (minutes)',
                'hint' => 'Unpaid orders are cancelled after this and the item goes back on sale.',
                'type' => 'integer', 'min' => 10, 'max' => 120,
                'default' => (int) config('rezlify.payments.expires_minutes', 30),
            ],
            'auto_release_hours' => [
                'group' => 'Buy now orders',
                'label' => 'Time to report a problem (hours)',
                'hint' => 'After the seller hands over, the buyer has this long. Then the seller is paid automatically.',
                'type' => 'integer', 'min' => 24, 'max' => 168,
                'default' => 48,
            ],
            'release_code_attempts' => [
                'group' => 'Buy now orders',
                'label' => 'Wrong release codes allowed',
                'hint' => 'After this many wrong codes, the buyer has to confirm in their app instead.',
                'type' => 'integer', 'min' => 3, 'max' => 10,
                'default' => (int) config('rezlify.payments.release_code_attempts', 5),
            ],
            'listings_approval' => [
                'group' => 'New ads',
                'label' => 'How new ads go live',
                'hint' => 'Smart: clean ads go live straight away, risky ones wait for a moderator.',
                'type' => 'choice',
                'options' => [
                    'auto' => 'Straight away (no checks)',
                    'smart' => 'Smart (risky ads wait for review)',
                    'manual' => 'Every ad waits for a moderator',
                ],
                'default' => (string) config('rezlify.listings.approval', 'smart'),
            ],
            'paid_publishing' => [
                'group' => 'Websites',
                'label' => 'Websites are paid to publish',
                'hint' => 'Off: websites publish for free and never expire. On: a website goes live for 6 months for the price set below, then renews. Accounts marked as free (the team) never pay. Turn this on only when the payment page is live on the website.',
                'type' => 'choice',
                'options' => [
                    'off' => 'Off (free for now)',
                    'on' => 'On (paid, 6 months each)',
                ],
                'default' => 'off',
            ],
            'website_publish_price_naira' => [
                'group' => 'Websites',
                'label' => 'Price to publish a website (₦)',
                'hint' => 'What an owner pays to put one website live for 6 months. Only used when paid publishing is On. A new price applies to payments started from now on; a payment already started keeps the price it began with.',
                'type' => 'integer', 'min' => 100, 'max' => 1_000_000,
                'default' => 9800,
            ],
            'book_publish_price_naira' => [
                'group' => 'Book publishing',
                'label' => 'Price to publish a book (₦)',
                'hint' => 'What an author pays once to publish a book and download its PDF. A new price applies to payments started from now on; a payment already started keeps the price it began with.',
                'type' => 'integer', 'min' => 100, 'max' => 100_000,
                'default' => 1000,
            ],
            'book_ai_daily_person' => [
                'group' => 'Book publishing',
                'label' => 'AI books each person can start a day',
                'hint' => 'How many new books one author can start with "Write with AI" in 24 hours. Each book uses about ten requests of the writing service, so keep it low while the service is free. 0 switches the AI writer off.',
                'type' => 'integer', 'min' => 0, 'max' => 50,
                'default' => 3,
            ],
            'book_ai_daily_all' => [
                'group' => 'Book publishing',
                'label' => 'AI books the whole site can start a day',
                'hint' => 'The most new AI books everyone together can start in 24 hours. When it is reached, authors are asked to come back tomorrow. 0 switches the AI writer off.',
                'type' => 'integer', 'min' => 0, 'max' => 1000,
                'default' => 25,
            ],
            'video_ai_daily_person' => [
                'group' => 'Video maker',
                'label' => 'Videos each person can make a day',
                'hint' => 'How many video scripts one person can ask the AI for in a day. Each one uses a single request of the writing service. 0 switches the video maker off.',
                'type' => 'integer', 'min' => 0, 'max' => 100,
                'default' => 10,
            ],
            'video_ai_daily_all' => [
                'group' => 'Video maker',
                'label' => 'Videos the whole site can make a day',
                'hint' => 'The most video scripts everyone together can ask for in a day. 0 switches the video maker off.',
                'type' => 'integer', 'min' => 0, 'max' => 5000,
                'default' => 100,
            ],
            'business_subscriptions' => [
                'group' => 'Business accounts',
                'label' => 'Business accounts are paid',
                'hint' => 'Off: business accounts are free and never expire, and nobody sees prices, end dates or renewals. When you turn it on, every business gets the free months below, counted from that day.',
                'type' => 'choice',
                'options' => [
                    'off' => 'Off (free for now)',
                    'on' => 'On (free months, then a fee)',
                ],
                'default' => 'off',
            ],
            'business_trial_months' => [
                'group' => 'Business accounts',
                'label' => 'Free months after approval',
                'hint' => 'New business accounts are free for this long, then they pay to renew.',
                'type' => 'integer', 'min' => 0, 'max' => 24,
                'default' => 6,
            ],
            'business_period_months' => [
                'group' => 'Business accounts',
                'label' => 'Months per renewal',
                'hint' => 'How long each paid renewal lasts.',
                'type' => 'integer', 'min' => 1, 'max' => 24,
                'default' => 6,
            ],
            'business_fee_naira' => [
                'group' => 'Business accounts',
                'label' => 'Renewal price (₦)',
                'hint' => 'What a business pays for each renewal period.',
                'type' => 'integer', 'min' => 0, 'max' => 1_000_000,
                'default' => 10000,
            ],
            'business_grace_days' => [
                'group' => 'Business accounts',
                'label' => 'Days to renew after it ends',
                'hint' => 'After a business account ends, its ads stay up this many days. Then they are hidden until it renews.',
                'type' => 'integer', 'min' => 0, 'max' => 30,
                'default' => 7,
            ],
            'bookings_paystack' => [
                'group' => 'Bookings (artisans)',
                'label' => 'Take booking and package payments on Paystack',
                'hint' => 'Customers pay on Paystack, Rezlify holds the money, and artisans are paid by Paystack transfer.',
                'type' => 'choice',
                'options' => ['off' => 'Off', 'on' => 'On'],
                'default' => 'off',
            ],
            'bookings_fee_payer' => [
                'group' => 'Bookings (artisans)',
                'label' => 'Who pays Paystack\'s charge',
                'hint' => 'Paystack charges about 1.5% plus ₦100 on each payment, and does not return it on a refund.',
                'type' => 'choice',
                'options' => ['artisan' => 'The artisan (taken from the payout)', 'rezlify' => 'Rezlify'],
                'default' => 'artisan',
            ],
            'booking_fee_naira' => [
                'group' => 'Bookings (artisans)',
                'label' => 'Rezlify fee per job (₦)',
                'hint' => 'Taken from what the artisan receives when a paid job completes.',
                'type' => 'integer', 'min' => 0, 'max' => 10_000,
                'default' => 100,
            ],
            'booking_charge_naira' => [
                'group' => 'Bookings (artisans)',
                'label' => 'Payment charge customers pay (₦)',
                'hint' => 'Added to what the customer pays, to cover the bank\'s charge for the transfer. 0 for none. Not refunded.',
                'type' => 'integer', 'min' => 0, 'max' => 5_000,
                'default' => 0,
            ],
            'booking_min_naira' => [
                'group' => 'Bookings (artisans)',
                'label' => 'Smallest invoice (₦)',
                'hint' => 'Artisans can\'t send an invoice for less than this, so the fee never eats a small job.',
                'type' => 'integer', 'min' => 100, 'max' => 100_000,
                'default' => 500,
            ],
            'booking_release_hours' => [
                'group' => 'Bookings (artisans)',
                'label' => 'Time to report a problem (hours)',
                'hint' => 'After the artisan marks the job done, the customer has this long. Then the artisan is paid automatically.',
                'type' => 'integer', 'min' => 12, 'max' => 168,
                'default' => 48,
            ],
            'site_online_payments' => [
                'group' => 'Website orders',
                'label' => 'Customers can pay online on business websites',
                'hint' => 'On: customers pay by card or bank on Paystack and the business is paid after the order is done. Off: orders are settled directly with the business. Rezlify\'s own charges (publishing, gallery packs) are not affected.',
                'type' => 'choice',
                'options' => [
                    'on' => 'On',
                    'off' => 'Off (settle with the business)',
                ],
                'default' => 'on',
            ],
            'event_ticket_fee_percent' => [
                'group' => 'Event tickets',
                'label' => 'Rezlify commission on paid tickets (%)',
                'hint' => 'Kept from each ticket sold. Free events and forms are never charged.',
                'type' => 'decimal', 'min' => 0, 'max' => 20,
                'default' => 2,
            ],
            'event_ticket_fee_payer' => [
                'group' => 'Event tickets',
                'label' => 'Who pays Paystack\'s charge',
                'hint' => 'Paystack charges Rezlify for every payment.',
                'type' => 'choice',
                'options' => [
                    'owner' => 'The organiser (taken from the payout)',
                    'rezlify' => 'Rezlify',
                ],
                'default' => 'owner',
            ],
            'event_release_when' => [
                'group' => 'Event tickets',
                'label' => 'When organisers are paid',
                'hint' => 'Paying after the event protects buyers if it never holds.',
                'type' => 'choice',
                'options' => [
                    'after_event' => 'After the event',
                    'after_sale' => 'After each sale',
                ],
                'default' => 'after_event',
            ],
            'event_line_per_minute' => [
                'group' => 'Event tickets',
                'label' => 'Waiting line: bookings let in per minute',
                'hint' => 'Counted across all events. When more arrive, they wait their turn. Set it from a load test. 0 turns the line off.',
                'type' => 'integer', 'min' => 0, 'max' => 6000,
                'default' => 120,
            ],
            'event_release_hours' => [
                'group' => 'Event tickets',
                'label' => 'Waiting time before paying (hours)',
                'hint' => 'Counted from the end of the event, or from the sale.',
                'type' => 'integer', 'min' => 0, 'max' => 168,
                'default' => 24,
            ],
            'site_order_fee_percent' => [
                'group' => 'Website orders',
                'label' => 'Rezlify fee on website orders (%)',
                'hint' => 'Kept from what the business receives when a customer pays online. 0 means Rezlify keeps nothing.',
                'type' => 'decimal', 'min' => 0, 'max' => 20,
                'default' => 0,
            ],
            'site_order_fee_payer' => [
                'group' => 'Website orders',
                'label' => 'Who pays Paystack\'s charge',
                'hint' => 'Paystack charges Rezlify for every card payment. Choose whether that comes out of the business\'s payout or Rezlify absorbs it.',
                'type' => 'choice',
                'options' => [
                    'owner' => 'The business (taken from the payout)',
                    'rezlify' => 'Rezlify (the business gets the full amount)',
                ],
                'default' => 'owner',
            ],
            'site_order_release_hours' => [
                'group' => 'Website orders',
                'label' => 'Hours before the business is paid',
                'hint' => 'After the business marks an order done, Rezlify waits this long, then pays them. 0 pays straight away.',
                'type' => 'integer', 'min' => 0, 'max' => 168,
                'default' => 24,
            ],
            'book_sale_fee_percent' => [
                'group' => 'Book sales',
                'label' => 'Rezlify fee on book sales (%)',
                'hint' => 'Kept from the price when a reader buys a book from an author\'s website. The rest goes to the author.',
                'type' => 'decimal', 'min' => 0, 'max' => 30,
                'default' => 5,
            ],
            'book_sale_fee_payer' => [
                'group' => 'Book sales',
                'label' => 'Who pays Paystack\'s charge on a book sale',
                'hint' => 'Paystack charges Rezlify for every card payment. Choose whether that comes out of the author\'s share or Rezlify absorbs it.',
                'type' => 'choice',
                'options' => [
                    'author' => 'The author (taken from their share)',
                    'rezlify' => 'Rezlify (the author gets the price minus the fee above)',
                ],
                'default' => 'author',
            ],
            'book_sale_release_hours' => [
                'group' => 'Book sales',
                'label' => 'Hours before the author is paid',
                'hint' => 'After a reader pays, Rezlify waits this long, then pays the author. 0 pays straight away.',
                'type' => 'integer', 'min' => 0, 'max' => 168,
                'default' => 24,
            ],
            'site_enquiry_reminder_hours' => [
                'group' => 'Website orders',
                'label' => 'Hours before we remind a business of an enquiry',
                'hint' => 'If a visitor writes to a business from its website and the business has not marked it seen or answered it after this long, we email the business once more. 0 turns reminders off.',
                'type' => 'integer', 'min' => 0, 'max' => 72,
                'default' => 3,
            ],
            'award_min_stars' => [
                'group' => 'Bookings (artisans)',
                'label' => 'Stars needed to win a month',
                'hint' => 'The No. 1 in a town, state or Nigeria only wins (badge, email, gift list) with at least this many stars that month. A year needs 4 times as many.',
                'type' => 'integer', 'min' => 1, 'max' => 100,
                'default' => 3,
            ],
            'seller_verification' => [
                'group' => 'Seller verification',
                'label' => 'ID check and bank accounts',
                'hint' => 'While paused, anyone who tries to get verified sees "Coming soon, our developers are working on it".',
                'type' => 'choice',
                'options' => [
                    'paused' => 'Paused (coming soon)',
                    'open' => 'Open (sellers can get verified)',
                ],
                'default' => config('rezlify.verification.open') ? 'open' : 'paused',
            ],
            'lawyer_fee_naira' => [
                'group' => 'Lawyers',
                'label' => 'Listing price (₦)',
                'hint' => 'What a lawyer pays to be listed in the Lawyers directory for one period. Clients are never charged, and we take nothing from legal fees.',
                'type' => 'integer', 'min' => 0, 'max' => 1_000_000,
                'default' => 10000,
            ],
            'lawyer_period_months' => [
                'group' => 'Lawyers',
                'label' => 'Months per listing',
                'hint' => 'How long each paid listing lasts.',
                'type' => 'integer', 'min' => 1, 'max' => 24,
                'default' => 6,
            ],
            'loading_screen' => [
                'group' => 'Loading screen',
                'label' => 'Loading screen on phones',
                'hint' => 'The see-through screen with the moving logo that shows for a moment when someone taps a link on a phone. Off: pages simply change, with no screen in between.',
                'type' => 'choice',
                'options' => [
                    'off' => 'Off (hidden)',
                    'on' => 'On (shown on phones)',
                ],
                'default' => 'off',
            ],
            'feed' => [
                'group' => 'Feed',
                'label' => 'Feed of posts',
                'hint' => 'Posts, likes and comments from people and businesses. While off, the feed and every post are hidden and nobody can post; nothing is deleted.',
                'type' => 'choice',
                'options' => [
                    'off' => 'Off (hidden)',
                    'on' => 'On (in the menu)',
                ],
                'default' => 'off',
            ],
            'meetings' => [
                'group' => 'Meetings',
                'label' => 'Starting video meetings',
                'hint' => 'While off, nobody can start a meeting. Meetings already running carry on.',
                'type' => 'choice',
                'options' => ['on' => 'On', 'off' => 'Off'],
                'default' => 'on',
            ],
            'meeting_minutes' => [
                'group' => 'Meetings',
                'label' => 'Meeting time per account per day (minutes)',
                'hint' => 'Each account can host meetings for this long each day (Lagos time). It counts from when someone else joins until the meeting ends, so a meeting that ends early leaves time for another.',
                'type' => 'integer', 'min' => 10, 'max' => 120,
                'default' => 35,
            ],
            'meeting_max_people' => [
                'group' => 'Meetings',
                'label' => 'People per meeting',
                'hint' => 'Including the person who starts it. Video goes browser to browser, so more than 4 gets slow on mobile data.',
                'type' => 'integer', 'min' => 2, 'max' => 6,
                'default' => 4,
            ],
            'gallery_free_photos' => [
                'group' => 'Gallery packs',
                'label' => 'Free pictures per project',
                'hint' => 'Every client project holds this many pictures for free. A pack adds room on top.',
                'type' => 'integer', 'min' => 1, 'max' => 200,
                'default' => (int) config('rezlify.galleries.free_photos', 20),
            ],
            'flyer_mark_price_naira' => [
                'group' => 'I will be attending',
                'label' => 'Price to remove "Made with Rezlify" (₦)',
                'hint' => 'Paid once by the organiser for one event, form or flyer; every guest picture for it then comes out without the mark. Use at least ₦50, or 0 to sell none.',
                'type' => 'integer', 'min' => 0, 'max' => 100_000,
                'default' => 500,
            ],
            'sponsor_ads' => [
                'group' => 'Sponsored ads',
                'label' => 'Sellers can pay to sponsor an ad',
                'hint' => 'Off hides the button. Ads already sponsored run to the end. Prices and days are on the Sponsored ads page.',
                'type' => 'choice', 'options' => ['on' => 'On', 'off' => 'Off'], 'default' => 'on',
            ],
            'sponsor_block_every' => [
                'group' => 'Sponsored ads',
                'label' => 'Show the sponsored block after every this many ads',
                'hint' => 'Home page, search and category pages.',
                'type' => 'integer', 'min' => 4, 'max' => 40, 'default' => 8,
            ],
            'sponsor_block_size' => [
                'group' => 'Sponsored ads',
                'label' => 'Ads in each sponsored block',
                'hint' => 'Sponsored ads take turns.',
                'type' => 'integer', 'min' => 2, 'max' => 8, 'default' => 4,
            ],
            'sponsor_remind_views' => [
                'group' => 'Sponsored ads',
                'label' => 'Suggest sponsoring ads with fewer views than',
                'hint' => 'Checked 3 days after posting: a note in My ads and one email, at most one a month for each seller. 0 turns it off.',
                'type' => 'integer', 'min' => 0, 'max' => 10000, 'default' => 20,
            ],
            'property_upload_fee_naira' => [
                'group' => 'Property',
                'label' => 'Fee to post one property (₦)',
                'hint' => '0 makes posting free. Otherwise use at least ₦50. Each new property pays once; editing it is free.',
                'type' => 'integer', 'min' => 0, 'max' => 100_000,
                'default' => 0,
            ],
            'property_confirm_days' => [
                'group' => 'Property',
                'label' => 'Days before asking "still available?"',
                'hint' => 'The poster then has 5 days to answer before the ad is hidden. Confirming is free.',
                'type' => 'integer', 'min' => 7, 'max' => 365,
                'default' => 60,
            ],
            'ai_site_builds_free' => [
                'group' => 'Extra AI tries',
                'label' => 'Free AI website builds a day',
                'hint' => 'After these, the person pays the price below to build more that day.',
                'type' => 'integer', 'min' => 1, 'max' => 50,
                'default' => 3,
            ],
            'ai_topup_price_naira' => [
                'group' => 'Extra AI tries',
                'label' => 'Price of extra AI tries (₦)',
                'hint' => 'Offered when someone has used the day\'s free AI tries. Use at least ₦50, or 0 to sell none. A payment already started keeps the price it began with.',
                'type' => 'integer', 'min' => 0, 'max' => 100_000,
                'default' => 200,
            ],
            'ai_topup_uses' => [
                'group' => 'Extra AI tries',
                'label' => 'Tries that price buys',
                'hint' => 'For the one AI feature that ran out, to use within 24 hours. This applies to website builds and writing, event and form fills, ad help, books and video scripts.',
                'type' => 'integer', 'min' => 1, 'max' => 100,
                'default' => 5,
            ],
            'rezai_free_daily' => [
                'group' => 'Rezlify AI',
                'label' => 'Free credits a day',
                'hint' => 'Given to everyone each day. Unused ones are lost.',
                'type' => 'integer', 'min' => 0, 'max' => 100,
                'default' => 5,
            ],
            'rezai_free_monthly' => [
                'group' => 'Rezlify AI',
                'label' => 'Most free credits a month',
                'hint' => 'Free credits stop for the rest of the month after this many.',
                'type' => 'integer', 'min' => 0, 'max' => 3000,
                'default' => 20,
            ],
            'rezai_cost_new' => [
                'group' => 'Rezlify AI',
                'label' => 'Credits for a new website',
                'hint' => 'Taken when a website is built for the first time.',
                'type' => 'integer', 'min' => 1, 'max' => 100,
                'default' => 5,
            ],
            'rezai_cost_change' => [
                'group' => 'Rezlify AI',
                'label' => 'Credits for a change',
                'hint' => 'Taken for each change asked for in the chat. Changing words and photos by hand is free.',
                'type' => 'integer', 'min' => 1, 'max' => 100,
                'default' => 1,
            ],
            'rezai_pack_small_price' => [
                'group' => 'Rezlify AI',
                'label' => 'Small pack: price (₦)',
                'hint' => '0 hides this pack. A payment already started keeps its price.',
                'type' => 'integer', 'min' => 0, 'max' => 1000000,
                'default' => 2000,
            ],
            'rezai_pack_small_credits' => [
                'group' => 'Rezlify AI',
                'label' => 'Small pack: credits',
                'hint' => 'Last 12 months.',
                'type' => 'integer', 'min' => 1, 'max' => 10000,
                'default' => 10,
            ],
            'rezai_pack_medium_price' => [
                'group' => 'Rezlify AI',
                'label' => 'Medium pack: price (₦)',
                'hint' => '0 hides this pack.',
                'type' => 'integer', 'min' => 0, 'max' => 1000000,
                'default' => 5000,
            ],
            'rezai_pack_medium_credits' => [
                'group' => 'Rezlify AI',
                'label' => 'Medium pack: credits',
                'hint' => 'Last 12 months.',
                'type' => 'integer', 'min' => 1, 'max' => 10000,
                'default' => 30,
            ],
            'rezai_pack_large_price' => [
                'group' => 'Rezlify AI',
                'label' => 'Large pack: price (₦)',
                'hint' => '0 hides this pack.',
                'type' => 'integer', 'min' => 0, 'max' => 1000000,
                'default' => 10000,
            ],
            'rezai_pack_large_credits' => [
                'group' => 'Rezlify AI',
                'label' => 'Large pack: credits',
                'hint' => 'Last 12 months.',
                'type' => 'integer', 'min' => 1, 'max' => 10000,
                'default' => 70,
            ],
            'rezai_plan_price' => [
                'group' => 'Rezlify AI',
                'label' => 'Monthly plan: price (₦)',
                'hint' => '0 hides the plan. People already on it keep the price they agreed to.',
                'type' => 'integer', 'min' => 0, 'max' => 1000000,
                'default' => 5000,
            ],
            'rezai_plan_credits' => [
                'group' => 'Rezlify AI',
                'label' => 'Monthly plan: credits a month',
                'hint' => 'Unused ones carry over for one month.',
                'type' => 'integer', 'min' => 1, 'max' => 10000,
                'default' => 35,
            ],
            'gallery_pack_months' => [
                'group' => 'Gallery packs',
                'label' => 'Months a pack lasts',
                'hint' => 'After this, the project goes back to the free size. Pictures are kept and clients can still see them; new ones can only be added up to the free size until the pack is renewed.',
                'type' => 'integer', 'min' => 1, 'max' => 36,
                'default' => 12,
            ],
            'gallery_pack_small_photos' => [
                'group' => 'Gallery packs',
                'label' => 'Small pack: pictures',
                'hint' => 'How many pictures one project holds with this pack.',
                'type' => 'integer', 'min' => 1, 'max' => 100_000,
                'default' => 300,
            ],
            'gallery_pack_small_price' => [
                'group' => 'Gallery packs',
                'label' => 'Small pack: price (₦)',
                'hint' => 'What it costs for one project. 0 hides the pack.',
                'type' => 'integer', 'min' => 0, 'max' => 10_000_000,
                'default' => 5000,
            ],
            'gallery_pack_medium_photos' => [
                'group' => 'Gallery packs',
                'label' => 'Medium pack: pictures',
                'hint' => 'How many pictures one project holds with this pack.',
                'type' => 'integer', 'min' => 1, 'max' => 100_000,
                'default' => 1000,
            ],
            'gallery_pack_medium_price' => [
                'group' => 'Gallery packs',
                'label' => 'Medium pack: price (₦)',
                'hint' => 'What it costs for one project. 0 hides the pack.',
                'type' => 'integer', 'min' => 0, 'max' => 10_000_000,
                'default' => 12000,
            ],
            'gallery_pack_large_photos' => [
                'group' => 'Gallery packs',
                'label' => 'Large pack: pictures',
                'hint' => 'How many pictures one project holds with this pack.',
                'type' => 'integer', 'min' => 1, 'max' => 100_000,
                'default' => 3000,
            ],
            'gallery_pack_large_price' => [
                'group' => 'Gallery packs',
                'label' => 'Large pack: price (₦)',
                'hint' => 'What it costs for one project. 0 hides the pack.',
                'type' => 'integer', 'min' => 0, 'max' => 10_000_000,
                'default' => 30000,
            ],
        ];
    }

    public static function get(string $key): mixed
    {
        $def = static::definitions()[$key] ?? throw new \InvalidArgumentException("Unknown setting {$key}");
        $raw = Setting::get($key);

        if ($raw === null || $raw === '') {
            return $def['default'];
        }

        return match ($def['type']) {
            'integer' => (int) $raw,
            'decimal' => (float) $raw,
            default => isset($def['options'][$raw]) ? $raw : $def['default'],
        };
    }

    /** Can sellers verify their ID and add a bank account right now? */
    /** The feed of posts is switched on. */
    public static function feedOn(): bool
    {
        return static::get('feed') === 'on';
    }

    /** Show the see-through loading screen on phones while a page opens. Off unless an admin turns it on. */
    public static function loadingScreenOn(): bool
    {
        return static::get('loading_screen') === 'on';
    }

    public static function verificationOpen(): bool
    {
        return static::get('seller_verification') === 'open';
    }

    /** Do businesses pay to stay listed? While off, they're free and never expire. */
    public static function subscriptionsOn(): bool
    {
        return static::get('business_subscriptions') === 'on';
    }

    /** Laravel validation rules for each setting, for the admin form. */
    public static function rules(): array
    {
        $rules = [];
        foreach (static::definitions() as $key => $def) {
            $rules[$key] = match ($def['type']) {
                'integer' => ['sometimes', 'integer', "min:{$def['min']}", "max:{$def['max']}"],
                'decimal' => ['sometimes', 'numeric', "min:{$def['min']}", "max:{$def['max']}", 'decimal:0,2'],
                default => ['sometimes', 'string', 'in:'.implode(',', array_keys($def['options']))],
            };
        }

        return $rules;
    }
}
