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
            'business' => ['sometimes', 'array:'.implode(',', array_keys(RezaiProfile::BUSINESS))],
            'business.name' => ['nullable', 'string', 'max:120'],
            'business.phone' => ['nullable', 'string', 'max:40'],
            'business.whatsapp' => ['nullable', 'string', 'max:40'],
            'business.email' => ['nullable', 'string', 'max:120'],
            'business.hours' => ['nullable', 'string', 'max:200'],
            'business.services' => ['nullable', 'string', 'max:2000'],
            'business.address' => ['nullable', 'string', 'max:300'],
            'business.links' => ['nullable', 'string', 'max:500'],
        ], [], ['business.services' => 'services', 'business.address' => 'address']);
        if (isset($data['business'])) {
            $data['business'] = array_filter(array_map(fn ($v) => trim((string) $v), $data['business']), fn ($v) => $v !== '');
        }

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
            'business' => (object) ($profile->business ?? []),
        ]]);
    }
}
