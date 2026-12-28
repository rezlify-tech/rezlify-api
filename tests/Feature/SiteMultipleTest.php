<?php

use App\Enums\ShopStatus;
use App\Models\City;
use App\Models\Shop;
use App\Models\Site;
use App\Models\State;
use App\Models\User;
use Database\Seeders\StateCitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function multiSiteOwner(string $name = 'Grace Chapel'): User
{
    $state = State::first();
    $shop = new Shop(['name' => $name, 'description' => 'A business.', 'kind' => 'shop', 'state_id' => $state->id, 'city_id' => City::where('state_id', $state->id)->value('id'), 'address' => '1 Church Road']);
    $shop->user_id = User::factory()->create()->id;
    $shop->forceFill(['status' => ShopStatus::Active, 'approved_at' => now()])->save();

    return $shop->user->fresh();
}

function startExtraSite($test, string $title, ?string $name = null): array
{
    return $test->postJson('/api/me/site', ['template_key' => 'hearth', 'mode' => 'dark', 'title' => $title, 'name' => $name])->assertCreated()->json('data');
}

beforeEach(function () {
    $this->seed(StateCitySeeder::class);
    $this->owner = multiSiteOwner();
    Sanctum::actingAs($this->owner);
});

it('lets a business make more than five websites, up to a hundred', function () {
    foreach (range(1, 6) as $i) {
        startExtraSite($this, "Site $i", "siteno$i");
    }
    // Fill the rest of the hundred directly.
    $first = Site::query()->firstOrFail();
    foreach (range(7, 100) as $i) {
        $copy = $first->replicate();
        $copy->forceFill(['name' => "siteno$i"])->save();
    }

    $this->postJson('/api/me/site', ['template_key' => 'hearth', 'title' => 'One more', 'name' => 'siteno101'])
        ->assertStatus(422)->assertJsonPath('message', 'You can have up to 100 websites. Delete one to make another.');

    expect(Site::count())->toBe(100);
});

it('lists the websites with the room left', function () {
    startExtraSite($this, 'First', 'firstone');
    startExtraSite($this, 'Second', 'secondone');

    $data = $this->getJson('/api/me/sites')->assertOk()->json('data');

    expect(collect($data['sites'])->pluck('title')->all())->toBe(['First', 'Second'])
        ->and($data['limit'])->toBe(100)
        ->and($data['can_create'])->toBeTrue();
});

it('works on the oldest website unless the X-Site header names another', function () {
    $first = startExtraSite($this, 'First', 'firstone');
    $second = startExtraSite($this, 'Second', 'secondone');

    expect($this->getJson('/api/me/site')->assertOk()->json('data.id'))->toBe($first['id']);

    $this->withHeader('X-Site', $second['id'])->patchJson('/api/me/site', ['tagline' => 'Only the second'])->assertOk();

    expect(Site::find($second['id'])->tagline)->toBe('Only the second')
        ->and(Site::find($first['id'])->tagline)->not->toBe('Only the second')
        ->and($this->withHeader('X-Site', $second['id'])->getJson('/api/me/site')->json('data.title'))->toBe('Second');
});

it('does not let one business reach another business\'s website', function () {
    $mine = startExtraSite($this, 'Mine', 'mineonly');

    Sanctum::actingAs(multiSiteOwner('Other Shop'));
    $theirs = startExtraSite($this, 'Theirs', 'theirsonly');

    $this->withHeader('X-Site', $mine['id'])->getJson('/api/me/site')->assertNotFound();
    $this->withHeader('X-Site', $mine['id'])->patchJson('/api/me/site', ['tagline' => 'Hacked'])->assertNotFound();
    $this->deleteJson('/api/me/sites/'.$mine['id'])->assertNotFound();
    expect(Site::find($mine['id']))->not->toBeNull()
        ->and($this->getJson('/api/me/sites')->json('data.sites.0.id'))->toBe($theirs['id']);
});

it('deletes a website and frees the room and the address', function () {
    $first = startExtraSite($this, 'First', 'firstone');
    $second = startExtraSite($this, 'Second', 'secondone');

    $this->deleteJson('/api/me/sites/'.$first['id'])->assertOk();

    expect(Site::find($first['id']))->toBeNull()
        ->and(Site::count())->toBe(1)
        // with no header the next oldest becomes the default
        ->and($this->getJson('/api/me/site')->json('data.id'))->toBe($second['id']);

    startExtraSite($this, 'Again', 'firstone');
    expect(Site::count())->toBe(2);
});

it('keeps a website that has orders', function () {
    $made = startExtraSite($this, 'Shop site', 'shopsite');
    Site::find($made['id'])->orders()->forceCreate([
        'code' => 'A7K2Q9', 'customer_name' => 'Ada', 'phone' => '+2348031234567', 'delivery_method' => 'pickup', 'subtotal' => 100000,
    ]);

    $this->deleteJson('/api/me/sites/'.$made['id'])->assertStatus(422);

    expect(Site::find($made['id']))->not->toBeNull();
});
