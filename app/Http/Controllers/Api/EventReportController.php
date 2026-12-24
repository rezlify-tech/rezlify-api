<?php

namespace App\Http\Controllers\Api;

use App\Enums\ReportStatus;
use App\Http\Controllers\Controller;
use App\Models\EventPage;
use App\Models\Report;
use App\Support\ClientIp;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/** Anyone looking at an event or form can report it. No account needed. */
class EventReportController extends Controller
{
    /** POST /api/events/{slug}/report { reason, details?, email? } */
    public function store(Request $request, string $slug): JsonResponse
    {
        $event = EventPage::query()->where('slug', $slug)->where('status', '!=', 'draft')->live()->firstOrFail();
        $data = $request->validate([
            'reason' => ['required', 'in:scam,fake_item,offensive,other'],
            'details' => ['nullable', 'string', 'max:1000'],
            'email' => ['nullable', 'email', 'max:160'],
            'website' => ['nullable', 'string', 'max:200'],
        ], ['reason.required' => 'Choose what is wrong.', 'email.email' => 'Check your email address.']);
        $thanks = response()->json(['message' => 'Thank you. Our team will look at this page. The organiser is not told who reported it.'], 201);

        // Bots fill the hidden "website" field: accept quietly, keep nothing.
        if (! empty($data['website'])) {
            return $thanks;
        }

        $details = trim((string) ($data['details'] ?? ''));
        abort_if($data['reason'] === 'other' && $details === '', 422, 'Tell us a little about what happened.');

        // A one-way fingerprint of the visitor's address, so one visitor counts once. The address itself is not kept.
        $who = hash_hmac('sha256', ClientIp::from($request), (string) config('app.key'));
        abort_if(RateLimiter::tooManyAttempts("event-report:{$who}", 10), 429, 'You have sent a lot of reports today. Please try again tomorrow.');
        RateLimiter::hit("event-report:{$who}", 86400);

        $report = Report::query()
            ->where('reportable_type', 'event')->where('reportable_id', (string) $event->id)->where('reporter_key', $who)
            ->whereIn('status', [ReportStatus::Open, ReportStatus::Reviewing])
            ->first()
            ?? (new Report)->forceFill(['reportable_type' => 'event', 'reportable_id' => (string) $event->id, 'reporter_key' => $who, 'status' => ReportStatus::Open, 'details' => null, 'reporter_email' => null]);

        $report->forceFill([
            'reason' => $data['reason'],
            'details' => $details !== '' ? $details : $report->details,
            'reporter_email' => $data['email'] ?? $report->reporter_email,
        ])->save();

        return $thanks;
    }
}
