<?php

use App\Models\Site;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;

uses(RefreshDatabase::class);

function sxSite(string $name, bool $publish, bool $suspend = false): void
{
    $site = new Site(['template_key' => 'folio', 'mode' => 'light', 'title' => 'Site '.$name, 'name' => $name]);
    $site->user_id = User::factory()->create()->id;
    $site->save();
    $site->pages()->create(['key' => 'home', 'slug' => '', 'title' => 'Home', 'position' => 0]);
    if ($publish) {
        $site->publish();
    }
    if ($suspend) {
        $site->suspended_at = now();
        $site->save();
    }
}

it('lists live websites for the sitemap, and not unpublished or suspended ones', function () {
    sxSite('livesite', true);
    sxSite('draftsite', false);
    sxSite('offsite', true, true);
    Cache::flush();

    $names = collect($this->getJson('/api/sitemap')->assertOk()->json('sites'))->pluck('name')->all();

    expect($names)->toBe(['livesite']);
});
