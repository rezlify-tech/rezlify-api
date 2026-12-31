<?php

namespace App\Http\Controllers\Api;

use App\Enums\ListingStatus;
use App\Enums\OrderStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\City;
use App\Models\Listing;
use App\Models\Order;
use App\Models\State;
use App\Support\ImageStore;
use App\Support\Phone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

/**
 * The signed-in person's own account: profile, photo, password, email settings, and closing the account.
 */
class AccountController extends Controller
{
    /** PATCH /api/me/profile { name, phone?, bio?, state?, city? } */
    public function profile(Request $request): UserResource
    {
        $me = $request->user();

        $request->merge([
            'name' => trim((string) $request->input('name')),
            'bio' => trim((string) $request->input('bio')) ?: null,
            'phone' => $request->filled('phone') ? (Phone::normalize($request->input('phone')) ?? 'invalid') : null,
        ]);

        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:80'],
            'phone' => ['nullable', 'string', 'regex:/^\+234[789][01]\d{8}$/', Rule::unique('users', 'phone')->ignore($me->id)],
            'bio' => ['nullable', 'string', 'max:300'],
            'state' => ['nullable', 'string', 'exists:states,slug'],
            'city' => ['nullable', 'string', 'max:80'],
        ], [
            'phone.regex' => 'Enter a valid Nigerian phone number, e.g. 0803 123 4567.',
            'phone.unique' => 'This phone number is already linked to another account.',
        ]);

        // Verified sellers' names come from their ID, so they can't be changed here.
        if ($me->isVerified() && $data['name'] !== $me->name) {
            abort(422, 'Your name matches your verified ID, so it can\'t be changed. Contact us if it\'s wrong.');
        }

        $stateId = null;
        $cityId = null;
        if (! empty($data['state'])) {
            $stateId = State::where('slug', $data['state'])->value('id');
            if (! empty($data['city'])) {
                $cityId = City::where('state_id', $stateId)->where('slug', Str::slug($data['city']))->value('id');
                abort_unless($cityId, 422, 'Choose a city in the selected state.');
            }
        }

        // A new phone number isn't confirmed any more.
        if ($data['phone'] !== $me->phone) {
            $me->phone_verified_at = null;
        }

        $me->fill([
            'name' => $data['name'],
            'phone' => $data['phone'],
            'bio' => $data['bio'],
            'state_id' => $stateId,
            'city_id' => $cityId,
        ])->save();

        return new UserResource($me->fresh());
    }

    /** POST /api/me/avatar (multipart: photo) */
    public function uploadAvatar(Request $request): UserResource
    {
        $request->validate(
            ['photo' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:10240']],
            ['photo.max' => 'The photo must be 10MB or smaller.', 'photo.image' => 'Choose a photo (JPG, PNG or WebP).'],
        );

        $me = $request->user();
        $old = $me->avatar_path;

        $stored = ImageStore::store($request->file('photo'), "avatars/{$me->id}", 400, 82);
        $me->forceFill(['avatar_path' => $stored['path']])->save();

        if ($old) {
            Storage::disk(ImageStore::disk())->delete($old);
        }

        return new UserResource($me->fresh());
    }

    /** DELETE /api/me/avatar: back to initials (or the Google photo). */
    public function removeAvatar(Request $request): UserResource
    {
        $me = $request->user();
        if ($me->avatar_path) {
            Storage::disk(ImageStore::disk())->delete($me->avatar_path);
            $me->forceFill(['avatar_path' => null])->save();
        }

        return new UserResource($me->fresh());
    }

    /**
     * POST /api/me/password { current_password?, password }
     * People who signed up with Google can set a first password without a current one.
     */
    public function password(Request $request): JsonResponse
    {
        $me = $request->user();
        $hasPassword = $me->password !== null;

        $request->validate([
            'current_password' => [$hasPassword ? 'required' : 'nullable', 'string'],
            'password' => ['required', 'string', Password::min(8)->letters()->numbers()],
        ], ['current_password.required' => 'Enter your current password.']);

        if ($hasPassword && ! Hash::check((string) $request->input('current_password'), $me->password)) {
            abort(422, 'Your current password isn\'t right.');
        }

        $me->forceFill(['password' => $request->input('password')])->save();

        // Sign out everywhere else, keep this device signed in.
        $current = $me->currentAccessToken();
        $me->tokens()->when($current?->id, fn ($q, $id) => $q->whereKeyNot($id))->delete();

        return response()->json(['message' => $hasPassword ? 'Password changed.' : 'Password set. You can now sign in with your email too.']);
    }

    /** PATCH /api/me/notifications { email_chat } */
    public function notifications(Request $request): UserResource
    {
        $data = $request->validate(['email_chat' => ['required', 'boolean']]);
        $request->user()->forceFill(['email_chat_notifications' => $data['email_chat']])->save();

        return new UserResource($request->user()->fresh());
    }

    /**
     * DELETE /api/me { password? | confirm: "DELETE" }
     * Closes the account: personal details are wiped, ads come down, everyone is signed out.
     * Order and payment records stay (the law requires it), linked to "Deleted user".
     */
    public function destroy(Request $request): JsonResponse
    {
        $me = $request->user();

        if ($me->password !== null) {
            $request->validate(['password' => ['required', 'string']], ['password.required' => 'Enter your password to confirm.']);
            abort_unless(Hash::check($request->input('password'), $me->password), 422, 'That password isn\'t right.');
        } else {
            abort_unless($request->input('confirm') === 'DELETE', 422, 'Type DELETE to confirm.');
        }

        $open = [OrderStatus::PendingPayment, OrderStatus::Paid, OrderStatus::HandedOver, OrderStatus::Confirmed, OrderStatus::Disputed];
        $busy = Order::query()
            ->where(fn ($q) => $q->where('buyer_id', $me->id)->orWhere('seller_id', $me->id))
            ->whereIn('status', $open)
            ->exists();
        abort_if($busy, 422, 'You have an order in progress. Finish it (or wait for the payout) before closing your account.');

        $avatar = $me->avatar_path;

        DB::transaction(function () use ($me) {
            // Ads come down (kept hidden for order history and reports).
            Listing::where('user_id', $me->id)
                ->whereIn('status', [ListingStatus::Active, ListingStatus::Paused, ListingStatus::PendingReview, ListingStatus::Draft, ListingStatus::Rejected])
                ->get()
                ->each(fn (Listing $l) => $l->delete());

            $me->tokens()->delete();
            $me->payoutAccounts()->update(['is_default' => false]);

            // Wipe personal details. The email is freed so they can sign up again later.
            $me->forceFill([
                'name' => 'Deleted user',
                'email' => "deleted+{$me->id}@deleted.rezlify.invalid",
                'phone' => null,
                'bio' => null,
                'avatar_path' => null,
                'avatar_url' => null,
                'google_id' => null,
                'password' => null,
                'email_chat_notifications' => false,
            ])->save();

            $me->delete(); // soft delete: can't sign in, hidden everywhere
        });

        \App\Services\Hosting\Hosting::forget($me);
        \App\Services\Rezai\Projects::forget($me);

        if ($avatar) {
            Storage::disk(ImageStore::disk())->delete($avatar);
        }

        return response()->json(['message' => 'Your account has been closed.']);
    }
}
