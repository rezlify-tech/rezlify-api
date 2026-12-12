<?php

use App\Models\Site;
use App\Models\SiteEnquiry;
use App\Models\User;
use App\Support\SiteSectionTypes;
use App\Support\SiteStarter;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function signupSite(): Site
{
    $user = User::factory()->create();
    $site = new Site(['template_key' => 'hearth', 'mode' => 'dark', 'title' => 'Hearth Church', 'name' => 'hc'.random_int(1000, 9999)]);
    $site->user_id = $user->id;
    $site->save();
    $site->forceFill(['published' => ['title' => 'Hearth Church']])->save();

    return $site;
}

it('knows the email signup section and puts one on the Hearth home page', function () {
    expect(SiteSectionTypes::TYPES)->toContain('signup');

    $home = collect(SiteStarter::pages('hearth'))->firstWhere('key', 'home');
    $signup = collect($home['sections'])->first(fn ($section) => $section[0] === 'signup');

    expect($signup)->not->toBeNull()->and($signup[2])->toHaveKeys(['title', 'buttonLabel', 'thanks', 'note']);
});

it('takes an email signup with only a name and an email', function () {
    $site = signupSite();

    $this->postJson("/api/sites/{$site->name}/enquiries", ['name' => 'Ada', 'email' => 'ada@example.com', 'service' => 'Email signup'])->assertCreated();

    $saved = SiteEnquiry::query()->latest('id')->first();
    expect($saved->email)->toBe('ada@example.com')->and($saved->service)->toBe('Email signup');
});

it('still needs a phone number for any other message, and an email for a signup', function () {
    $site = signupSite();

    $this->postJson("/api/sites/{$site->name}/enquiries", ['name' => 'Ada', 'service' => 'Prayer request'])->assertUnprocessable()->assertJsonValidationErrors('phone');
    $this->postJson("/api/sites/{$site->name}/enquiries", ['name' => 'Ada', 'service' => 'Email signup'])->assertUnprocessable()->assertJsonValidationErrors('email');
});
