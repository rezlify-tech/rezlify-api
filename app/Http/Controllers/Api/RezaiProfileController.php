<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\RezaiProfile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** GET and PUT /api/me/rezai/profile */
class RezaiProfileController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        return $this->answer(RezaiProfile::query()->where('user_id', $request->user()->id)->first());
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'theme' => ['sometimes', Rule::in(['light', 'dark'])],
            'news' => ['sometimes', 'boolean'],
            'role' => ['sometimes', 'nullable', Rule::in(RezaiProfile::ROLES)],
            'team' => ['sometimes', 'nullable', Rule::in(RezaiProfile::TEAMS)],
        ]);

        return $this->answer(RezaiProfile::query()->updateOrCreate(['user_id' => $request->user()->id], $data));
    }

    private function answer(?RezaiProfile $profile): JsonResponse
    {
        return response()->json(['data' => [
            'done' => $profile !== null,
            'theme' => $profile->theme ?? 'light',
            'news' => $profile->news ?? true,
            'role' => $profile?->role,
            'team' => $profile?->team,
        ]]);
    }
}
