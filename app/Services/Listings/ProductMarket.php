<?php

namespace App\Services\Listings;

use App\Enums\ListingStatus;
use App\Enums\OrderStatus;
use App\Models\Category;
use App\Models\City;
use App\Models\Listing;
use App\Models\Order;
use App\Models\SiteProduct;
use App\Models\State;
use App\Support\ImageStore;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Selling a product in the marketplace. The product is the thing that is edited; its ad is a copy that follows it.
 *
 * Stock is one number. A change to the product's stock (a website order, the owner's edit) is written to the ad,
 * and a change to the ad's quantity (a marketplace order) is written back to the product. Both sides lock the
 * product first, so two sales can't overwrite each other.
 */
class ProductMarket
{
    public function __construct(private ListingCreator $creator) {}

    public static function listingFor(SiteProduct $product): ?Listing
    {
        return Listing::query()->where('site_product_id', $product->id)->where('user_id', $product->user_id)->latest()->first();
    }

    /** Why this product can't be sold in the marketplace yet, in words for the seller. Empty when it can. */
    public static function problems(SiteProduct $product): array
    {
        $problems = [];
        if ($product->options()->exists() || $product->choiceGroups()->exists()) {
            $problems[] = 'Products with sizes or choices can\'t be sold in the marketplace yet.';
        }
        if ((float) $product->min_quantity !== 1.0 || (float) $product->quantity_step !== 1.0) {
            $problems[] = 'Only products sold in whole numbers (like pieces or pairs) can be listed.';
        }
        if ((int) $product->lead_days > 0) {
            $problems[] = 'Made-to-order products (with notice days) can\'t be listed yet.';
        }
        if (! $product->track_stock || (float) $product->stock < 1) {
            $problems[] = 'Tick "Count how many I have", enter at least 1 and save.';
        }
        if (mb_strlen(trim((string) $product->name)) < 5) {
            $problems[] = 'The name needs at least 5 letters.';
        }
        if (mb_strlen(trim((string) $product->description)) < 20) {
            $problems[] = '"About it" needs at least 20 letters.';
        }
        if ($product->price < 10000) {
            $problems[] = 'The price must be at least ₦100.';
        }
        if (! ($product->photos ?? [])) {
            $problems[] = 'Add at least one photo.';
        }

        return $problems;
    }

    /** Whether someone is part-way through buying it in the marketplace. */
    public static function busy(Listing $listing): bool
    {
        return Order::query()
            ->whereIn('status', [OrderStatus::PendingPayment, OrderStatus::Paid, OrderStatus::HandedOver, OrderStatus::Disputed])
            ->where(fn ($w) => $w->where('listing_id', $listing->id)->orWhereHas('items', fn ($i) => $i->where('listing_id', $listing->id)))
            ->exists();
    }

    /** Puts the product in the marketplace, or saves new marketplace details for one already there. */
    public function publish(SiteProduct $product, array $data, Category $category, State $state, City $city): Listing
    {
        $listing = self::listingFor($product);
        $data = $this->fromProduct($product) + $data;

        if ($listing) {
            return $this->save($listing, $product, $data, $category, $state, $city);
        }

        [$files, $temp] = $this->files($product->photos ?? []);
        try {
            return DB::transaction(function () use ($product, $data, $category, $state, $city, $files) {
                $listing = $this->creator->create($product->user()->firstOrFail(), $data, $category, $state, $city, $files);
                $listing->forceFill(['site_product_id' => $product->id, 'source_photos' => json_encode($product->photos ?? [])])->save();

                return $listing;
            });
        } finally {
            array_map('unlink', $temp);
        }
    }

    /** Copies the product's current name, words, price and photos to its ad, after the product was edited. */
    public function follow(SiteProduct $product): void
    {
        $listing = self::listingFor($product);
        if (! $listing || $listing->status === ListingStatus::Removed) {
            return;
        }
        $listing->load(['category.fields', 'state', 'city']);
        $data = $this->fromProduct($product) + [
            'condition' => $listing->condition->value,
            'negotiable' => $listing->is_negotiable,
            'delivery' => $listing->delivery_options ?: ['meetup'],
            'specs' => $listing->specs ?? [],
        ];
        $this->save($listing, $product, $data, $listing->category, $listing->state, $listing->city);
    }

