<?php

use App\Models\Site;
use App\Models\SiteEnquiry;
use App\Models\User;
use App\Support\SiteSectionTypes;
use App\Support\SiteStarter;
use App\Support\SiteTemplates;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function salonSite(): Site
{
    $user = User::factory()->create();
    $site = new Site(['template_key' => 'salon', 'mode' => 'light', 'title' => 'Maison Bella', 'name' => 'sl'.random_int(1000, 9999)]);
    $site->user_id = $user->id;
    $site->save();
    $site->forceFill(['published' => ['title' => 'Maison Bella']])->save();

    return $site;
}

it('lists Salon under Beauty & Fashion', function () {
    expect(SiteTemplates::has('salon'))->toBeTrue()
        ->and(SiteTemplates::category('salon'))->toBe('Beauty & Fashion')
        ->and(SiteTemplates::startable())->toContain('salon');
});

it('starts Salon with a booking page and only valid section types', function () {
    $pages = SiteStarter::pages('salon');
    expect(array_column($pages, 'key'))->toBe(['home', 'services', 'gallery', 'about', 'book', 'contact']);

    foreach ($pages as $page) {
        foreach ($page['sections'] as [$type]) {
            expect(SiteSectionTypes::TYPES)->toContain($type);
        }
    }

    $hero = $pages[0]['sections'][0];
    expect($hero[0])->toBe('hero')->and($hero[1])->toBe('bar');
});

it('seeds the Salon pages on a new site', function () {
    $site = salonSite();
    $site->pages()->create(['key' => 'home', 'slug' => '', 'title' => 'Home', 'position' => 0]);

    SiteStarter::seed($site);

    expect($site->pages()->count())->toBe(6);
});

it('keeps the day and time a client asked for', function () {
    $site = salonSite();

    $this->postJson("/api/sites/{$site->name}/enquiries", ['name' => 'Ada', 'phone' => '08031234567', 'service' => 'Silk press', 'wanted_on' => now()->addDay()->toDateString(), 'wanted_time' => '11:00'])->assertCreated();

    expect(SiteEnquiry::query()->latest('id')->first()->wanted_time)->toBe('11:00');
});

it('drops a time that comes without a day', function () {
    $site = salonSite();

    $this->postJson("/api/sites/{$site->name}/enquiries", ['name' => 'Ada', 'phone' => '08031234567', 'wanted_time' => '11:00'])->assertCreated();

    expect(SiteEnquiry::query()->latest('id')->first()->wanted_time)->toBeNull();
});

it('refuses a time that is not a time', function () {
    $site = salonSite();

    $this->postJson("/api/sites/{$site->name}/enquiries", ['name' => 'Ada', 'phone' => '08031234567', 'wanted_on' => now()->addDay()->toDateString(), 'wanted_time' => '25:99'])->assertUnprocessable()->assertJsonValidationErrors('wanted_time');
});
