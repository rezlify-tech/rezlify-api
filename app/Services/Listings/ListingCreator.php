<?php

namespace App\Services\Listings;

use App\Enums\ListingStatus;
use App\Models\Category;
use App\Models\City;
use App\Models\Listing;
use App\Models\State;
use App\Models\User;
use App\Services\Moderation\ListingRiskChecker;
use App\Support\AppSettings;
use App\Support\Property;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Creates and edits listings, and stores their photos (resized and compressed).
 */
class ListingCreator
{
    public function __construct(private ListingRiskChecker $risk) {}

    /**
     * @param  array<int, UploadedFile>  $photos  In display order; the first is the cover.
     */
    public function create(User $seller, array $data, Category $category, State $state, City $city, array $photos): Listing
    {
        $stored = [];

        try {
            return DB::transaction(function () use ($seller, $data, $category, $state, $city, $photos, &$stored) {
                $listing = $seller->listings()->make([
                    'category_id' => $category->id,
                    'title' => $data['title'],
                    'description' => $data['description'],
                    'price' => (int) $data['price'] * 100,
                    'is_negotiable' => (bool) ($data['negotiable'] ?? false),
                    'condition' => $data['condition'],
                    'quantity' => (int) ($data['quantity'] ?? 1),
                    'delivery_options' => array_values(array_unique($data['delivery'])),
                    'specs' => $data['specs'] ?? [],
                    'state_id' => $state->id,
                    'city_id' => $city->id,
                ]);
                // Food: its best-before date is kept on the ad itself, so expired ones hide automatically.
                $listing->forceFill(['best_before' => ($data['specs']['best_before'] ?? null) ?: null]);

                // Ads from an approved business carry its name and badge.
                if ($seller->shop?->isActive()) {
                    $listing->shop_id = $seller->shop->id;
                }

                $listing->forceFill(['status' => ListingStatus::PendingReview])->save();
                $listing->setRelation('user', $seller);

                foreach (array_values($photos) as $i => $file) {
                    $photo = $this->storePhoto($file, $listing->id);
                    $stored[] = $photo['path'];
                    $listing->photos()->create($photo + ['sort_order' => $i]);
                }

                VehicleExtras::save($listing, $data);
                $listing->setRelation('category', $category);
                $property = Property::is($listing);
                if ($property) {
                    $listing->forceFill(['total_cost' => Property::total($listing), 'confirmed_at' => now()]);
                }

                // A property with a posting fee waits, unseen, until it is paid for.
                if ($property && Property::postingFee() > 0) {
                    $listing->forceFill(['status' => ListingStatus::Draft, 'fee_due' => Property::postingFee() * 100, 'published_at' => null])->save();
                } else {
                    $this->publish($listing);
                }

                return $listing;
            });
        } catch (Throwable $e) {
            // Don't leave orphaned files behind if saving failed.
            if ($stored) {
                Storage::disk($this->disk())->delete($stored);
            }
            throw $e;
        }
    }

    /** Put a new ad live, or in the queue for a moderator, the way staff have it set. */
    public function publish(Listing $listing): void
    {
        $listing->loadMissing(['user', 'category', 'photos']);
        $flags = $this->risk->check($listing);
        $goLive = match (AppSettings::get('listings_approval')) {
            'auto' => true,
            'manual' => false,
            default => $flags === [],
        };

        $listing->forceFill([
            'risk_flags' => $flags ?: null,
            'status' => $goLive ? ListingStatus::Active : ListingStatus::PendingReview,
            'published_at' => $goLive ? now() : null,
            'fee_due' => null,
        ]);
        if ($listing->confirmed_at !== null) {
            $listing->confirmed_at = now();
        }
        $listing->save();
    }

