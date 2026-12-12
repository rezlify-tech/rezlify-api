<?php

use App\Support\SiteStarter;

it('gives the Hearth mission a name line the owner can fill for the photo layout', function () {
    $home = collect(SiteStarter::pages('hearth'))->firstWhere('key', 'home');
    $mission = collect($home['sections'])->first(fn ($section) => $section[0] === 'about');

    expect($mission[1])->toBe('mission')
        ->and($mission[2])->toHaveKey('byline');
});
