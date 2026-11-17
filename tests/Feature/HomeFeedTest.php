<?php

use App\Enums\ListingStatus;
use App\Models\Category;
use App\Models\Listing;
use Database\Seeders\CategorySeeder;
use Database\Seeders\DemoListingSeeder;
use Database\Seeders\StateCitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed([StateCitySeeder::class, CategorySeeder::class, DemoListingSeeder::class]);
});

it('shows the newest ads when we know nothing about the visitor', function () {
    $res = $this->getJson('/api/listings/feed')->assertOk();

    $live = Listing::where('status', ListingStatus::Active)->count();
    expect($res->json('forYou'))->toBe([])
        ->and(count($res->json('fresh')))->toBe(min(50, $live));
});

it('puts ads from the categories they like first, then fresh ones, with no repeats', function () {
    $listing = Listing::where('status', ListingStatus::Active)->first();
    $category = Category::find($listing->category_id);
    $slug = $category->slug;
    $family = Category::where('parent_id', $category->id)->pluck('slug')->push($slug)->all();

    $res = $this->getJson('/api/listings/feed?categories[]='.$slug)->assertOk();

    $forYou = collect($res->json('forYou'));
    $all = $forYou->pluck('id')->concat(collect($res->json('fresh'))->pluck('id'));

    expect($forYou->pluck('id'))->toContain($listing->id)
        ->and($family)->toContain($forYou->first()['category']['slug'])
        ->and($all->count())->toBe($all->unique()->count())
        ->and($all->count())->toBeLessThanOrEqual(50);
});

it('matches what they searched for', function () {
    $listing = Listing::where('status', ListingStatus::Active)->first();
    $word = explode(' ', $listing->title)[0];

    $res = $this->getJson('/api/listings/feed?terms[]='.urlencode($word))->assertOk();

    expect(collect($res->json('forYou'))->pluck('id'))->toContain($listing->id);
});

it('ignores junk input', function () {
    $this->getJson('/api/listings/feed?categories[]=../../etc&terms[]=x&terms[][]=nested')->assertOk();
});
