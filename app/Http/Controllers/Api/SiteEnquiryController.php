<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Site;
use App\Models\SiteEnquiry;
use App\Support\ClientIp;
use App\Support\Emails;
use App\Support\Phone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * POST /api/sites/{name}/enquiries { name, phone, email?, service?, wanted_on?, details?, website (must stay empty) }
 * A visitor writes to the business from its website. No account needed. The business gets an email.
 */
class SiteEnquiryController extends Controller
{
    /** One person can send this many a day to one website. */
    private const PER_SENDER_PER_DAY = 5;

    public function store(Request $request, string $name): JsonResponse
    {
        $site = Site::query()->where('name', $name)->whereNotNull('published')->whereNull('suspended_at')->firstOrFail();

        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:80'],
            'phone' => ['required', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:160'],
            'service' => ['nullable', 'string', 'max:80'],
            'wanted_on' => ['nullable', 'date', 'after_or_equal:today', 'before:+1 year'],
            'details' => ['nullable', 'string', 'max:1000'],
            'website' => ['nullable', 'string', 'max:200'],
        ], [
            'name.required' => 'Tell us your name.',
            'wanted_on.after_or_equal' => 'Pick today or a day to come.',
        ]);

        $phone = Phone::normalize($data['phone']);
        if (! $phone) {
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
            'details' => filled($data['details'] ?? null) ? trim($data['details']) : null,
            'ip_hash' => $ipHash,
        ]);
        $enquiry->site_id = $site->id;
        $enquiry->save();

        Emails::siteEnquiryReceived($enquiry->load('site.shop.user'));

        return response()->json(['message' => 'Thank you. '.($site->title).' will contact you soon.'], 201);
    }
}
