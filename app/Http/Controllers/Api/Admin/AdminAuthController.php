<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\StaffActivity;
use App\Models\User;
use App\Support\ClientIp;
use App\Support\Emails;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Signing in to the admin app (radiustechdash.rezlify.com), in two steps:
 *   POST /api/admin-auth/login   { email, password }   → a 6-digit code is emailed; returns a challenge
 *   POST /api/admin-auth/verify  { challenge, code }   → an admin session (token) for a few hours
 *   POST /api/admin-auth/resend  { challenge }         → a new code (once a minute)
 *   POST /api/admin-auth/logout                        → ends this admin session
 * Only active staff can sign in. A code works once, for 10 minutes, and 5 wrong tries end it.
 */
class AdminAuthController extends Controller
{
    public const ABILITY = 'admin-2fa';

    private const CODE_MINUTES = 10;

    private const MAX_TRIES = 5;

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);
        $user = User::where('email', Str::lower(trim($data['email'])))->first();

        // One message for every failure, so nobody can find out who is staff.
        if (! $user || ! $user->password || ! Hash::check($data['password'], $user->password) || ! $user->isStaff() || ! $user->isActive()) {
            throw ValidationException::withMessages(['email' => "These details don't match a staff account."]);
        }

        $challenge = Str::random(48);
        $this->sendCode($user, $challenge);

        return response()->json([
            'challenge' => $challenge,
            'email' => self::mask($user->email),
            'expiresInMinutes' => self::CODE_MINUTES,
        ]);
    }

    public function verify(Request $request): JsonResponse
    {
        $data = $request->validate([
            'challenge' => ['required', 'string', 'size:48'],
            'code' => ['required', 'string', 'regex:/^\d{6}$/'],
        ], ['code.regex' => 'Enter the 6-digit code from the email.']);

        $key = self::key($data['challenge']);
        $pending = Cache::get($key);
        if (! $pending) {
            throw ValidationException::withMessages(['code' => 'This code has expired. Sign in again.']);
        }

        if (! hash_equals($pending['code'], self::hashCode($data['code']))) {
            $pending['tries']++;
            if ($pending['tries'] >= self::MAX_TRIES) {
                Cache::forget($key);
                throw ValidationException::withMessages(['code' => 'Too many wrong codes. Sign in again.']);
            }
            Cache::put($key, $pending, now()->addMinutes(self::CODE_MINUTES));
            throw ValidationException::withMessages(['code' => "That code isn't right. Check the email and try again."]);
        }
        Cache::forget($key); // a code works once

        $user = User::find($pending['user_id']);
        if (! $user || ! $user->isStaff() || ! $user->isActive()) {
            throw ValidationException::withMessages(['code' => "This account can't use the admin any more."]);
        }

        $hours = (int) config('rezlify.admin.session_hours', 12);
        $expires = now()->addHours($hours);
        $token = $user->createToken('admin-app', [self::ABILITY], $expires)->plainTextToken;
        $user->forceFill(['last_seen_at' => now()])->saveQuietly();
        StaffActivity::create([
            'user_id' => $user->id,
            'action' => 'Signed in to the admin',
            'area' => 'sign_in',
            'ip' => ClientIp::from($request) ?: $request->ip(),
            'summary' => Str::limit((string) $request->userAgent(), 200),
        ]);

        return response()->json([
            'user' => new UserResource($user->fresh()),
            'token' => $token,
            'expiresAt' => $expires->toIso8601String(),
        ]);
    }

    public function resend(Request $request): JsonResponse
    {
        $data = $request->validate(['challenge' => ['required', 'string', 'size:48']]);
        $pending = Cache::get(self::key($data['challenge']));
        if (! $pending) {
            throw ValidationException::withMessages(['code' => 'This sign-in has expired. Sign in again.']);
        }
        if (now()->timestamp - $pending['sent_at'] < 60) {
            throw ValidationException::withMessages(['code' => 'Wait a minute before asking for another code.']);
        }
        $user = User::find($pending['user_id']);
        abort_unless($user && $user->isStaff() && $user->isActive(), 422, "This account can't use the admin.");

        $this->sendCode($user, $data['challenge']);

        return response()->json(['message' => 'A new code is on its way.', 'email' => self::mask($user->email)]);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()?->delete();

        return response()->json(['message' => 'Signed out.']);
    }

    /* -------------------------------- helpers -------------------------------- */

    private function sendCode(User $user, string $challenge): void
    {
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        Cache::put(self::key($challenge), [
            'user_id' => $user->id,
            'code' => self::hashCode($code),
            'tries' => 0,
            'sent_at' => now()->timestamp,
        ], now()->addMinutes(self::CODE_MINUTES));

        Emails::adminSignInCode($user, $code, self::CODE_MINUTES);
    }

    private static function key(string $challenge): string
    {
        return 'admin-2fa:'.hash('sha256', $challenge);
    }

    private static function hashCode(string $code): string
    {
        return hash_hmac('sha256', $code, (string) config('app.key'));
    }

    /** "ol****@gmail.com" */
    private static function mask(string $email): string
    {
        [$name, $domain] = array_pad(explode('@', $email, 2), 2, '');

        return mb_substr($name, 0, 2).str_repeat('*', max(2, mb_strlen($name) - 2)).'@'.$domain;
    }
}
