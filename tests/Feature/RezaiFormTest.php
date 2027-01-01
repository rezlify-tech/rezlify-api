<?php

use App\Models\HostedSite;
use App\Models\RezaiEnquiry;
use App\Models\RezaiProject;
use App\Models\User;
use App\Notifications\RezlifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->root = sys_get_temp_dir().'/rz-form-'.uniqid();
    config(['rezai.path' => $this->root.'/projects', 'hosting.path' => $this->root.'/hosted', 'hosting.min_free_bytes' => 0]);
    Notification::fake();
    Sanctum::actingAs($this->user = User::factory()->create());
    $this->project = RezaiProject::create(['user_id' => $this->user->id, 'title' => 'Salon', 'status' => 'ready', 'version' => 1, 'messages' => [], 'preview_token' => str_repeat('a', 40)]);
    File::ensureDirectoryExists($this->project->folder(1));
    File::put($this->project->folder(1).'/index.html', '<!doctype html><form class="book" data-rz-form="Booking request" action="#" method="get"><input name="Your name"><button type="submit">Send</button></form><form id="other"></form>');
});

afterEach(fn () => File::deleteDirectory($this->root));

function rezaiPublishSalon(): HostedSite
{
    test()->postJson('/api/me/rezai/'.test()->project->id.'/publish', ['name' => 'sela-salon'])->assertSuccessful();

    return HostedSite::query()->where('name', 'sela-salon')->firstOrFail();
}

it('points marked forms at us when published and in the preview, and leaves the project files alone', function () {
    rezaiPublishSalon();
    $live = File::get($this->root.'/hosted/sela-salon/live/index.html');
    expect($live)->toContain('class="book" data-rz-form="Booking request" method="post" action="'.url('/api').'/site-forms/sela-salon"')
        ->toContain('name="rz_form" value="Booking request"')->toContain('name="rz_hp"')->toContain('<form id="other"></form>')
        ->not->toContain('method="get"')
        ->and(File::get($this->project->folder(1).'/index.html'))->toContain('action="#"');
    expect($this->get('/api/rezai-preview/'.str_repeat('a', 40).'/index.html')->assertOk()->getContent())->toContain('/api/site-forms-preview"');
    $this->post('/api/site-forms-preview', ['Your_name' => 'Ada'])->assertOk()->assertSee('Nothing was sent');
    expect(RezaiEnquiry::count())->toBe(0);
});

it('keeps a visitor\'s message, emails the owner, and shows it to the owner only', function () {
    rezaiPublishSalon();
    $this->post('/api/site-forms/sela-salon', ['rz_form' => 'Booking request', 'rz_hp' => '', 'Your_name' => 'Ada [click](http://bad.test)', 'Phone_number' => '08031234567', 'Card_number' => '4111', 'Password' => 'x'])
        ->assertOk()->assertSee('Your message was sent');
    expect(RezaiEnquiry::sole()->fields)->toBe([['Your name', 'Ada [click](http://bad.test)'], ['Phone number', '08031234567']]);
    Notification::assertSentTo($this->user, RezlifyEmail::class, fn (RezlifyEmail $mail) => $mail->kind === 'rezai_enquiry' && ! str_contains(implode(' ', $mail->lines), '](') && ! str_contains(implode(' ', $mail->lines), '://'));

    $id = $this->project->id;
    $this->getJson("/api/me/rezai/{$id}")->assertJsonPath('data.site.new_messages', 1);
    $entry = $this->getJson("/api/me/rezai/{$id}/inbox")->assertJsonPath('data.0.is_new', true)->assertJsonPath('data.0.form', 'Booking request')->json('data.0.id');
    $this->getJson("/api/me/rezai/{$id}")->assertJsonPath('data.site.new_messages', 0);

    Sanctum::actingAs(User::factory()->create());
    $this->getJson("/api/me/rezai/{$id}/inbox")->assertNotFound();
    $this->deleteJson("/api/me/rezai/{$id}/inbox/{$entry}")->assertNotFound();
    Sanctum::actingAs($this->user);
    $this->deleteJson("/api/me/rezai/{$id}/inbox/{$entry}")->assertOk();
    expect(RezaiEnquiry::count())->toBe(0);
});

it('turns away bots, empty forms, floods and websites that are offline', function () {
    $site = rezaiPublishSalon();
    $this->post('/api/site-forms/sela-salon', ['rz_hp' => 'spam', 'Name' => 'Bot'])->assertOk();
    $this->post('/api/site-forms/sela-salon', ['Name' => '   '])->assertStatus(422);
    expect(RezaiEnquiry::count())->toBe(0);
    foreach (range(1, 5) as $n) {
        $this->post('/api/site-forms/sela-salon', ['Name' => 'Ada '.$n])->assertOk();
    }
    $this->post('/api/site-forms/sela-salon', ['Name' => 'Ada 6'])->assertStatus(429);
    $site->forceFill(['taken_down_at' => now()])->save();
    $this->post('/api/site-forms/sela-salon', ['Name' => 'Ada'])->assertStatus(404);
    expect(RezaiEnquiry::count())->toBe(5);
});
