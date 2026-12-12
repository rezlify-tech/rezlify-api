<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Shop;
use App\Models\Site;
use App\Models\SiteEnquiry;
use App\Support\ClientIp;
use App\Support\Emails;
use App\Support\Phone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * POST /api/sites/{name}/enquiries { name, phone, email?, service?, wanted_on?, details?, website (must stay empty) }
 * A visitor writes to the business from its website. No account needed. The business gets an email.
 */
class SiteEnquiryController extends Controller
{
    /** One person can send this many a day to one website. */
    private const PER_SENDER_PER_DAY = 5;

    private const STATUSES = [SiteEnquiry::NEW, SiteEnquiry::CONTACTED, SiteEnquiry::WON, SiteEnquiry::LOST];

    public function store(Request $request, string $name): JsonResponse
    {
        $site = Site::query()->where('name', $name)->whereNotNull('published')->whereNull('suspended_at')->firstOrFail();

        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:80'],
            'phone' => ['required_unless:service,Email signup', 'nullable', 'string', 'max:30'],
            'email' => ['required_if:service,Email signup', 'nullable', 'email', 'max:160'],
            'service' => ['nullable', 'string', 'max:80'],
            'wanted_on' => ['nullable', 'date', 'after_or_equal:today', 'before:+1 year'],
            'wanted_time' => ['nullable', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'details' => ['nullable', 'string', 'max:1000'],
            'website' => ['nullable', 'string', 'max:200'],
        ], [
            'name.required' => 'Tell us your name.',
            'wanted_on.after_or_equal' => 'Pick today or a day to come.',
        ]);

        // An email signup needs only a name and an email; every other message needs a phone number.
        $phone = filled($data['phone'] ?? null) ? Phone::normalize($data['phone']) : '';
        if ($phone === null || ($phone === '' && ($data['service'] ?? null) !== 'Email signup')) {
            throw ValidationException::withMessages(['phone' => 'Enter a Nigerian mobile number, like 0803 123 4567.']);
        }

        // Bots fill the hidden "website" field: accept quietly, keep nothing.
        if (! empty($data['website'])) {
            return response()->json(['message' => 'Thank you. We will be in touch.'], 201);
        }

        $ipHash = hash('sha256', ClientIp::from($request).'|'.config('app.key'));
        $today = SiteEnquiry::query()->where('site_id', $site->id)->where('ip_hash', $ipHash)->where('created_at', '>=', now()->subDay())->count();
        abort_if($today >= self::PER_SENDER_PER_DAY, 429, 'You have sent a few messages today already. The business will be in touch.');

        $enquiry = new SiteEnquiry([
            'service' => filled($data['service'] ?? null) ? trim($data['service']) : null,
            'name' => trim($data['name']),
            'phone' => $phone,
            'email' => $data['email'] ?? null,
            'wanted_on' => $data['wanted_on'] ?? null,
            'wanted_time' => ! empty($data['wanted_on']) ? ($data['wanted_time'] ?? null) : null,
            'details' => filled($data['details'] ?? null) ? trim($data['details']) : null,
            'ip_hash' => $ipHash,
        ]);
        $enquiry->site_id = $site->id;
        $enquiry->save();

        Emails::siteEnquiryReceived($enquiry->load('site.user'));

        return response()->json(['message' => 'Thank you. '.($site->title).' will contact you soon.'], 201);
    }

    /** GET /api/me/site/enquiries?status= : the business's messages from visitors, newest first. */
    public function index(Request $request): JsonResponse
    {
        $site = $this->mySite($request);
        $status = $request->query('status');

        $list = SiteEnquiry::query()->where('site_id', $site->id)
            ->when(in_array($status, self::STATUSES, true), fn ($q) => $q->where('status', $status))
            ->latest()->latest('id')->limit(100)->get();

        $counts = SiteEnquiry::query()->where('site_id', $site->id)->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');

        return response()->json([
            'data' => $list->map(fn (SiteEnquiry $e) => self::present($e))->all(),
            'counts' => collect(self::STATUSES)->mapWithKeys(fn ($s) => [$s => (int) ($counts[$s] ?? 0)])->all(),
            'unread' => SiteEnquiry::query()->where('site_id', $site->id)->whereNull('read_at')->count(),
        ]);
    }

    /** PATCH /api/me/site/enquiries/{id} { status?, read? } : mark it contacted, won or lost, or as read. */
    public function update(Request $request, int $id): JsonResponse
    {
        $enquiry = SiteEnquiry::query()->where('site_id', $this->mySite($request)->id)->findOrFail($id);
        $data = $request->validate([
            'status' => ['nullable', Rule::in(self::STATUSES)],
            'read' => ['nullable', 'boolean'],
        ]);

        if (! empty($data['status']) && $data['status'] !== $enquiry->status) {
            $enquiry->status = $data['status'];
            $enquiry->status_changed_at = now();
        }
        if (! empty($data['status']) || ! empty($data['read'])) {
            $enquiry->read_at ??= now();
        }
        $enquiry->save();

        return response()->json(['data' => self::present($enquiry)]);
    }

    private static function present(SiteEnquiry $e): array
    {
        return [
            'id' => $e->id,
            'service' => $e->service,
            'name' => $e->name,
            'phone' => $e->phone,
            'email' => $e->email,
            'wanted_on' => $e->wanted_on?->toDateString(),
            'wanted_time' => $e->wanted_time,
            'details' => $e->details,
            'status' => $e->status,
            'is_new' => $e->read_at === null,
            'created_at' => $e->created_at?->toIso8601String(),
        ];
    }

    private function mySite(Request $request): Site
    {
        return \App\Support\OwnerSite::resolve($request);
    }
}
