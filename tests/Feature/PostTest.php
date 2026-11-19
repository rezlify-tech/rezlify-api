<?php

use App\Enums\ShopStatus;
use App\Enums\UserStatus;
use App\Models\City;
use App\Models\Post;
use App\Models\Shop;
use App\Models\State;
use App\Models\User;
use Database\Seeders\StateCitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    \App\Models\Setting::set('feed', 'on'); // the feed is off by default
    $this->seed(StateCitySeeder::class);
    Storage::fake('public');
    config(['rezlify.listings.disk' => 'public', 'rezlify.posts.per_day' => 5]);

    $this->ondo = State::where('slug', 'ondo')->first();
    $this->akure = City::where('state_id', $this->ondo->id)->where('slug', 'akure')->first();
    $this->ada = User::factory()->create(['name' => 'Ada Obi', 'state_id' => $this->ondo->id, 'city_id' => $this->akure->id]);
});

/** An approved electrician's business page in Akure, owned by a new user. */
function feedElectrician(): Shop
{
    $owner = User::factory()->create(['name' => 'Segun Ade']);
    $shop = new Shop([
        'name' => 'Bright Sparks Electrical',
        'description' => 'House wiring, sockets, DB boxes and inverter installation.',
        'kind' => 'artisan',
        'trade' => 'electrician',
        'service_modes' => ['home'],
        'state_id' => test()->ondo->id,
        'city_id' => test()->akure->id,
        'address' => '4 Oba Adesida Road, Akure',
    ]);
    $shop->user_id = $owner->id;
    $shop->forceFill(['status' => ShopStatus::Active, 'approved_at' => now(), 'services_status' => 'active'])->save();

    return $shop;
}

function feedPhoto(string $name = 'work.jpg'): UploadedFile
{
    return UploadedFile::fake()->image($name, 1200, 900);
}

it('lets anyone post a request with just text, in their own town', function () {
    Sanctum::actingAs($this->ada);

    $this->post('/api/posts', ['body' => 'Looking for a team of electricians to rewire a 4-bedroom duplex in Alagbaka.', 'trade' => 'electrician'], ['Accept' => 'application/json'])
        ->assertCreated()
        ->assertJsonPath('data.author.type', 'person')
        ->assertJsonPath('data.author.name', 'Ada Obi')
        ->assertJsonPath('data.trade.name', 'Electrician')
        ->assertJsonPath('data.place', 'Akure, Ondo')
        ->assertJsonPath('data.photos', [])
        ->assertJsonPath('data.mine', true);
});

it('lets a business owner post photos as their business', function () {
    $shop = feedElectrician();
    Sanctum::actingAs($shop->user);

    $res = $this->post('/api/posts', ['body' => 'Finished this DB box today.', 'as' => 'business', 'photos' => [feedPhoto(), feedPhoto('b.jpg')]], ['Accept' => 'application/json'])
        ->assertCreated()
        ->assertJsonPath('data.author.type', 'business')
        ->assertJsonPath('data.author.name', 'Bright Sparks Electrical')
        ->assertJsonPath('data.author.slug', $shop->slug)
        ->assertJsonPath('data.trade.slug', 'electrician') // its own trade, tagged automatically
        ->assertJsonCount(2, 'data.photos');

    $post = Post::find($res->json('data.id'));
    expect($post->photos_count)->toBe(2);
    Storage::disk('public')->assertExists($post->photos()->first()->path);
});

it('only lets approved business pages post as a business', function () {
    Sanctum::actingAs($this->ada);
    $this->postJson('/api/posts', ['body' => 'New stock just landed!', 'as' => 'business'])->assertJsonValidationErrors('as');

    $shop = feedElectrician();
    $shop->forceFill(['status' => ShopStatus::Pending])->save();
    Sanctum::actingAs($shop->user->fresh());
    $this->postJson('/api/posts', ['body' => 'New stock just landed!', 'as' => 'business'])->assertJsonValidationErrors('as');
});

it('needs text or a photo, and blocks payment scams', function () {
    Sanctum::actingAs($this->ada);

    $this->postJson('/api/posts', [])->assertJsonValidationErrors('body');
    $this->postJson('/api/posts', ['body' => '   '])->assertJsonValidationErrors('body');
    $this->postJson('/api/posts', ['body' => "Pay into my brother's account and I'll deliver tomorrow"])->assertJsonValidationErrors('body');
    $this->postJson('/api/posts', ['body' => 'Hello', 'trade' => 'astronaut'])->assertJsonValidationErrors('trade');
    $this->postJson('/api/posts', ['body' => 'Hello there', 'state' => 'ondo', 'city' => 'atlantis'])->assertJsonValidationErrors('city');
    $this->postJson('/api/posts', ['body' => 'Hello there', 'city' => 'akure'])->assertJsonValidationErrors('state');

    $this->post('/api/posts', ['photos' => [feedPhoto()]], ['Accept' => 'application/json'])->assertCreated(); // a photo alone is fine
});

it('limits posts per day', function () {
    config(['rezlify.posts.per_day' => 2]);
    Sanctum::actingAs($this->ada);

    $this->postJson('/api/posts', ['body' => 'First post here'])->assertCreated();
    $this->postJson('/api/posts', ['body' => 'Second post here'])->assertCreated();
    $this->postJson('/api/posts', ['body' => 'Third post here'])->assertStatus(429);
});

