<?php

namespace App\Http\Controllers\Api;

use App\Enums\ListingStatus;
use App\Enums\ReportReason;
use App\Enums\ReportStatus;
use App\Http\Controllers\Controller;
use App\Models\Conversation;
use App\Models\Listing;
use App\Models\Message;
use App\Models\ModerationLog;
use App\Models\Report;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Report an ad, a person or a chat message. Reports go to the moderators.
 * An ad reported by several different people is hidden until a moderator looks at it.
 */
class ReportController extends Controller
{
    /** Different people reporting the same live ad before it's hidden for review. */
    public const HIDE_AFTER = 3;

    /** POST /api/reports { type: listing|user|message, id, reason, details? } */
    public function store(Request $request): JsonResponse
    {
        $me = $request->user();

        $data = $request->validate([
            'type' => ['required', 'in:listing,user,message'],
            'id' => ['required', 'string', 'max:26'],
            'reason' => ['required', Rule::enum(ReportReason::class)],
            'details' => ['nullable', 'string', 'max:2000'],
        ], [
            'reason.required' => 'Choose what\'s wrong.',
        ]);

        $details = isset($data['details']) ? trim($data['details']) : null;
        if (ReportReason::from($data['reason']) === ReportReason::Other && ! $details) {
            abort(422, 'Tell us a little about what happened.');
        }

        $target = $this->target($me, $data['type'], $data['id']);

        $report = DB::transaction(function () use ($me, $data, $details, $target) {
            // One open report per person per thing: reporting again just updates it.
            $existing = Report::query()
                ->where('reporter_id', $me->id)
                ->where('reportable_type', $data['type'])
                ->where('reportable_id', (string) $target->getKey())
                ->whereIn('status', [ReportStatus::Open, ReportStatus::Reviewing])
                ->lockForUpdate()
                ->first();

            if ($existing) {
                $existing->fill(['reason' => $data['reason'], 'details' => $details ?: $existing->details])->save();

                return $existing;
            }

            $report = new Report([
                'reporter_id' => $me->id,
                'reportable_type' => $data['type'],
                'reportable_id' => (string) $target->getKey(),
                'reason' => $data['reason'],
                'details' => $details ?: null,
            ]);
            $report->forceFill(['status' => ReportStatus::Open])->save();

            return $report;
        });

        if ($target instanceof Listing) {
            $this->hideIfReportedOften($target);
        }

        return response()->json([
            'message' => "Thanks. Our team will look into it. We won't tell them who reported.",
            'id' => $report->id,
        ], $report->wasRecentlyCreated ? 201 : 200);
    }

    /** Find the thing being reported, and make sure this person is allowed to report it. */
    private function target(User $me, string $type, string $id): Listing|User|Message
    {
        if ($type === 'listing') {
            $listing = Listing::query()->whereKey($id)
                ->whereIn('status', [ListingStatus::Active, ListingStatus::Sold, ListingStatus::Paused])
                ->first();
            abort_unless($listing, 404, 'Ad not found.');
            abort_if($listing->user_id === $me->id, 422, "You can't report your own ad.");

            return $listing;
        }

        if ($type === 'user') {
            $user = User::find($id);
            abort_unless($user, 404, 'Person not found.');
            abort_if($user->id === $me->id, 422, "You can't report yourself.");

            return $user;
        }

        // A message: only from a chat you're in, and not one you sent.
        abort_unless(ctype_digit($id), 404, 'Message not found.');
        $message = Message::query()->whereKey((int) $id)->first();
        $conversation = $message ? Conversation::find($message->conversation_id) : null;
        abort_unless(
            $message && $conversation && in_array($me->id, [$conversation->buyer_id, $conversation->seller_id], true),
            404,
            'Message not found.',
        );
        abort_if($message->sender_id === $me->id, 422, "You can't report your own message.");

        return $message;
    }

    private function hideIfReportedOften(Listing $listing): void
    {
        if ($listing->status !== ListingStatus::Active) {
            return;
        }

        $reporters = Report::query()
            ->where('reportable_type', 'listing')
            ->where('reportable_id', $listing->id)
            ->whereIn('status', [ReportStatus::Open, ReportStatus::Reviewing])
            ->distinct()
            ->count('reporter_id');

        if ($reporters < self::HIDE_AFTER) {
            return;
        }

        $flags = collect($listing->risk_flags ?? [])->reject(fn ($f) => ($f['code'] ?? null) === 'reported')->values()->all();
        $flags[] = ['code' => 'reported', 'label' => "Reported by {$reporters} people. Hidden until reviewed."];

        $listing->forceFill(['status' => ListingStatus::PendingReview, 'risk_flags' => $flags])->save();
        ModerationLog::record(null, 'listing', $listing->id, 'hidden', "Reported by {$reporters} people");
    }
}
