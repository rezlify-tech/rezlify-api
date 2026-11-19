<?php

namespace App\Http\Controllers\Api\Admin;

use App\Enums\ShopStatus;
use App\Enums\VerificationStatus;
use App\Http\Controllers\Controller;
use App\Models\IdentityVerification;
use App\Support\Emails;
use App\Support\ImageStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Staff: getting-paid checks that passed the automatic BVN + live selfie checks, waiting for a
 * person to look at the selfie.
 *   GET  /api/admin/verifications?status=pending|approved|rejected
 *   GET  /api/admin/verifications/{id}/selfie        the private selfie
 *   POST /api/admin/verifications/{id}/approve
 *   POST /api/admin/verifications/{id}/reject        { reason }
 */
class VerificationReviewController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $status = in_array($request->query('status'), ['approved', 'rejected'], true) ? $request->query('status') : 'pending';

        $page = IdentityVerification::query()
            ->with(['user.shop', 'user.payoutAccounts', 'reviewer'])
            ->where('status', $status)
            // Only checks a person needs to see: rejected by the automatic checks are left out.
            ->when($status !== 'pending', fn ($q) => $q->whereNotNull('reviewed_at'))
            ->orderBy($status === 'pending' ? 'created_at' : 'reviewed_at', $status === 'pending' ? 'asc' : 'desc')
            ->paginate(20);

        return response()->json([
            'data' => collect($page->items())->map(fn (IdentityVerification $v) => $this->present($v))->values(),
            'meta' => [
                'page' => $page->currentPage(),
                'lastPage' => $page->lastPage(),
                'counts' => ['pending' => IdentityVerification::where('status', 'pending')->count()],
            ],
        ]);
    }

    public function selfie(int $id): StreamedResponse
    {
        $check = IdentityVerification::findOrFail($id);
        abort_unless($check->selfie_path && Storage::disk('local')->exists($check->selfie_path), 404);

        return Storage::disk('local')->response($check->selfie_path, "selfie-{$check->id}.jpg", [
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function approve(Request $request, int $id): JsonResponse
    {
        $check = IdentityVerification::with(['user.shop', 'user.payoutAccounts'])->findOrFail($id);
        abort_unless($check->status === VerificationStatus::Pending, 409, 'This check has already been decided.');
        $user = $check->user;

        DB::transaction(function () use ($check, $request, $user) {
            $check->forceFill([
                'status' => VerificationStatus::Approved,
                'verified_at' => now(),
                'reviewed_by' => $request->user()->id,
                'reviewed_at' => now(),
            ])->save();

            // Their business page's profile picture (they agreed to this before taking it).
            $shop = $user?->shop;
            if ($shop && $shop->status === ShopStatus::Active && $check->selfie_path && Storage::disk('local')->exists($check->selfie_path)) {
                $disk = Storage::disk(ImageStore::disk());
                $path = "shops/{$shop->id}/profile-".Str::random(10).'.jpg';
                $disk->put($path, Storage::disk('local')->get($check->selfie_path), 'public');
                if ($shop->logo_path && str_starts_with($shop->logo_path, "shops/{$shop->id}/profile-")) {
                    $disk->delete($shop->logo_path);
                }
                $shop->forceFill(['logo_path' => $path])->save();
            }
        });

        $user?->refreshVerified();
        Emails::verificationApproved($check->fresh('user'));

        return response()->json(['data' => $this->present($check->fresh(['user.shop', 'user.payoutAccounts', 'reviewer'])), 'message' => 'Approved.']);
    }

    public function reject(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:500']], [
            'reason.required' => 'Tell them why, so they can fix it.',
            'reason.min' => 'Tell them a little more, so they can fix it.',
        ]);
        $check = IdentityVerification::with(['user.shop', 'user.payoutAccounts'])->findOrFail($id);
        abort_unless($check->status === VerificationStatus::Pending, 409, 'This check has already been decided.');

        if ($check->selfie_path) {
            Storage::disk('local')->delete($check->selfie_path); // not kept once turned down
        }
        $check->forceFill([
            'status' => VerificationStatus::Rejected,
            'rejection_reason' => trim($data['reason']),
            'selfie_path' => null,
            'reviewed_by' => $request->user()->id,
            'reviewed_at' => now(),
        ])->save();
        Emails::verificationRejected($check->fresh('user'));

        return response()->json(['data' => $this->present($check->fresh(['user.shop', 'user.payoutAccounts', 'reviewer'])), 'message' => 'Turned down. They can try again.']);
    }

    private function present(IdentityVerification $v): array
    {
        $user = $v->user;
        $account = $user?->payoutAccounts->firstWhere('is_default', true);
        $shop = $user?->shop;

        return [
            'id' => $v->id,
            'status' => $v->status->value,
            'submittedAt' => $v->created_at?->toIso8601String(),
            'bvnLast4' => $v->id_last4,
            'nameOnBvn' => $v->name_on_record,
            // How sure the automatic checks were (0–100).
            'faceMatch' => $v->selfie_score,
            'liveness' => $v->liveness_score,
            'hasSelfie' => $v->selfie_path !== null,
            'user' => [
                'id' => $user?->id,
                'name' => $user?->name,
                'email' => $user?->email,
                'phone' => $user?->phone,
                'joinedAt' => $user?->created_at?->toIso8601String(),
            ],
            'bankAccount' => $account ? [
                'bankName' => $account->bank_name,
                'accountName' => $account->account_name,
                'last4' => $account->account_last4,
            ] : null,
            'business' => $shop ? ['name' => $shop->name, 'slug' => $shop->slug, 'status' => $shop->status->value] : null,
            'reason' => $v->rejection_reason,
            'reviewedBy' => $v->reviewer?->name,
            'reviewedAt' => $v->reviewed_at?->toIso8601String(),
        ];
    }
}
