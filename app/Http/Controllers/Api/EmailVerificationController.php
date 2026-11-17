<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Support\EmailVerification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

class EmailVerificationController extends Controller
{
    /** POST /api/auth/email/send : email a new code (at most once a minute, 5 an hour). */
    public function send(Request $request): JsonResponse
    {
        $me = $request->user();
        if ($me->email_verified_at) {
            return response()->json(['message' => 'Your email is already confirmed.', 'verified' => true]);
        }

        foreach ([["email-code-min:{$me->id}", 1, 60], ["email-code-hour:{$me->id}", 5, 3600]] as [$key, $max, $decay]) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                $wait = RateLimiter::availableIn($key);
                abort(429, $wait > 60 ? 'You\'ve asked for a lot of codes. Try again later.' : "Wait {$wait} seconds before asking for another code.");
            }
        }
        RateLimiter::hit("email-code-min:{$me->id}", 60);
        RateLimiter::hit("email-code-hour:{$me->id}", 3600);

        EmailVerification::send($me);

        return response()->json(['message' => "We sent a 6-digit code to {$me->email}.", 'verified' => false]);
    }

    /** POST /api/auth/email/verify { code } */
    public function verify(Request $request): UserResource
    {
        $data = $request->validate(['code' => ['required', 'digits:6']], ['code.digits' => 'The code is 6 digits.']);
        $me = $request->user();

        if (! $me->email_verified_at) {
            $result = EmailVerification::check($me, $data['code']);
            if ($result !== true) {
                abort(422, $result);
            }
        }

        return new UserResource($me->fresh());
    }
}
