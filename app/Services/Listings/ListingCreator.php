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
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Creates a listing and stores its photos (resized and compressed).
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

                if ($seller->shop) {
                    $listing->shop_id = $seller->shop->id;
                }

                $listing->forceFill(['status' => ListingStatus::PendingReview])->save();
                $listing->setRelation('user', $seller);

                foreach (array_values($photos) as $i => $file) {
                    $photo = $this->storePhoto($file, $listing->id);
                    $stored[] = $photo['path'];
                    $listing->photos()->create($photo + ['sort_order' => $i]);
                }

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
                ])->save();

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
