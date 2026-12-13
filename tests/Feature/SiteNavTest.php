<?php

use App\Models\Site;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function snShop(): Site
{
    $user = User::factory()->create();
    $site = new Site(['template_key' => 'hearth', 'mode' => 'light', 'title' => 'Grace', 'name' => 'sn'.random_int(1000, 9999)]);
    $site->user_id = $user->id;
    $site->save();
    foreach ([['home', '', 'Home'], ['about', 'about', 'About'], ['give', 'give', 'Giving']] as $i => [$key, $slug, $title]) {
        $site->pages()->create(['key' => $key, 'slug' => $slug, 'title' => $title, 'position' => $i, 'is_visible' => true, 'show_in_menu' => true]);
    }
    Sanctum::actingAs($user);

    return $site;
}

it('has no menu settings until the owner makes some', function () {
    $site = snShop();

    $this->getJson('/api/me/site')->assertOk()->assertJsonPath('data.nav', null);
    expect($site->snapshot())->not->toHaveKey('nav');
});

it('saves the menu items with their own words, drop-downs and buttons', function () {
    $site = snShop();

    $this->patchJson('/api/me/site', ['nav' => ['items' => [
        ['id' => 'a1', 'kind' => 'page', 'page' => 'about', 'label' => '  Who we are '],
        ['id' => 'a2', 'kind' => 'link', 'label' => 'Ministries', 'children' => [
            ['kind' => 'page', 'page' => 'give'],
            ['kind' => 'link', 'label' => 'Youth on Facebook', 'link' => 'https://facebook.com/graceyouth'],
        ]],
        ['id' => 'a3', 'kind' => 'button', 'label' => 'Watch live', 'link' => 'https://youtube.com/@grace', 'style' => 'outline'],
    ]]])->assertOk()
        ->assertJsonPath('data.nav.items.0.label', 'Who we are')
        ->assertJsonPath('data.nav.items.1.children.1.link', 'https://facebook.com/graceyouth')
        ->assertJsonPath('data.nav.items.2.style', 'outline');

    $nav = $site->fresh()->nav;
    expect($nav['items'])->toHaveCount(3)->and($nav['items'][1]['children'])->toHaveCount(2);
    expect($site->fresh()->snapshot()['nav']['items'][0]['id'])->toBe('a1');
});

it('drops items that point at a page that is gone, extra buttons and anything nested deeper', function () {
    $site = snShop();

    $this->patchJson('/api/me/site', ['nav' => ['items' => [
        ['kind' => 'page', 'page' => 'removed'],
        ['kind' => 'page', 'page' => 'about', 'children' => [['kind' => 'page', 'page' => 'give', 'children' => [['kind' => 'page', 'page' => 'home']]]]],
        ['kind' => 'button', 'label' => 'One', 'link' => '/give'],
        ['kind' => 'button', 'label' => 'Two', 'link' => '/give'],
        ['kind' => 'button', 'label' => 'Three', 'link' => '/give'],
    ]]])->assertOk();

    $items = $site->fresh()->nav['items'];
    expect($items)->toHaveCount(3)
        ->and($items[0]['page'])->toBe('about')
        ->and($items[0]['children'][0])->not->toHaveKey('children')
        ->and(collect($items)->where('kind', 'button')->count())->toBe(2);
});

it('refuses a link that is not a real place', function () {
    snShop();

    $this->patchJson('/api/me/site', ['nav' => ['items' => [['kind' => 'link', 'label' => 'Bad', 'link' => 'javascript:alert(1)']]]])->assertStatus(422);
    $this->patchJson('/api/me/site', ['nav' => ['items' => [['kind' => 'button', 'label' => 'Bad', 'link' => '//evil.example']]]])->assertStatus(422);
});

it('keeps the ready-made places and paths of the site as links', function () {
    $site = snShop();

    $this->patchJson('/api/me/site', ['nav' => ['items' => [
        ['kind' => 'link', 'label' => 'Chat', 'link' => 'rezlify:whatsapp'],
        ['kind' => 'link', 'label' => 'Giving', 'link' => '/give'],
    ]]])->assertOk();

    expect($site->fresh()->nav['items'][0]['link'])->toBe('rezlify:whatsapp');
});

it('goes back to the menu made from the pages when it is cleared', function () {
    $site = snShop();
    $this->patchJson('/api/me/site', ['nav' => ['items' => [['kind' => 'page', 'page' => 'about']]]])->assertOk();

    $this->patchJson('/api/me/site', ['nav' => null])->assertOk()->assertJsonPath('data.nav', null);
    expect($site->fresh()->nav)->toBeNull();
});

it('leaves the menu alone when other things are saved', function () {
    $site = snShop();
    $this->patchJson('/api/me/site', ['nav' => ['items' => [['kind' => 'page', 'page' => 'about']]]])->assertOk();

    $this->patchJson('/api/me/site', ['tagline' => 'Come as you are'])->assertOk();
    expect($site->fresh()->nav['items'])->toHaveCount(1);
});

it('shows as an unpublished change until the owner publishes', function () {
    $site = snShop();
    $site->publish();
    expect($site->fresh()->hasUnpublishedChanges())->toBeFalse();

    $this->patchJson('/api/me/site', ['nav' => ['items' => [['kind' => 'page', 'page' => 'about']]]])->assertOk();
    expect($site->fresh()->hasUnpublishedChanges())->toBeTrue();

    $site->fresh()->publish();
    expect($site->fresh()->hasUnpublishedChanges())->toBeFalse()
        ->and($site->fresh()->published['nav']['items'][0]['page'])->toBe('about');
});

it('keeps the menu when the design is switched', function () {
    $site = snShop();
    $this->patchJson('/api/me/site', ['nav' => ['items' => [['kind' => 'page', 'page' => 'about', 'label' => 'Us']]]])->assertOk();

    $this->postJson('/api/me/site/template', ['template_key' => 'cornerstone'])->assertOk();

    expect($site->fresh()->nav['items'][0]['label'])->toBe('Us');
});
