<?php

namespace App\Http\Controllers\Api;

use App\Enums\ShopStatus;
use App\Http\Controllers\Controller;
use App\Models\City;
use App\Models\Shop;
use App\Models\ShopChange;
use App\Models\ShopPhoto;
use App\Models\State;
use App\Support\Emails;
use App\Support\ImageStore;
use App\Support\Trades;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Editing an approved business.
 *
 * Straight away:
 *   PATCH  /api/me/business                  description, opening_hours, landmark, latitude/longitude (a small
 *                                            fix, up to PIN_NUDGE_KM), service_modes, travel_km, years_experience
 *   POST   /api/me/business/photos           add photos (multipart photos[])
 *   DELETE /api/me/business/photos/{id}      remove one (not the storefront; keeps at least 3)
 *   POST   /api/me/business/photos/{id}/cover
 *
 * Checked by staff first (the page keeps the old version meanwhile):
 *   POST   /api/me/business/changes          name | state+city+address(+latitude, longitude) | trade+extra_trades |
 *                                            storefront_photo_id | cac_number+cac_document (or cac_remove)
 *   DELETE /api/me/business/changes          withdraw what's waiting
 */
class BusinessEditController extends Controller
{
    /** A pin moved further than this is a new location, so staff check it with the address. */
    public const PIN_NUDGE_KM = 0.3;

    public const MIN_PHOTOS = BusinessController::MIN_PHOTOS;

    public const MAX_PHOTOS = BusinessController::MAX_PHOTOS;

    public function update(Request $request): JsonResponse
    {
        $shop = $this->myApprovedShop($request);
        $offers = $shop->trade !== null;

        $data = $request->validate([
            'description' => ['sometimes', 'string', 'min:30', 'max:1000'],
            'opening_hours' => ['sometimes', 'nullable', 'string', 'max:120'],
            'landmark' => ['sometimes', 'nullable', 'string', 'max:120'],
            'latitude' => ['sometimes', 'nullable', 'numeric', 'between:4,14', 'required_with:longitude'],
            'longitude' => ['sometimes', 'nullable', 'numeric', 'between:2.5,15', 'required_with:latitude'],
            'service_modes' => [Rule::prohibitedIf(! $offers), 'sometimes', 'array', 'min:1'],
            'service_modes.*' => ['string', 'distinct', Rule::in(Trades::MODES)],
            'travel_km' => [Rule::prohibitedIf(! $offers), 'sometimes', 'nullable', 'integer', 'between:1,100'],
            'years_experience' => [Rule::prohibitedIf(! $offers), 'sometimes', 'nullable', 'integer', 'between:0,60'],
        ], [
            'description.min' => 'Tell customers a little more about your business (at least 30 characters).',
            'service_modes.min' => 'Choose how you work with customers.',
            'service_modes.prohibited' => 'Add services first.',
        ]);

        // The pin: a small fix goes straight in; a new location is checked with the address.
        if (array_key_exists('latitude', $data) && $data['latitude'] !== null && $shop->latitude !== null) {
            $moved = ArtisanController::distanceKm([$shop->latitude, $shop->longitude], [(float) $data['latitude'], (float) $data['longitude']]);
            if ($moved > self::PIN_NUDGE_KM) {
                return $this->fail('latitude', "That's more than ".(int) (self::PIN_NUDGE_KM * 1000).' m from your pin. If you\'ve moved, change your address instead, and our team will check it.');
            }
        }

        $modes = array_key_exists('service_modes', $data) ? array_values(array_intersect(Trades::MODES, $data['service_modes'])) : ($shop->service_modes ?? []);
        $travel = array_key_exists('travel_km', $data) ? $data['travel_km'] : $shop->travel_km;
        if ($offers && in_array('home', $modes, true) && empty($travel)) {
            return $this->fail('travel_km', 'Choose how far you can travel to customers.');
        }

        foreach (['description', 'opening_hours', 'landmark'] as $key) {
            if (array_key_exists($key, $data)) {
                $value = $data[$key] !== null ? trim($data[$key]) : null;
                $shop->{$key} = $value === '' ? null : $value;
            }
        }
        if (array_key_exists('latitude', $data)) {
            $shop->latitude = $data['latitude'];
            $shop->longitude = $data['longitude'];
        }
        if ($offers) {
            $shop->service_modes = $modes;
            $shop->travel_km = in_array('home', $modes, true) ? (int) $travel : null;
            if (array_key_exists('years_experience', $data)) {
                $shop->years_experience = $data['years_experience'];
            }
        }
        $shop->save();

        return $this->respond($shop, 'Saved.');
    }

