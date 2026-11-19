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
        $shop = $this->resource->shop()->first(['id', 'user_id', 'slug', 'status', 'kind', 'trade', 'services_status', 'subscription_ends_at']);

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
            // Staff: their role and what it lets them do (the admin app shows only those areas).
            'staff' => $this->isStaff() && $this->staffRole ? [
                'role' => ['id' => $this->staffRole->id, 'name' => $this->staffRole->name, 'isSuperAdmin' => $this->staffRole->isSuperAdmin()],
                'permissions' => $this->staffRole->granted(),
            ] : null,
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
            // Their business account, if they've applied: decides where "Profile" goes in the menu.
            'business' => $shop ? [
                'slug' => $shop->slug,
                'status' => $shop->status->value,
                'kind' => $shop->kind,
                // Listed among artisans and takes bookings (any business can, alongside selling).
                'offersServices' => $shop->offersServices(),
                'servicesStatus' => $shop->services_status,
                'adsHidden' => $shop->isLapsed(),
            ] : null,
        ];
    }
}
