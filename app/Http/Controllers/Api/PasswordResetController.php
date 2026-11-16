<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\Rules\Password as PasswordRule;

/**
 * Forgot password: we email a link to the website's reset page; the link works once, for 60 minutes.
 * Also how someone who signed up with Google can add a password.
 */
class PasswordResetController extends Controller
{
    /** POST /api/auth/forgot-password { email } */
    public function forgot(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'email']], ['email.required' => 'Enter your email address.']);

        // Same answer whether or not the account exists, so nobody can use this to find out who has an account.
        $user = User::where('email', mb_strtolower(trim($data['email'])))->first();
        if ($user && $user->isActive()) {
            Password::broker()->sendResetLink(['email' => $user->email]);
        }

        return response()->json([
            'message' => "If there's an account for that email, we've sent a link to reset your password. Check your inbox (and spam).",
        ]);
    }

    /** POST /api/auth/reset-password { token, email, password } */
    public function reset(Request $request): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'email'],
            'password' => ['required', 'string', PasswordRule::min(8)->letters()->numbers()],
        ]);

        $status = Password::broker()->reset(
            ['email' => mb_strtolower(trim($data['email'])), 'token' => $data['token'], 'password' => $data['password']],
            function (User $user, string $password) {
                $user->forceFill(['password' => $password])->save(); // hashed by the model cast
                $user->tokens()->delete(); // signed out everywhere, in case someone else was in
            },
        );

        if ($status !== Password::PASSWORD_RESET) {
            abort(422, $status === Password::RESET_THROTTLED
                ? 'Please wait a minute before trying again.'
                : 'This link has expired or was already used. Ask for a new one.');
        }

        return response()->json(['message' => 'Password changed. You can sign in now.']);
    }
}
