<?php

namespace App\Services\Moderation;

use App\Enums\ListingStatus;
use App\Models\Listing;

/**
 * Looks for the usual signs of a scam or a rule-breaking ad.
 * Each problem becomes a flag; an ad with any flag waits for a moderator
 * (in "smart" approval mode). Clean ads go live straight away.
 */
class ListingRiskChecker
{
    /** A price below this share of the usual price for the same item looks too good to be true. */
    private const LOW_PRICE_RATIO = 0.4;

    /** Words that usually mean fakes or off-platform deals. */
    private const SUSPICIOUS_WORDS = [
        'replica', 'clone', 'master copy', 'first copy', 'fake', 'unlocked icloud', 'icloud locked',
        'bypass', 'stolen', 'no receipt no wahala', 'western union', 'gift card', 'crypto only', 'usdt',
    ];

    /** Phrases that push buyers to pay outside Rezlify. */
    private const PAYMENT_PHRASES = [
        'pay to', 'pay into', 'transfer to', 'send money', 'make payment to', 'payment before',
        'pay before', 'pay first', 'deposit first', 'account number', 'acct no', 'acc no', 'a/c',
        'opay', 'palmpay', 'moniepoint', 'kuda',
    ];

    /**
     * @return array<int, array{code: string, label: string}>
     */
    public function check(Listing $listing): array
    {
        $flags = [];
        $text = mb_strtolower($listing->title.' '.$listing->description);

        if ($this->hasContactInfo($text)) {
            $flags[] = ['code' => 'contact_info', 'label' => 'Phone number, email or WhatsApp in the ad. Buyers should chat on Rezlify.'];
        }

        if ($this->mentionsOffPlatformPayment($text)) {
            $flags[] = ['code' => 'off_platform_payment', 'label' => 'Asks buyers to pay outside Rezlify (bank transfer, account number).'];
        }

        if ($word = $this->suspiciousWord($text)) {
            $flags[] = ['code' => 'suspicious_words', 'label' => "Mentions \"{$word}\", often used for fakes or scams."];
        }

        // Free items are cheap on purpose, so the "too cheap" check doesn't apply.
        if (! $listing->isFree() && ($typical = $this->typicalPrice($listing))) {
            if ($listing->price < $typical * self::LOW_PRICE_RATIO) {
                $flags[] = [
                    'code' => 'price_too_low',
                    'label' => sprintf(
                        'Price is much lower than similar ads (usually around ₦%s).',
                        number_format(intdiv($typical, 100))
                    ),
                ];
            }
        }

        $seller = $listing->user;
        if ($seller && $seller->created_at?->gt(now()->subDays(7))) {
            $recent = $seller->listings()->where('created_at', '>=', now()->subDay())->count();
            if ($recent > 3) {
                $flags[] = ['code' => 'new_account_burst', 'label' => "New account posting a lot quickly ({$recent} ads in 24 hours)."];
            }
        }

        if ($this->isDuplicate($listing)) {
            $flags[] = ['code' => 'duplicate', 'label' => 'The seller already has a live or pending ad with the same title.'];
        }

        return $flags;
    }

    private function hasContactInfo(string $text): bool
    {
        // Nigerian numbers written in any common way: 0803 123 4567, +234 803..., 080-3123-4567
        $digitsOnly = preg_replace('/[\s\-\.\(\)]/', '', $text);
        if (preg_match('/(\+?234|0)[789][01]\d{8}/', $digitsOnly)) {
            return true;
        }

        if (preg_match('/[a-z0-9._%+-]+@[a-z0-9.-]+\.[a-z]{2,}/', $text)) {
            return true;
        }

        return (bool) preg_match('/\b(whatsapp|whats app|watsapp|wa\.me|telegram|call me on|text me on|dm me on|ig:|instagram\.com)\b/', $text);
    }

    private function mentionsOffPlatformPayment(string $text): bool
    {
        foreach (self::PAYMENT_PHRASES as $phrase) {
            if (preg_match('/\b'.preg_quote($phrase, '/').'\b/', $text)) {
                return true;
            }
        }

        // A bare 10-digit number is usually a bank account number (NUBAN). Phone numbers have 11 digits.
        return (bool) preg_match('/(?<![\d,.])\d{10}(?![\d,.])/', $text);
    }

    private function suspiciousWord(string $text): ?string
    {
        foreach (self::SUSPICIOUS_WORDS as $word) {
            if (preg_match('/\b'.preg_quote($word, '/').'\b/', $text)) {
                return $word;
            }
        }

        return null;
    }

    /**
     * The median price of live ads for the same item: same model if we have enough,
     * otherwise same brand in the same category. Null when there isn't enough data to judge.
     */
    private function typicalPrice(Listing $listing): ?int
    {
        $specs = $listing->specs ?? [];

        $base = fn () => Listing::query()
            ->where('status', ListingStatus::Active)
            ->where('category_id', $listing->category_id)
            ->where('condition', $listing->condition)
            ->whereKeyNot($listing->id)
            ->where('created_at', '>=', now()->subMonths(6));

        $candidates = [];
        if (! empty($specs['model'])) {
            $candidates[] = $base()->where('specs->model', $specs['model']);
        }
        if (! empty($specs['brand'])) {
            $candidates[] = $base()->where('specs->brand', $specs['brand']);
        }

        foreach ($candidates as $query) {
            $prices = $query->orderBy('price')->limit(200)->pluck('price')->all();
            if (count($prices) >= 5) {
                return (int) $prices[intdiv(count($prices), 2)];
            }
        }

        return null;
    }

    private function isDuplicate(Listing $listing): bool
    {
        return Listing::query()
            ->where('user_id', $listing->user_id)
            ->whereKeyNot($listing->id)
            ->whereIn('status', [ListingStatus::Active, ListingStatus::PendingReview])
            ->whereRaw('LOWER(title) = ?', [mb_strtolower($listing->title)])
            ->exists();
    }
}