it('shows the feed newest first, with filters for town, trade and who posted', function () {
    $shop = feedElectrician();
    Sanctum::actingAs($shop->user);
    $this->post('/api/posts', ['body' => 'Rewired a shop today.', 'as' => 'business', 'photos' => [feedPhoto()]], ['Accept' => 'application/json'])->assertCreated();

    $this->travel(1)->minutes();
    Sanctum::actingAs($this->ada);
    $this->postJson('/api/posts', ['body' => 'Need a tailor for aso ebi, 12 people.', 'trade' => 'tailor'])->assertCreated();

    $this->travel(1)->minutes();
    $lagos = City::whereHas('state', fn ($q) => $q->where('slug', 'lagos'))->first();
    $this->postJson('/api/posts', ['body' => 'Anyone selling a used generator in Lagos?', 'state' => 'lagos', 'city' => $lagos->slug])->assertCreated();

    app('auth')->forgetGuards();
    $this->getJson('/api/feed')->assertOk()->assertJsonCount(3, 'data')
        ->assertJsonPath('data.0.body', 'Anyone selling a used generator in Lagos?')
        ->assertJsonPath('data.0.mine', false)
        ->assertJsonPath('data.2.author.type', 'business');

    $this->getJson('/api/feed?city=akure')->assertJsonCount(2, 'data');
    $this->getJson('/api/feed?state=lagos')->assertJsonCount(1, 'data');
    $this->getJson('/api/feed?trade=tailor')->assertJsonCount(1, 'data')->assertJsonPath('data.0.trade.slug', 'tailor');
    $this->getJson('/api/feed?from=business')->assertJsonCount(1, 'data');
    $this->getJson('/api/feed?from=people')->assertJsonCount(2, 'data');

    $this->getJson("/api/shops/{$shop->slug}/posts")->assertJsonCount(1, 'data');
    $this->getJson("/api/users/{$this->ada->id}/posts")->assertJsonCount(2, 'data');
});

it('pages through the feed with a cursor', function () {
    foreach (range(1, 14) as $i) {
        $post = new Post(['body' => "Post number {$i}"]);
        $post->user_id = $this->ada->id;
        $post->state_id = $this->ondo->id;
        $post->city_id = $this->akure->id;
        $post->created_at = now()->subMinutes(20 - $i);
        $post->save();
    }

    $first = $this->getJson('/api/feed')->assertJsonCount(12, 'data')->assertJsonPath('data.0.body', 'Post number 14');
    $cursor = $first->json('nextCursor');
    expect($cursor)->not->toBeNull();

    $this->getJson('/api/feed?cursor='.urlencode($cursor))->assertJsonCount(2, 'data')->assertJsonPath('data.1.body', 'Post number 1')->assertJsonPath('nextCursor', null);
});

it('hides posts that were taken down, from suspended people, or from pages no longer live', function () {
    $shop = feedElectrician();
    Sanctum::actingAs($shop->user);
    $business = $this->post('/api/posts', ['as' => 'business', 'photos' => [feedPhoto()]], ['Accept' => 'application/json'])->json('data.id');
    $personal = $this->postJson('/api/posts', ['body' => 'Happy Sunday everyone'])->json('data.id');

    Sanctum::actingAs($this->ada);
    $hidden = $this->postJson('/api/posts', ['body' => 'Something we took down'])->json('data.id');
    Post::whereKey($hidden)->update(['hidden_at' => now(), 'hidden_reason' => 'spam']);

    $this->getJson('/api/feed')->assertJsonCount(2, 'data');
    $this->getJson("/api/posts/{$hidden}")->assertOk()->assertJsonPath('data.hidden', true); // its author still sees it

    $shop->forceFill(['status' => ShopStatus::Suspended])->save();
    $this->getJson('/api/feed')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $personal);
    $this->getJson("/api/posts/{$business}")->assertNotFound();

    $shop->user->forceFill(['status' => UserStatus::Suspended])->save();
    $this->getJson('/api/feed')->assertJsonCount(0, 'data');
});

it('lets only the author delete a post, and removes its photos', function () {
    Sanctum::actingAs($this->ada);
    $id = $this->post('/api/posts', ['body' => 'My new shoes', 'photos' => [feedPhoto()]], ['Accept' => 'application/json'])->json('data.id');
    $path = Post::find($id)->photos()->first()->path;

    Sanctum::actingAs(User::factory()->create());
    $this->deleteJson("/api/posts/{$id}")->assertNotFound();

    Sanctum::actingAs($this->ada);
    $this->deleteJson("/api/posts/{$id}")->assertOk();
    expect(Post::find($id))->toBeNull();
    Storage::disk('public')->assertMissing($path);
});

it('asks for a verified email before posting', function () {
    Sanctum::actingAs(User::factory()->create(['email_verified_at' => null]));

    $this->postJson('/api/posts', ['body' => 'Hello Rezlify'])->assertForbidden();
});

it('hides the whole feed while staff have it switched off', function () {
    Sanctum::actingAs($this->ada);
    $id = $this->postJson('/api/posts', ['body' => 'Posted while the feed was on'])->assertCreated()->json('data.id');
    $this->getJson('/api/features')->assertJsonPath('feed', true);

    \App\Models\Setting::set('feed', 'off');

    $this->getJson('/api/features')->assertJsonPath('feed', false);
    $this->getJson('/api/feed')->assertNotFound();
    $this->getJson("/api/posts/{$id}")->assertNotFound();
    $this->getJson("/api/posts/{$id}/comments")->assertNotFound();
    $this->postJson('/api/posts', ['body' => 'Trying to post'])->assertNotFound();
    $this->postJson("/api/posts/{$id}/like")->assertNotFound();

    Sanctum::actingAs(User::factory()->create());
    $this->postJson('/api/conversations', ['post_id' => $id, 'body' => 'Hello'])->assertNotFound();

    // Nothing was deleted: switching it back on shows the post again.
    \App\Models\Setting::set('feed', 'on');
    $this->getJson("/api/posts/{$id}")->assertOk();
});