    /** Takes it out of the marketplace. An ad a moderator removed stays where it is, so it can't be put back. */
    public function withdraw(SiteProduct $product): void
    {
        Listing::query()->where('site_product_id', $product->id)->where('status', '!=', ListingStatus::Removed)->get()
            ->each(fn (Listing $listing) => $listing->delete());
    }

    /** The product's stock changed: show the same number on its ad, and sold or back on sale to match. */
    public static function stockChanged(SiteProduct $product): void
    {
        $listing = self::listingFor($product);
        if (! $listing || $listing->status === ListingStatus::Removed || ! $product->track_stock) {
            return;
        }
        $left = max(0, (int) floor((float) $product->stock));
        $listing->forceFill(['quantity' => $left]);
        if ($left === 0 && $listing->status === ListingStatus::Active) {
            $listing->forceFill(['status' => ListingStatus::Sold, 'sold_at' => now(), 'sold_via' => null]);
        } elseif ($left > 0 && $listing->status === ListingStatus::Sold) {
            $listing->forceFill(['status' => ListingStatus::Active, 'sold_at' => null, 'sold_via' => null]);
        }
        $listing->save();
    }

    /** Call inside a transaction, before marketplace ads are locked, when their quantity is about to change. */
    public static function lockProducts(array $listingIds): void
    {
        $ids = Listing::withTrashed()->whereIn('id', $listingIds)->whereNotNull('site_product_id')->pluck('site_product_id');
        if ($ids->isNotEmpty()) {
            SiteProduct::query()->whereKey($ids->all())->orderBy('id')->lockForUpdate()->get(['id']);
        }
    }

    /** The marketplace changed these ads' quantities: write the new numbers back to their products. */
    public static function quantitiesChanged(array $listingIds): void
    {
        foreach (Listing::query()->whereIn('id', $listingIds)->whereNotNull('site_product_id')->get(['id', 'site_product_id', 'quantity']) as $listing) {
            DB::table('site_products')->where('id', $listing->site_product_id)->where('track_stock', true)
                ->update(['stock' => max(0, (int) $listing->quantity), 'updated_at' => now()]);
        }
    }

    private function fromProduct(SiteProduct $product): array
    {
        return [
            'title' => mb_substr(trim($product->name), 0, 120),
            'description' => mb_substr(trim((string) $product->description), 0, 5000),
            'price' => intdiv($product->price, 100),
            'quantity' => max(0, (int) floor((float) $product->stock)),
        ];
    }

    private function save(Listing $listing, SiteProduct $product, array $data, Category $category, State $state, City $city): Listing
    {
        $paths = array_values($product->photos ?? []);
        $copied = json_decode((string) $listing->source_photos, true) ?: [];
        $files = $temp = [];

        if ($paths !== $copied && $paths !== []) {
            [$files, $temp] = $this->files($paths);
            $order = array_map(fn ($i) => "n{$i}", array_keys($files));
        } else {
            $order = $listing->photos()->orderBy('sort_order')->pluck('id')->map(fn ($id) => "p{$id}")->all();
        }

        try {
            $this->creator->update($listing, $data, $category, $state, $city, $order, $files);
        } finally {
            array_map('unlink', $temp);
        }
        $listing->forceFill(['source_photos' => json_encode($paths)])->save();
        self::stockChanged($product);

        return $listing;
    }

    /** @return array{0: list<UploadedFile>, 1: list<string>} the product's photos as uploads, and the files to delete after */
    private function files(array $paths): array
    {
        $files = $temp = [];
        foreach (array_slice($paths, 0, 10) as $path) {
            $bytes = Storage::disk(ImageStore::disk())->get($path);
            if ($bytes === null) {
                continue;
            }
            $file = tempnam(sys_get_temp_dir(), 'pm');
            file_put_contents($file, $bytes);
            $temp[] = $file;
            $files[] = new UploadedFile($file, basename($path), (new \finfo(FILEINFO_MIME_TYPE))->file($file) ?: 'image/webp', null, true);
        }

        return [$files, $temp];
    }
}
