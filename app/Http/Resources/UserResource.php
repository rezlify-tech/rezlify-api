<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;

/**
 * The signed-in user as the website sees them (camelCase, matching the frontend types).
 *
 * @mixin \App\Models\User
 */
class UserResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'phone' => $this->phone,
            'avatarUrl' => $this->avatar_path ? Storage::url($this->avatar_path) : $this->avatar_url,
            'isVerified' => $this->isVerified(),
            'role' => $this->role->value,
            'isStaff' => $this->isStaff(),
            'emailVerified' => $this->email_verified_at !== null,
            'hasPassword' => $this->password !== null,
            'googleLinked' => $this->google_id !== null,
            'ratingAvg' => (float) $this->rating_avg,
            'ratingCount' => (int) $this->rating_count,
            'stateId' => $this->state_id,
            'cityId' => $this->city_id,
            'createdAt' => $this->created_at?->toIso8601String(),
        ];
    }
}
