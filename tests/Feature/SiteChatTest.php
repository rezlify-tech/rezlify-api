<?php

use App\Models\Conversation;
use App\Models\Site;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function scSite(User $owner, string $name = 'zuri', bool $published = true): Site
{
    $site = new Site(['template_key' => 'boutique', 'mode' => 'light', 'title' => 'Zuri Boutique', 'name' => $name]);
    $site->user_id = $owner->id;
    $site->published = $published ? ['title' => 'Zuri Boutique', 'pages' => []] : null;
    $site->save();

    return $site;
}

it('lets a visitor chat with the owner of a website, and keeps it as one chat per website', function () {
    $owner = User::factory()->create();
    $site = scSite($owner);
    $visitor = User::factory()->create();
    Sanctum::actingAs($visitor);

    $first = $this->postJson('/api/conversations', ['site' => 'zuri', 'body' => 'Do you have this in size 40?'])
        ->assertCreated()
        ->assertJsonPath('data.about', 'site')
        ->assertJsonPath('data.site.name', 'zuri')
        ->assertJsonPath('data.site.title', 'Zuri Boutique')
        ->assertJsonPath('data.site.isMine', false)
        ->assertJsonPath('data.otherUser.id', $owner->id)
        ->json('data.id');

    $second = $this->postJson('/api/conversations', ['site' => 'zuri', 'body' => 'Hello again'])->assertCreated()->json('data.id');

    expect($second)->toBe($first)
        ->and(Conversation::where('site_id', $site->id)->count())->toBe(1)
        ->and(Conversation::find($first)->messages()->count())->toBe(2)
        ->and(Conversation::find($first)->seller_id)->toBe($owner->id);
});

it('shows the owner the chat from their side', function () {
    $owner = User::factory()->create();
    scSite($owner);
    Sanctum::actingAs(User::factory()->create());
    $this->postJson('/api/conversations', ['site' => 'zuri', 'body' => 'Hi'])->assertCreated();

    Sanctum::actingAs($owner);
    $this->getJson('/api/conversations')->assertOk()
        ->assertJsonPath('data.0.about', 'site')
        ->assertJsonPath('data.0.role', 'selling')
        ->assertJsonPath('data.0.site.isMine', true);
});

it('does not let owners write to themselves, or visitors write to a website that is not live', function () {
    $owner = User::factory()->create();
    scSite($owner);
    scSite($owner, 'draftshop', published: false);

    Sanctum::actingAs($owner);
    $this->postJson('/api/conversations', ['site' => 'zuri', 'body' => 'Hi'])->assertUnprocessable();

    Sanctum::actingAs(User::factory()->create());
    $this->postJson('/api/conversations', ['site' => 'draftshop', 'body' => 'Hi'])->assertNotFound();
    $this->postJson('/api/conversations', ['site' => 'nosuchsite', 'body' => 'Hi'])->assertNotFound();
});

it('still needs one of an ad, a post or a website, and a message', function () {
    Sanctum::actingAs(User::factory()->create());

    $this->postJson('/api/conversations', ['body' => 'Hi'])->assertUnprocessable();
    $this->postJson('/api/conversations', ['site' => 'zuri'])->assertUnprocessable();
});
