<?php

namespace App\Http\Controllers\Api;

use App\Enums\UserStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\GoogleLoginRequest;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Auth\RegisterRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Services\GoogleIdTokenVerifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use App\Support\EmailVerification;
use App\Support\TwoStep;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class AuthController extends Controller
{
    private const TOKEN_DAYS = 30;

    /** POST /api/auth/register */
    public function register(RegisterRequest $request): JsonResponse
    {
        $data = $request->validated();

        $user = User::create([
            'name' => $data['name'],
            'email' => $data['email'],
            'phone' => $data['phone'] ?? null,
            'password' => $data['password'], // hashed by the model cast
        ]);

        // A code to confirm their email. Sign-up still works if the email can't be sent right now.
        try {
            EmailVerification::send($user);
        } catch (\Throwable $e) {
            report($e);
        }

        return $this->respondWithToken($user, $request, 201);
    }

    /** POST /api/auth/login */
    public function login(LoginRequest $request): JsonResponse
    {
        $data = $request->validated();
        $user = User::where('email', $data['email'])->first();

        // Same message whether the email exists or not, so nobody can fish for accounts.
        if (! $user || ! $user->password || ! Hash::check($data['password'], $user->password)) {
            throw ValidationException::withMessages([
                'email' => $user && ! $user->password
                    ? 'This account uses Google. Tap "Continue with Google" to sign in.'
                    : "These details don't match our records.",
            ]);
        }

        $this->ensureActive($user);

        if ($user->two_step) {
            return response()->json([
                'two_step' => true,
                'challenge' => TwoStep::start($user, 'login'),
                'email' => TwoStep::masked($user->email),
            ]);
        }

        return $this->respondWithToken($user, $request);
    }

    /** POST /api/auth/two-step { challenge, code }: the second step, after the password. */
    public function twoStep(Request $request): JsonResponse
    {
        $data = $request->validate(['challenge' => ['required', 'string', 'size:48'], 'code' => ['required', 'string', 'digits:6'], 'device_name' => ['nullable', 'string', 'max:100']]);
        $user = TwoStep::check($data['challenge'], 'login', $data['code']);
        if (is_string($user)) {
            throw ValidationException::withMessages(['code' => $user]);
        }
        $this->ensureActive($user);

        return $this->respondWithToken($user, $request);
    }

    /** POST /api/auth/two-step/resend { challenge } */
    public function twoStepResend(Request $request): JsonResponse
    {
        $data = $request->validate(['challenge' => ['required', 'string', 'size:48']]);
        abort_unless(TwoStep::resend($data['challenge'], 'login'), 422, 'Sign in again to get a new code.');

        return response()->json(['message' => 'A new code is on its way.']);
    }

    /** POST /api/me/two-step/code: a code to turn the second step on or off. */
    public function twoStepCode(Request $request): JsonResponse
    {
        abort_if($request->user()->email_verified_at === null, 422, 'Confirm your email address first.');

        return response()->json(['challenge' => TwoStep::start($request->user(), 'setting'), 'email' => TwoStep::masked($request->user()->email)]);
    }

    /** PUT /api/me/two-step { on, challenge, code } */
    public function twoStepSet(Request $request): JsonResponse
    {
        $data = $request->validate(['on' => ['required', 'boolean'], 'challenge' => ['required', 'string', 'size:48'], 'code' => ['required', 'string', 'digits:6']]);
        $user = TwoStep::check($data['challenge'], 'setting', $data['code']);
        if (is_string($user)) {
            throw ValidationException::withMessages(['code' => $user]);
        }
        abort_unless($user->id === $request->user()->id, 403);
        $request->user()->forceFill(['two_step' => (bool) $data['on']])->save();

        return response()->json(['data' => ['two_step' => (bool) $data['on']], 'message' => $data['on'] ? 'Sign-in codes are on.' : 'Sign-in codes are off.']);
    }

    /** POST /api/auth/google */
    public function google(GoogleLoginRequest $request, GoogleIdTokenVerifier $verifier): JsonResponse
    {
        try {
            $google = $verifier->verify($request->validated('credential'));
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['credential' => $e->getMessage()]);
        }

        $user = DB::transaction(function () use ($google) {
            // 1. Already linked to this Google account.
            $user = User::where('google_id', $google['sub'])->first();
            if ($user) {
                return $user;
            }

            // 2. Existing email account: link Google to it (Google has verified the email).
            $user = User::where('email', $google['email'])->first();
            if ($user) {
                $user->forceFill([
                    'google_id' => $google['sub'],
                    'avatar_url' => $user->getAttributes()['avatar_url'] ?? $google['picture'],
                    'email_verified_at' => $user->email_verified_at ?? now(),
                ])->save();

                return $user;
            }

            // 3. Brand new user.
            $user = new User([
                'name' => $google['name'],
                'email' => $google['email'],
            ]);
            $user->forceFill([
                'google_id' => $google['sub'],
                'avatar_url' => $google['picture'],
                'email_verified_at' => now(),
            ])->save();

            return $user;
        });

        $this->ensureActive($user);

        return $this->respondWithToken($user, $request, $user->wasRecentlyCreated ? 201 : 200);
    }

    /** GET /api/auth/me */
    public function me(Request $request): UserResource
    {
        return new UserResource($request->user());
    }

    /** POST /api/auth/logout: signs out this device only. */
    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()?->delete();

        return response()->json(['message' => 'Signed out.']);
    }

    private function ensureActive(User $user): void
    {
        if ($user->status !== UserStatus::Active) {
            abort(403, 'This account has been suspended. Please contact support.');
        }
    }

    private function respondWithToken(User $user, Request $request, int $status = 200): JsonResponse
    {
        $device = $request->input('device_name') ?: substr((string) $request->userAgent(), 0, 100) ?: 'web';

        $token = $user->createToken($device, ['*'], now()->addDays(self::TOKEN_DAYS))->plainTextToken;

        $user->forceFill(['last_seen_at' => now()])->saveQuietly();

        return response()->json([
            'user' => new UserResource($user->fresh()),
            'token' => $token,
            'expiresAt' => now()->addDays(self::TOKEN_DAYS)->toIso8601String(),
        ], $status);
    }
}
