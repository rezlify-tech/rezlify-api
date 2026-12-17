<?php

use App\Models\Site;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function lgSite(): Site
{
    $user = User::factory()->create();
    $site = new Site(['template_key' => 'hearth', 'mode' => 'light', 'title' => 'Grace', 'name' => 'grace'.random_int(100, 999)]);
    $site->user_id = $user->id;
    $site->save();
    Sanctum::actingAs($user);

    return $site;
}

it('saves a logo made in the builder, with all of its settings and a long picture address', function () {
    $site = lgSite();

    $spec = ['v' => 2, 'picture' => 'https://api.rezlify.com/storage/'.str_repeat('a', 160).'.webp'];
    for ($i = 1; $i <= 44; $i++) {
        $spec["setting{$i}"] = $i % 2 ? 'value' : $i;
    }

    $this->patchJson('/api/me/site', ['logo_path' => 'https://api.rezlify.com/storage/new-logo.png', 'logo_spec' => $spec])
        ->assertOk()
        ->assertJsonPath('data.logo_path', 'https://api.rezlify.com/storage/new-logo.png')
        ->assertJsonPath('data.logo_spec.setting44', 44);

    expect($site->fresh()->logo_path)->toBe('https://api.rezlify.com/storage/new-logo.png');
});