    public function addPhotos(Request $request): JsonResponse
    {
        $shop = $this->myApprovedShop($request);
        $room = self::MAX_PHOTOS - $shop->photos()->count();
        abort_if($room <= 0, 422, 'You already have '.self::MAX_PHOTOS.' photos. Remove one to add another.');

        $request->validate([
            'photos' => ['required', 'array', 'min:1', 'max:'.$room],
            'photos.*' => ['file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:10240'],
        ], [
            'photos.max' => $room === 1 ? 'You can add 1 more photo.' : "You can add {$room} more photos.",
            'photos.*.max' => 'Each photo must be 10MB or smaller.',
        ]);

        $order = (int) $shop->photos()->max('sort_order');
        foreach ($request->file('photos') as $file) {
            $stored = ImageStore::store($file, "shops/{$shop->id}", 1800, 82);
            $shop->photos()->create([
                'path' => $stored['path'],
                'width' => $stored['width'],
                'height' => $stored['height'],
                'is_cover' => false,
                'is_storefront' => false,
                'sort_order' => ++$order,
            ]);
        }

        return $this->respond($shop, 'Photos added.');
    }

    public function removePhoto(Request $request, int $photoId): JsonResponse
    {
        $shop = $this->myApprovedShop($request);
        $photo = $shop->photos()->whereKey($photoId)->firstOrFail();

        abort_if($photo->is_storefront, 422, 'This is your storefront photo. Choose another one as the storefront first.');
        abort_if((int) (($shop->pendingChange?->changes ?? [])['storefront_photo_id'] ?? 0) === $photo->id, 422, 'This photo is waiting to become your storefront. Withdraw that change first.');
        abort_if($shop->photos()->count() <= self::MIN_PHOTOS, 422, 'Keep at least '.self::MIN_PHOTOS.' photos. Add another before removing this one.');

        DB::transaction(function () use ($shop, $photo) {
            Storage::disk(ImageStore::disk())->delete($photo->path);
            $photo->delete();
            if ($photo->is_cover) {
                $shop->photos()->orderBy('sort_order')->first()?->forceFill(['is_cover' => true])->save();
            }
        });

        return $this->respond($shop, 'Photo removed.');
    }

    public function setCover(Request $request, int $photoId): JsonResponse
    {
        $shop = $this->myApprovedShop($request);
        $photo = $shop->photos()->whereKey($photoId)->firstOrFail();

        DB::transaction(function () use ($shop, $photo) {
            $shop->photos()->update(['is_cover' => false]);
            $photo->forceFill(['is_cover' => true])->save();
        });

        return $this->respond($shop, 'Cover photo changed.');
    }

