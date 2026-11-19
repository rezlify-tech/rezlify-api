<?php

namespace App\Support;

use App\Models\LawyerPayment;
use App\Models\LawyerProfile;
use App\Models\Shop;

/** How a lawyer reads to the public (facts only) and to the lawyer themselves (status, payment). */
class LawyerPresenter
{
    /**
     * The public facts: no reviews, no ratings, no claims, in line with the rules lawyers
     * practise under. Their business page and the directory both use this.
     */
    public static function public(LawyerProfile $p): array
    {
        $shop = $p->shop;
        $cover = $shop->relationLoaded('photos') ? ($shop->photos->firstWhere('is_cover', true) ?? $shop->photos->first()) : null;
        $since = (int) now('Africa/Lagos')->year - $p->call_year;

        return [
            'slug' => $shop->slug,
            'name' => $shop->name,
            'firm' => $p->firm,
            'photoUrl' => $shop->logo_path ? ImageStore::url($shop->logo_path) : $cover?->url(),
            'practiceAreas' => array_values($p->practice_areas ?? []),
            'languages' => array_values($p->languages ?? []),
            'consults' => array_values($p->consults ?? []),
            'callYear' => $p->call_year,
            'yearsAtBar' => max(0, $since),
            'nbaBranch' => $p->nba_branch,
            'city' => $shop->city?->name,
            'state' => $shop->state?->name,
            'verified' => $p->status === LawyerProfile::APPROVED,
            // Lawyers don't take bookings: clients reach them directly.
            'phone' => $p->contact_phone,
            'whatsapp' => $p->contact_phone ? '234'.ltrim($p->contact_phone, '0') : null,
            'email' => $p->contact_email,
        ];
    }

    /** Everything the lawyer sees about their own listing. */
    public static function mine(?LawyerProfile $p): array
    {
        $bank = config('rezlify.business_bank');

        return [
            'profile' => $p ? [
                'status' => $p->status,
                'reason' => $p->status === LawyerProfile::REJECTED ? $p->reason : null,
                'enrolmentNumber' => $p->enrolment_number,
                'callYear' => $p->call_year,
                'nbaBranch' => $p->nba_branch,
                'firm' => $p->firm,
                'practiceAreas' => array_values($p->practice_areas ?? []),
                'languages' => array_values($p->languages ?? []),
                'consults' => array_values($p->consults ?? []),
                'contactPhone' => $p->contact_phone,
                'contactEmail' => $p->contact_email,
                'listedUntil' => $p->listed_until?->toDateString(),
                'listed' => $p->isListed(),
                'reference' => $p->paymentReference(),
                'pendingPayment' => ($pay = $p->pendingPayment) ? [
                    'requestedAt' => $pay->created_at->toIso8601String(),
                    'amountNaira' => $pay->amount_naira,
                    'payerName' => $pay->payer_name,
                ] : null,
                'lastDeclined' => ($last = $p->payments->first()) && $last->status === LawyerPayment::DECLINED ? [
                    'at' => $last->decided_at?->toIso8601String(),
                    'reason' => $last->note,
                ] : null,
            ] : null,
            'listing' => [
                'feeNaira' => (int) AppSettings::get('lawyer_fee_naira'),
                'periodMonths' => (int) AppSettings::get('lawyer_period_months'),
                'bank' => ($bank['account_number'] ?? null) ? [
                    'name' => $bank['name'],
                    'accountNumber' => $bank['account_number'],
                    'accountName' => $bank['account_name'],
                ] : null,
            ],
            'options' => [
                'practiceAreas' => LawyerProfile::PRACTICE_AREAS,
                'languages' => LawyerProfile::LANGUAGES,
            ],
        ];
    }

    /** The relations public() reads. */
    public const WITH = ['shop.photos', 'shop.city', 'shop.state'];

    public static function forShop(Shop $shop): ?array
    {
        $p = $shop->lawyer()->with(self::WITH)->first();

        return $p && $p->isListed() ? self::public($p) : null;
    }
}
