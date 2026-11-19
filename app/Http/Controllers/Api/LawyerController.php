<?php

namespace App\Http\Controllers\Api;

use App\Enums\ShopStatus;
use App\Http\Controllers\Controller;
use App\Models\City;
use App\Models\LawyerPayment;
use App\Models\LawyerProfile;
use App\Models\Shop;
use App\Models\State;
use App\Support\AppSettings;
use App\Support\Emails;
use App\Support\LawyerPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Lawyers. Not a bookable trade: a checked profile on an approved business page, listed in the
 * Lawyers directory for a flat fee per period. Clients contact the lawyer directly; Rezlify takes
 * nothing from legal fees and charges clients nothing.
 *
 *   GET  /api/lawyers?state=&city=&area=&page=     anyone: the directory
 *   GET  /api/me/lawyer                            the owner: status, price, how to pay, options
 *   POST /api/me/lawyer   multipart                send (or send again after a "no") the details
 *   POST /api/me/lawyer/payment { payer_name?, note? }   "I've paid"
 */
class LawyerController extends Controller
{
    private const PER_PAGE = 20;

    public function index(Request $request): JsonResponse
    {
        $f = $request->validate([
            'state' => ['nullable', 'string', 'max:40'],
            'city' => ['nullable', 'string', 'max:80'],
            'area' => ['nullable', 'string', Rule::in(LawyerProfile::PRACTICE_AREAS)],
            'online' => ['nullable', 'boolean'],
            'page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $state = ! empty($f['state']) ? State::where('slug', $f['state'])->first() : null;
        $city = $state && ! empty($f['city']) ? City::where('state_id', $state->id)->where('slug', $f['city'])->first() : null;
        $online = (bool) ($f['online'] ?? false);

        $query = LawyerProfile::query()->listed()->with(LawyerPresenter::WITH)
            // Stored as JSON lists; matched like service_modes elsewhere, so it works on any database.
            ->when($f['area'] ?? null, fn ($q, $area) => $q->where('practice_areas', 'like', '%'.json_encode($area).'%'))
            ->when($online, fn ($q) => $q->where('consults', 'like', '%"online"%'))
            // A place: lawyers there, plus (unless only online was asked for) those who consult online.
            ->when($state && ! $online, fn ($q) => $q->where(fn ($w) => $w
                ->whereHas('shop', fn ($s) => $city ? $s->where('city_id', $city->id) : $s->where('state_id', $state->id))
                ->orWhere('consults', 'like', '%"online"%')));

        $page = $query->get()
            // Lawyers in the chosen place first, then by years at the bar.
            ->sortBy([
                fn ($a, $b) => (int) $this->inPlace($b, $state, $city) <=> (int) $this->inPlace($a, $state, $city),
                fn ($a, $b) => $a->call_year <=> $b->call_year,
            ])
            ->values();

        $n = (int) ($f['page'] ?? 1);

        return response()->json([
            'data' => $page->forPage($n, self::PER_PAGE)->map(fn ($p) => LawyerPresenter::public($p))->values(),
            'meta' => [
                'total' => $page->count(),
                'page' => $n,
                'lastPage' => max(1, (int) ceil($page->count() / self::PER_PAGE)),
                'state' => $state?->name,
                'city' => $city?->name,
                'practiceAreas' => LawyerProfile::PRACTICE_AREAS,
            ],
        ]);
    }

    public function mine(Request $request): JsonResponse
    {
        $shop = $this->myShop($request, mustBeApproved: false);
        $profile = $shop->lawyer()->with(['payments', 'pendingPayment'])->first();

        return response()->json(['data' => LawyerPresenter::mine($profile) + ['canApply' => $shop->status === ShopStatus::Active]]);
    }

    public function store(Request $request): JsonResponse
    {
        $shop = $this->myShop($request, mustBeApproved: true);
        $existing = $shop->lawyer()->first();
        if ($existing && $existing->status !== LawyerProfile::REJECTED) {
            abort(409, $existing->status === LawyerProfile::PENDING
                ? "We're already checking your details. We'll email you when it's done."
                : 'Your lawyer details are already confirmed.');
        }

        $year = (int) now('Africa/Lagos')->year;
        // People type numbers with spaces and dashes: "+234 803 123 4567".
        if (is_string($request->input('contact_phone'))) {
            $request->merge(['contact_phone' => preg_replace('/[\s\-().]/', '', $request->input('contact_phone'))]);
        }
        $data = $request->validate([
            'enrolment_number' => ['required', 'string', 'min:3', 'max:30', 'regex:/^[A-Za-z0-9\/\-. ]+$/'],
            'call_year' => ['required', 'integer', 'between:1960,'.$year],
            'nba_branch' => ['required', 'string', 'min:2', 'max:80'],
            'firm' => ['nullable', 'string', 'max:120'],
            'practice_areas' => ['required', 'array', 'min:1', 'max:6'],
            'practice_areas.*' => ['string', 'distinct', Rule::in(LawyerProfile::PRACTICE_AREAS)],
            'languages' => ['nullable', 'array', 'max:7'],
            'languages.*' => ['string', 'distinct', Rule::in(LawyerProfile::LANGUAGES)],
            'consults' => ['required', 'array', 'min:1'],
            'consults.*' => ['string', 'distinct', Rule::in(LawyerProfile::CONSULTS)],
            'contact_phone' => ['required', 'string', 'regex:/^(\+?234|0)[789][01]\d{8}$/'],
            'contact_email' => ['nullable', 'email', 'max:120'],
            'certificate' => [$existing ? 'nullable' : 'required', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:10240'],
        ], [
            'enrolment_number.required' => 'Enter your Supreme Court enrolment number (SCN).',
            'enrolment_number.regex' => 'Use only letters, numbers, slashes and dashes, as on your certificate.',
            'call_year.between' => 'Enter the year you were called to the bar.',
            'nba_branch.required' => 'Enter your NBA branch, e.g. Akure or Ikeja.',
            'practice_areas.required' => 'Choose at least one area of practice.',
            'practice_areas.max' => 'Choose up to 6 areas of practice.',
            'consults.required' => 'Choose how you meet clients.',
            'contact_phone.required' => 'Enter the phone number clients should call.',
            'contact_phone.regex' => 'Enter a Nigerian mobile number, e.g. 08031234567.',
            'certificate.required' => 'Upload your call-to-bar certificate.',
            'certificate.mimes' => 'Upload a PDF or a photo of the certificate.',
        ]);

        $number = strtoupper(preg_replace('/\s+/', '', $data['enrolment_number']));
        $taken = LawyerProfile::query()->where('enrolment_number', $number)->where('status', '!=', LawyerProfile::REJECTED)
            ->where('shop_id', '!=', $shop->id)->exists();
        if ($taken) {
            throw ValidationException::withMessages(['enrolment_number' => 'This enrolment number is already used on Rezlify. Contact us if it is yours.']);
        }

        $profile = $existing ?? new LawyerProfile;
        $old = $existing?->certificate_path;
        $profile->fill([
            'enrolment_number' => $number,
            'call_year' => (int) $data['call_year'],
            'nba_branch' => trim($data['nba_branch']),
            'firm' => trim((string) ($data['firm'] ?? '')) ?: null,
            'practice_areas' => array_values($data['practice_areas']),
            'languages' => array_values($data['languages'] ?? []) ?: null,
            'consults' => array_values(array_intersect(LawyerProfile::CONSULTS, $data['consults'])),
            'contact_phone' => self::phone($data['contact_phone']),
            'contact_email' => isset($data['contact_email']) ? strtolower(trim($data['contact_email'])) : null,
        ]);
        $profile->shop_id = $shop->id;
        if ($request->hasFile('certificate')) {
            // Private: only staff can open it.
            $profile->certificate_path = $request->file('certificate')->store("lawyers/{$shop->id}", 'local');
        }
        $profile->forceFill(['status' => LawyerProfile::PENDING, 'reason' => null, 'reviewed_by' => null, 'reviewed_at' => null])->save();
        if ($old && $old !== $profile->certificate_path) {
            Storage::disk('local')->delete($old);
        }

        Emails::lawyerSubmitted($profile->load('shop'));

        return response()->json([
            'data' => LawyerPresenter::mine($profile->load(['payments', 'pendingPayment'])) + ['canApply' => true],
            'message' => "Thanks! We'll check your details, usually within a working day, and email you.",
        ], 201);
    }

    public function requestPayment(Request $request): JsonResponse
    {
        $shop = $this->myShop($request, mustBeApproved: true);
        $profile = $shop->lawyer()->first();
        abort_unless($profile && $profile->status === LawyerProfile::APPROVED, 409, 'We need to confirm your lawyer details first.');
        abort_if($profile->pendingPayment()->exists(), 409, "We're already checking your payment. We'll email you as soon as it's confirmed.");

        $data = $request->validate([
            'payer_name' => ['nullable', 'string', 'max:120'],
            'note' => ['nullable', 'string', 'max:300'],
        ]);

        $payment = new LawyerPayment([
            'status' => LawyerPayment::REQUESTED,
            'amount_naira' => (int) AppSettings::get('lawyer_fee_naira'),
            'months' => (int) AppSettings::get('lawyer_period_months'),
            'payer_name' => isset($data['payer_name']) ? trim($data['payer_name']) : null,
            'note' => isset($data['note']) ? trim($data['note']) : null,
        ]);
        $payment->lawyer_profile_id = $profile->id;
        $payment->save();

        Emails::lawyerPaymentRequested($profile->load('shop'), $payment);

        return response()->json([
            'data' => LawyerPresenter::mine($profile->fresh(['payments', 'pendingPayment'])) + ['canApply' => true],
            'message' => "Thanks! We'll confirm your payment and list you, usually within a working day.",
        ], 201);
    }

    private function myShop(Request $request, bool $mustBeApproved): Shop
    {
        // Read fresh, never from relations already loaded on the user (they can be out of date).
        $shop = Shop::query()->where('user_id', $request->user()->id)->first();
        abort_unless($shop, 404, 'Set up your business page first.');
        abort_if($mustBeApproved && $shop->status !== ShopStatus::Active, 409, 'Your business page needs to be approved first.');

        return $shop;
    }

    /** 08031234567, +2348031234567 and 2348031234567 all become 08031234567. */
    private static function phone(string $raw): string
    {
        $digits = preg_replace('/\D/', '', $raw);

        return str_starts_with($digits, '234') ? '0'.substr($digits, 3) : $digits;
    }

    private function inPlace(LawyerProfile $p, ?State $state, ?City $city): bool
    {
        return $city ? $p->shop->city_id === $city->id : ($state ? $p->shop->state_id === $state->id : false);
    }
}
