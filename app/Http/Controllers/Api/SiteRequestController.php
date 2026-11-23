<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Shop;
use App\Models\SiteRequest;
use App\Support\Emails;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * "Talk to our experts": ask our team to build and host a custom website.
 *
 *   GET  /api/site-requests/options   the choices for the form (checkboxes, budgets, timelines)
 *   POST /api/site-requests  { name, email, phone?, business_name?, needs[], budget, timeline, details?, contact_by }
 * Signed in or not. Our team gets an email and follows up; the customer gets a copy.
 */
class SiteRequestController extends Controller
{
    public function options(): JsonResponse
    {
        $list = fn (array $map) => collect($map)->map(fn ($label, $key) => ['key' => $key, 'label' => $label])->values();

        return response()->json([
            'needs' => $list(SiteRequest::NEEDS),
            'budgets' => $list(SiteRequest::BUDGETS),
            'timelines' => $list(SiteRequest::TIMELINES),
            'contactBy' => $list(SiteRequest::CONTACT_BY),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $in = fn (array $map) => 'in:'.implode(',', array_keys($map));
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'email' => ['required', 'email', 'max:160'],
            'phone' => ['nullable', 'string', 'max:20'],
            'business_name' => ['nullable', 'string', 'max:120'],
            'needs' => ['required', 'array', 'min:1', 'max:'.count(SiteRequest::NEEDS)],
            'needs.*' => ['string', $in(SiteRequest::NEEDS)],
            'budget' => ['required', 'string', $in(SiteRequest::BUDGETS)],
            'timeline' => ['required', 'string', $in(SiteRequest::TIMELINES)],
            'details' => ['nullable', 'string', 'max:2000'],
            'contact_by' => ['required', 'string', $in(SiteRequest::CONTACT_BY)],
        ], [
            'needs.required' => 'Tick at least one thing you need.',
            'budget.required' => 'Choose a budget (or "Not sure yet").',
            'timeline.required' => 'Choose when you need it.',
        ]);

        $phone = $this->phone($data['phone'] ?? null);
        if (in_array($data['contact_by'], ['whatsapp', 'call'], true) && ! $phone) {
            throw ValidationException::withMessages(['phone' => 'Add your phone number so we can reach you.']);
        }

        $user = $request->user('sanctum');
        $siteRequest = new SiteRequest([
            'name' => trim($data['name']),
            'email' => mb_strtolower(trim($data['email'])),
            'phone' => $phone,
            'business_name' => isset($data['business_name']) && trim($data['business_name']) !== '' ? trim($data['business_name']) : null,
            'needs' => array_values(array_unique($data['needs'])),
            'budget' => $data['budget'],
            'timeline' => $data['timeline'],
            'details' => isset($data['details']) && trim($data['details']) !== '' ? trim($data['details']) : null,
            'contact_by' => $data['contact_by'],
        ]);
        $siteRequest->user_id = $user?->id;
        $siteRequest->shop_id = $user ? Shop::where('user_id', $user->id)->value('id') : null;
        $siteRequest->save();

        Emails::siteRequestReceived($siteRequest);

        return response()->json([
            'data' => $siteRequest->present(),
            'message' => "Thanks! Our team will reach you within one working day. Your reference is {$siteRequest->reference()}.",
        ], 201);
    }

    /** 0803 123 4567, +234 803 123 4567 → 08031234567. */
    private function phone(?string $value): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $value);
        if ($digits === '') {
            return null;
        }
        if (str_starts_with($digits, '234') && strlen($digits) === 13) {
            $digits = '0'.substr($digits, 3);
        }
        if (! preg_match('/^0[789][01]\d{8}$/', $digits)) {
            throw ValidationException::withMessages(['phone' => 'Enter a Nigerian phone number, e.g. 0803 123 4567.']);
        }

        return $digits;
    }
}
