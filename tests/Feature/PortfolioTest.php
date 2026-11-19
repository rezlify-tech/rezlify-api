<?php

use App\Enums\ShopStatus;
use App\Models\City;
use App\Models\PortfolioProject;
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
    $this->seed(StateCitySeeder::class);
    Storage::fake('public');
    config(['rezlify.listings.disk' => 'public']);

    $ondo = State::where('slug', 'ondo')->first();
    $this->owner = User::factory()->create();
    $this->shop = new Shop([
        'name' => 'Kola Couture',
        'description' => 'Native and English wears for men and women.',
        'kind' => 'artisan',
        'trade' => 'tailor',
        'service_modes' => ['walk_in'],
        'state_id' => $ondo->id,
        'city_id' => City::where('state_id', $ondo->id)->where('slug', 'akure')->value('id'),
        'address' => '9 Arakale Road, Akure',
    ]);
    $this->shop->user_id = $this->owner->id;
    $this->shop->forceFill(['status' => ShopStatus::Active, 'approved_at' => now(), 'services_status' => 'active'])->save();
});

function workPhoto(string $name = 'work.jpg'): UploadedFile
{
    return UploadedFile::fake()->image($name, 1200, 900);
}

function addProject(array $fields = []): \Illuminate\Testing\TestResponse
{
    return test()->post('/api/me/portfolio', array_merge([
        'title' => 'Wedding agbada set',
        'description' => 'Hand-embroidered agbada for a groom and his 6 groomsmen.',
        'trade' => 'tailor',
        'link' => 'https://www.instagram.com/p/abc123',
        'completed_on' => '2026-09',
        'photos' => [workPhoto('a.jpg'), workPhoto('b.jpg')],
    ], $fields), ['Accept' => 'application/json']);
}

it('lets the owner add a project that shows on their page and in search', function () {
    Sanctum::actingAs($this->owner);

    addProject()
        ->assertCreated()
        ->assertJsonPath('data.title', 'Wedding agbada set')
        ->assertJsonPath('data.trade.name', 'Tailor / fashion designer')
        ->assertJsonPath('data.linkHost', 'instagram.com')
        ->assertJsonPath('data.completedOn', '2026-09')
        ->assertJsonPath('data.verified', false)
        ->assertJsonCount(2, 'data.photos');

    Storage::disk('public')->assertExists(PortfolioProject::first()->photos()->first()->path);

    app('auth')->forgetGuards();
    $this->getJson("/api/shops/{$this->shop->slug}/portfolio")->assertOk()->assertJsonCount(1, 'data');
    $this->getJson("/api/shops/{$this->shop->slug}")->assertJsonPath('shop.portfolio.0.title', 'Wedding agbada set');
    $this->getJson('/api/artisans?trade=tailor')
        ->assertJsonPath('data.0.projectsCount', 1)
        ->assertJsonCount(1, 'data.0.workPhotos');
});

it('checks a project', function () {
    Sanctum::actingAs($this->owner);

    addProject(['title' => ''])->assertJsonValidationErrors('title');
    addProject(['photos' => []])->assertJsonValidationErrors('photos');
    addProject(['photos' => array_map(fn ($i) => workPhoto("{$i}.jpg"), range(1, 9))])->assertJsonValidationErrors('photos');
    addProject(['link' => 'javascript:alert(1)'])->assertJsonValidationErrors('link');
    addProject(['completed_on' => now()->addMonths(2)->format('Y-m')])->assertJsonValidationErrors('completed_on');
    addProject(['trade' => 'astronaut'])->assertJsonValidationErrors('trade');
});

it('allows ten projects at most', function () {
    Sanctum::actingAs($this->owner);
    foreach (range(1, 10) as $i) {
        addProject(['title' => "Project {$i}", 'photos' => [workPhoto()]])->assertCreated();
    }

    addProject(['title' => 'Project 11'])->assertJsonValidationErrors('title');
    expect(PortfolioProject::count())->toBe(10);
});

it('edits a project: keeps some photos in a new order, removes the rest, adds new ones', function () {
    Sanctum::actingAs($this->owner);
    $id = addProject(['photos' => [workPhoto('a.jpg'), workPhoto('b.jpg'), workPhoto('c.jpg')]])->json('data.id');
    $photos = PortfolioProject::find($id)->photos()->get();
    $removed = $photos[0]->path;

    $this->post("/api/me/portfolio/{$id}", [
        'title' => 'Groom and groomsmen agbada',
        'keep' => [$photos[2]->id, $photos[1]->id],
        'photos' => [workPhoto('d.jpg')],
    ], ['Accept' => 'application/json'])
        ->assertOk()
        ->assertJsonPath('data.title', 'Groom and groomsmen agbada')
        ->assertJsonPath('data.description', null)
        ->assertJsonCount(3, 'data.photos')
        ->assertJsonPath('data.photos.0.id', $photos[2]->id)
        ->assertJsonPath('data.photos.1.id', $photos[1]->id);

    Storage::disk('public')->assertMissing($removed);

    // Keeping nothing and adding nothing leaves no photos: not allowed.
    $this->post("/api/me/portfolio/{$id}", ['title' => 'Empty'], ['Accept' => 'application/json'])->assertJsonValidationErrors('photos');
});

it('reorders and removes projects', function () {
    Sanctum::actingAs($this->owner);
    $a = addProject(['title' => 'First'])->json('data.id');
    $b = addProject(['title' => 'Second'])->json('data.id');

    $this->postJson('/api/me/portfolio/order', ['ids' => [$b, $a]])->assertOk()->assertJsonPath('data.0.title', 'Second');
    $this->postJson('/api/me/portfolio/order', ['ids' => [$b]])->assertStatus(422);

    $this->deleteJson("/api/me/portfolio/{$b}")->assertOk();
    $this->getJson('/api/me/portfolio')->assertJsonCount(1, 'data')->assertJsonPath('max', 10);
});

it('keeps each portfolio to its owner', function () {
    Sanctum::actingAs($this->owner);
    $id = addProject()->json('data.id');

    Sanctum::actingAs(User::factory()->create());
    $this->getJson('/api/me/portfolio')->assertNotFound();
    $this->deleteJson("/api/me/portfolio/{$id}")->assertNotFound();
    expect(PortfolioProject::count())->toBe(1);
});