    /**
     * Edit an ad. $order lists the photos in display order: "p{id}" keeps an existing photo,
     * "n{index}" is one of $newPhotos. Existing photos not in the order are deleted.
     *
     * Whether it needs checking again follows the same rule as posting: in "smart" mode an ad
     * whose words, price or photos changed is checked again and waits for a moderator if it now
     * looks risky. A rejected or waiting ad that's now fine goes live.
     *
     * @param  array<int, string>  $order
     * @param  array<int, UploadedFile>  $newPhotos
     */
    public function update(Listing $listing, array $data, Category $category, State $state, City $city, array $order, array $newPhotos): Listing
    {
        $existing = $listing->photos()->get()->keyBy('id');
        $newPhotos = array_values($newPhotos);

        // Check the photo order makes sense before touching anything.
        foreach ($order as $token) {
            $n = (int) substr($token, 1);
            if ($token[0] === 'p' && ! $existing->has($n)) {
                throw ValidationException::withMessages(['photos' => 'One of the photos no longer exists. Reload and try again.']);
            }
            if ($token[0] === 'n' && ! isset($newPhotos[$n])) {
                throw ValidationException::withMessages(['photos' => 'A new photo is missing. Please add it again.']);
            }
        }

        $before = [
            'category_id' => $listing->category_id,
            'title' => $listing->title,
            'description' => $listing->description,
            'price' => $listing->price,
            'photos' => $existing->sortBy('sort_order')->keys()->map(fn ($id) => "p{$id}")->values()->all(),
        ];

        $stored = [];
        $removedPaths = [];

        try {
            DB::transaction(function () use ($listing, $data, $category, $state, $city, $order, $newPhotos, $existing, $before, &$stored, &$removedPaths) {
                $listing->fill([
                    'category_id' => $category->id,
                    'title' => $data['title'],
                    'description' => $data['description'],
                    'price' => (int) $data['price'] * 100,
                    'is_negotiable' => (bool) ($data['negotiable'] ?? false),
                    'condition' => $data['condition'],
                    'quantity' => (int) ($data['quantity'] ?? 1),
                    'delivery_options' => array_values(array_unique($data['delivery'])),
                    'specs' => $data['specs'] ?? [],
                    'state_id' => $state->id,
                    'city_id' => $city->id,
                ]);
                // Food: its best-before date is kept on the ad itself, so expired ones hide automatically.
                $listing->forceFill(['best_before' => ($data['specs']['best_before'] ?? null) ?: null]);

                // Photos: keep, add and reorder.
                $keep = [];
                foreach (array_values($order) as $i => $token) {
                    $n = (int) substr($token, 1);
                    if ($token[0] === 'p') {
                        $existing[$n]->forceFill(['sort_order' => $i])->save();
                        $keep[] = $n;
                    } else {
                        $photo = $this->storePhoto($newPhotos[$n], $listing->id);
                        $stored[] = $photo['path'];
                        $listing->photos()->create($photo + ['sort_order' => $i]);
                    }
                }
                foreach ($existing as $id => $photo) {
                    if (! in_array($id, $keep, true)) {
                        $removedPaths[] = $photo->path;
                        $photo->delete();
                    }
                }

                $contentChanged = $before['category_id'] !== $category->id
                    || $before['title'] !== $listing->title
                    || $before['description'] !== $listing->description
                    || $before['price'] !== $listing->price
                    || $before['photos'] !== array_values($order);

                $wasWaiting = in_array($listing->status, [ListingStatus::PendingReview, ListingStatus::Rejected], true);

                $flags = $this->risk->check($listing);
                $needsReview = match (AppSettings::get('listings_approval')) {
                    'auto' => false,
                    'manual' => $contentChanged || $wasWaiting,
                    default => $flags !== [] && ($contentChanged || $wasWaiting),
                };

                $listing->risk_flags = $flags ?: null;

                $listing->setRelation('category', $category);
                if (Property::is($listing)) {
                    $listing->total_cost = Property::total($listing);
                }

                if ($listing->fee_due !== null) {
                    // Still waiting for its posting fee: editing never publishes it.
                } elseif ($needsReview) {
                    $listing->forceFill(['status' => ListingStatus::PendingReview, 'rejection_reason' => null]);
                } elseif ($wasWaiting) {
                    $listing->forceFill(['status' => ListingStatus::Active, 'rejection_reason' => null, 'published_at' => now()]);
                }
                // Otherwise a live ad stays live and a paused ad stays paused.

                $listing->save();
                VehicleExtras::save($listing, $data);
            });
        } catch (Throwable $e) {
            if ($stored) {
                Storage::disk($this->disk())->delete($stored);
            }
            throw $e;
        }

        // Only delete removed photo files once the change is saved.
        if ($removedPaths) {
            Storage::disk($this->disk())->delete($removedPaths);
        }

        return $listing;
    }

    private function disk(): string
    {
        return (string) config('rezlify.listings.disk', 'public');
    }

    /**
     * Resize to at most 1600px and save as WebP. If image processing isn't available,
     * the original is stored instead so the upload still works.
     *
     * @return array{path: string, width: ?int, height: ?int}
     */
    private function storePhoto(UploadedFile $file, string $listingId): array
    {
        $disk = Storage::disk($this->disk());
        $folder = "listings/{$listingId}";
        $max = (int) config('rezlify.listings.photo_max_px', 1600);

        try {
            if (class_exists(\Intervention\Image\ImageManager::class) && extension_loaded('gd')) {
                $manager = new \Intervention\Image\ImageManager(new \Intervention\Image\Drivers\Gd\Driver);
                $image = $manager->read($file->getRealPath());
                $image->scaleDown($max, $max);
                $encoded = (string) $image->toWebp((int) config('rezlify.listings.photo_quality', 80));

                $path = "{$folder}/".Str::lower((string) Str::ulid()).'.webp';
                $disk->put($path, $encoded, 'public');

                return ['path' => $path, 'width' => $image->width(), 'height' => $image->height()];
            }
        } catch (Throwable $e) {
            report($e);
        }

        $path = $disk->putFile($folder, $file, 'public');
        $size = @getimagesize($file->getRealPath()) ?: [null, null];

        return ['path' => $path, 'width' => $size[0], 'height' => $size[1]];
    }
}
