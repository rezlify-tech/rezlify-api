<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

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
            'avatarUrl' => $this->avatar_url,
            'hasUploadedAvatar' => $this->avatar_path !== null,
            'bio' => $this->bio,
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
            'state' => $this->state?->slug,
            'city' => $this->city?->name,
            'emailChat' => (bool) $this->email_chat_notifications,
            'createdAt' => $this->created_at?->toIso8601String(),
        ];
    }
}