    /** Ask for changes staff check first. Merged with anything already waiting. */
    public function requestChanges(Request $request): JsonResponse
    {
        $shop = $this->myApprovedShop($request);

        $data = $request->validate([
            'name' => ['sometimes', 'string', 'min:3', 'max:80'],
            'state' => ['sometimes', 'string', 'exists:states,slug', 'required_with:city,address'],
            'city' => ['sometimes', 'string', 'max:80', 'required_with:state'],
            'address' => ['sometimes', 'string', 'min:5', 'max:200', 'required_with:state'],
            'latitude' => ['sometimes', 'nullable', 'numeric', 'between:4,14', 'required_with:longitude'],
            'longitude' => ['sometimes', 'nullable', 'numeric', 'between:2.5,15', 'required_with:latitude'],
            'trade' => ['sometimes', 'string', Rule::in(Trades::slugs())],
            'extra_trades' => ['sometimes', 'nullable', 'array', 'max:'.Trades::MAX_EXTRA],
            'extra_trades.*' => ['string', 'distinct', Rule::in(Trades::slugs())],
            'storefront_photo_id' => ['sometimes', 'integer'],
            'cac_number' => ['sometimes', 'string', 'regex:/^(RC|BN|IT)?\s?-?\d{4,9}$/i'],
            'cac_document' => ['sometimes', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:5120'],
            'cac_remove' => ['sometimes', 'boolean'],
        ], [
            'name.min' => 'Enter your business name.',
            'address.min' => 'Enter the full address.',
            'cac_number.regex' => 'Enter the CAC number as it appears on your certificate, e.g. RC 1234567 or BN 1234567.',
        ]);

        $changes = [];
        $errors = [];

        if (isset($data['name'])) {
            $name = trim((string) preg_replace('/\s+/', ' ', $data['name']));
            $taken = Shop::query()
                ->whereRaw('lower(name) = ?', [mb_strtolower($name)])
                ->whereIn('status', [ShopStatus::Pending, ShopStatus::Active])
                ->whereKeyNot($shop->id)
                ->exists();
            if ($taken) {
                $errors['name'] = 'Another business on Rezlify already uses this name. Add your area, e.g. "Ade Shoes Akure".';
            } elseif ($name !== $shop->name) {
                $changes['name'] = $name;
            }
        }

        if (isset($data['state'])) {
            $state = State::where('slug', $data['state'])->first();
            $city = City::where('state_id', $state->id)->where('slug', Str::slug($data['city']))->first();
            if (! $city) {
                $errors['city'] = 'Choose a city in the selected state.';
            } else {
                $changes['location'] = [
                    'state_id' => $state->id,
                    'city_id' => $city->id,
                    'address' => trim($data['address']),
                    'latitude' => isset($data['latitude']) ? (float) $data['latitude'] : null,
                    'longitude' => isset($data['longitude']) ? (float) $data['longitude'] : null,
                ];
            }
        } elseif (isset($data['latitude'])) {
            $errors['address'] = 'A new location needs its address too.';
        }

        if (isset($data['trade'])) {
            if ($shop->trade === null) {
                $errors['trade'] = 'Add services first, from your business account.';
            } elseif (in_array($data['trade'], $data['extra_trades'] ?? [], true)) {
                $errors['extra_trades'] = 'Your main trade is already included. Pick different ones.';
            } else {
                $changes['trades'] = ['trade' => $data['trade'], 'extra_trades' => array_values($data['extra_trades'] ?? [])];
            }
        }

        if (isset($data['storefront_photo_id'])) {
            $photo = $shop->photos->firstWhere('id', (int) $data['storefront_photo_id']);
            if (! $photo) {
                $errors['storefront_photo_id'] = 'Choose one of your photos.';
            } elseif (! $photo->is_storefront) {
                $changes['storefront_photo_id'] = $photo->id;
            }
        }

        if (! empty($data['cac_remove'])) {
            $changes['cac'] = ['number' => null, 'document_path' => null];
        } elseif (isset($data['cac_number'])) {
            if (! $request->hasFile('cac_document')) {
                $errors['cac_document'] = 'Add a photo or PDF of your CAC certificate.';
            } else {
                $changes['cac'] = [
                    'number' => strtoupper((string) preg_replace('/\s+|-/', ' ', trim($data['cac_number']))),
                    // Private disk: only staff can open it.
                    'document_path' => $request->file('cac_document')->store("cac/{$shop->id}", 'local'),
                ];
            }
        }

        if ($errors) {
            if (isset($changes['cac']['document_path'])) {
                Storage::disk('local')->delete($changes['cac']['document_path']);
            }

            return response()->json(['message' => reset($errors), 'errors' => array_map(fn ($e) => [$e], $errors)], 422);
        }
        abort_if(! $changes, 422, 'Nothing has changed.');

        $change = $shop->pendingChange;
        if ($change) {
            // A newer CAC upload replaces the one that was waiting.
            if (isset($changes['cac']) && isset($change->changes['cac']['document_path'])) {
                Storage::disk('local')->delete($change->changes['cac']['document_path']);
            }
            $change->changes = array_merge($change->changes ?? [], $changes);
            $change->submitted_at = now();
            $change->save();
        } else {
            $change = $shop->changes()->create(['status' => ShopChange::PENDING, 'changes' => $changes, 'submitted_at' => now()]);
        }

        Emails::businessChangesRequested($shop->load('user'), $change);

        return $this->respond($shop, "Sent. Our team will check it, usually within a working day. Your page shows the current details until then.", 201);
    }

    public function withdrawChanges(Request $request): JsonResponse
    {
        $shop = $this->myApprovedShop($request);
        $change = $shop->pendingChange;
        abort_unless($change, 404, 'Nothing is waiting for review.');

        $change->discardFiles();
        $change->forceFill(['status' => ShopChange::WITHDRAWN])->save();

        return $this->respond($shop, 'Withdrawn.');
    }

    /* -------------------------------- helpers -------------------------------- */

    private function myApprovedShop(Request $request): Shop
    {
        $shop = $request->user()->shop()->first();
        abort_unless($shop && $shop->status === ShopStatus::Active, 409, 'Only approved business accounts can be edited.');

        return $shop;
    }

    private function fail(string $key, string $message): JsonResponse
    {
        return response()->json(['message' => $message, 'errors' => [$key => [$message]]], 422);
    }

    /** The business as its owner sees it (same shape as GET /api/me/business). */
    private function respond(Shop $shop, string $message, int $status = 200): JsonResponse
    {
        $shop = $shop->fresh(['photos', 'state', 'city']);

        return response()->json(['data' => app(BusinessController::class)->presentForOwner($shop), 'message' => $message], $status);
    }
}
