<?php

use App\Models\MailCampaign;
use App\Models\MailRecipient;
use App\Models\User;
use App\Support\MailAudience;
use App\Support\MailBlocks;
use App\Support\MailRenderer;
use App\Support\MailSender;
use App\Support\MailTemplates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function mlAdmin(): User
{
    $u = User::factory()->create(['role' => 'admin']);
    $u->forceFill(['email_verified_at' => now()])->save();
    Sanctum::actingAs($u);

    return $u;
}

function mlPerson(string $name = 'Ada Obi', array $o = []): User
{
    $u = User::factory()->create(['name' => $name] + $o);
    $u->forceFill(['email_verified_at' => now()])->save();

    return $u;
}

function mlSentCount(): int
{
    return Mail::mailer()->getSymfonyTransport()->messages()->count();
}

beforeEach(function () {
    config(['mail.default' => 'array', 'rezlify.mail.pause_ms' => 0]);
});

it('gives each template filled-in content that renders in light, dark and auto', function () {
    foreach (MailTemplates::all() as $key => $t) {
        expect($t['blocks'])->not->toBeEmpty()
            ->and(MailBlocks::clean($t['blocks']))->toHaveCount(count($t['blocks']));
        foreach (['light', 'dark', 'auto'] as $mode) {
            $html = (new MailRenderer)->render($t, ['first_name' => 'Ada', 'unsubscribe_url' => 'https://x.test/u', 'mode' => $mode]);
            expect($html)->toContain('Unsubscribe')->and($html)->toContain('https://x.test/u');
        }
    }
    expect((new MailRenderer)->render(MailTemplates::find('books'), ['mode' => 'auto']))->toContain('prefers-color-scheme')
        ->and((new MailRenderer)->render(MailTemplates::find('books'), ['mode' => 'light']))->not->toContain('prefers-color-scheme')
        ->and((new MailRenderer)->render(MailTemplates::find('note'), ['mode' => 'light']))->not->toContain('rezlify-mark.png');
});

it('escapes text, drops unsafe links and fills in the first name', function () {
    $html = (new MailRenderer)->render([
        'subject' => 'Hi {first_name}',
        'options' => ['header' => false],
        'blocks' => [
            ['type' => 'text', 'text' => 'Hello {first_name} <script>alert(1)</script>'],
            ['type' => 'button', 'label' => 'Bad', 'url' => 'javascript:alert(1)'],
            ['type' => 'button', 'label' => 'Good', 'url' => '/earnings'],
            ['type' => 'nonsense'],
        ],
    ], ['first_name' => 'Ada']);

    expect($html)->not->toContain('<script>')->and($html)->toContain('Hello Ada')
        ->and($html)->not->toContain('javascript:')->and($html)->toContain('/earnings')->and($html)->not->toContain('>Bad<');
});

it('makes a campaign from a template and saves edits', function () {
    mlAdmin();
    $id = $this->postJson('/api/admin/mailing', ['template' => 'offer'])->assertCreated()->json('campaign.id');

    $this->patchJson("/api/admin/mailing/$id", [
        'name' => 'December offer', 'subject' => 'A new subject', 'preheader' => 'Short line', 'audience' => 'everyone',
        'options' => ['header' => true],
        'blocks' => [['type' => 'heading', 'tag' => '', 'text' => 'Hello'], ['type' => 'bogus'], ['type' => 'divider']],
    ])->assertOk()->assertJsonPath('campaign.subject', 'A new subject')->assertJsonCount(2, 'campaign.blocks');

    $this->getJson('/api/admin/mailing')->assertOk()->assertJsonPath('campaigns.0.name', 'December offer');
    $this->getJson('/api/admin/mailing/meta')->assertOk()->assertJsonCount(5, 'templates')->assertJsonPath('dailyCap', 60);
});

it('keeps non-staff out', function () {
    Sanctum::actingAs(mlPerson());
    $this->getJson('/api/admin/mailing')->assertNotFound();
});

it('previews unsaved changes in light and dark', function () {
    mlAdmin();
    $r = $this->postJson('/api/admin/mailing/preview', ['subject' => 'S', 'blocks' => [['type' => 'heading', 'tag' => '', 'text' => 'Big news']], 'mode' => 'dark'])->assertOk();
    expect($r->json('html'))->toContain('Big news')->and($r->json('html'))->toContain('!important');
});

it('works out who is in each group and leaves out unsubscribed and unconfirmed people', function () {
    $admin = mlAdmin();
    $a = mlPerson('Ada Obi');
    mlPerson('Bola Ade', ['marketing_unsubscribed_at' => now()]);
    $c = mlPerson('Chidi Eze');
    $c->forceFill(['verified_at' => now()])->save();
    User::factory()->create(['name' => 'Unconfirmed', 'email_verified_at' => null]);

    expect(MailAudience::query('everyone')->count())->toBe(3)
        ->and(MailAudience::query('verified')->count())->toBe(1)
        ->and(MailAudience::query('me', $admin)->pluck('id')->all())->toBe([$admin->id])
        ->and(MailAudience::query('quiet')->count())->toBeGreaterThanOrEqual(1);
});

it('sends in batches, personalises each email and stops at the daily limit', function () {
    $admin = mlAdmin();
    foreach (range(1, 4) as $i) {
        mlPerson("Person$i Name");
    }
    $c = MailCampaign::query()->create(['name' => 'T', 'subject' => 'Hi {first_name}', 'template' => 'note', 'audience' => 'everyone',
        'options' => ['header' => true], 'blocks' => MailTemplates::find('note')['blocks'], 'status' => 'draft', 'created_by' => (string) $admin->id]);

    expect((new MailSender)->start($c))->toBe(5);
    \App\Models\Setting::set('mailing_daily_cap', 3);

    expect((new MailSender)->run())->toBe(3)->and(mlSentCount())->toBe(3);
    expect($c->fresh()->status)->toBe('sending');

    expect((new MailSender)->run())->toBe(0);

    \App\Models\Setting::set('mailing_daily_cap', 60);
    expect((new MailSender)->run())->toBe(2);
    expect($c->fresh()->status)->toBe('sent')->and($c->fresh()->counts())->toMatchArray(['sent' => 5, 'queued' => 0, 'failed' => 0]);

    $sent = Mail::mailer()->getSymfonyTransport()->messages()->first()->getOriginalMessage();
    expect($sent->getSubject())->toStartWith('Hi ')->and($sent->getHeaders()->has('List-Unsubscribe'))->toBeTrue();
});

it('skips people who unsubscribe after the email was queued', function () {
    $admin = mlAdmin();
    $p = mlPerson('Late Leaver');
    $c = MailCampaign::query()->create(['name' => 'T', 'subject' => 'S', 'template' => 'note', 'audience' => 'verified',
        'options' => ['header' => false], 'blocks' => [['type' => 'divider']], 'status' => 'draft', 'created_by' => (string) $admin->id]);
    $p->forceFill(['verified_at' => now()])->save();
    (new MailSender)->start($c);
    $p->forceFill(['marketing_unsubscribed_at' => now()])->save();

    (new MailSender)->run();

    expect(MailRecipient::query()->where('user_id', $p->id)->value('status'))->toBe('skipped')->and(mlSentCount())->toBe(0);
});

it('sends from the admin screen now, shows the history, and can be cancelled', function () {
    mlAdmin();
    mlPerson('Ada Obi');
    $id = $this->postJson('/api/admin/mailing', ['template' => 'books'])->json('campaign.id');
    $this->patchJson("/api/admin/mailing/$id", ['name' => 'Books', 'subject' => 'Hello', 'audience' => 'everyone', 'options' => ['header' => true],
        'blocks' => MailTemplates::find('books')['blocks']])->assertOk();

    $this->postJson("/api/admin/mailing/$id/send", ['when' => 'now'])->assertOk()->assertJsonPath('campaign.status', 'sending')->assertJsonPath('campaign.counts.total', 2);
    $this->patchJson("/api/admin/mailing/$id", ['name' => 'x', 'subject' => 'y', 'audience' => 'me', 'blocks' => []])->assertStatus(422);

    $this->postJson("/api/admin/mailing/$id/cancel")->assertOk()->assertJsonPath('campaign.status', 'cancelled')->assertJsonPath('campaign.counts.skipped', 2);
});

it('refuses to send to nobody or an empty email, and schedules for later', function () {
    mlAdmin();
    $id = $this->postJson('/api/admin/mailing', ['template' => 'note'])->json('campaign.id');
    $this->patchJson("/api/admin/mailing/$id", ['name' => 'N', 'subject' => 'S', 'audience' => 'verified', 'blocks' => [['type' => 'divider']]])->assertOk();
    $this->postJson("/api/admin/mailing/$id/send", ['when' => 'now'])->assertStatus(422);

    $future = now('Africa/Lagos')->addDay()->format('Y-m-d\TH:i');
    $this->postJson("/api/admin/mailing/$id/send", ['when' => 'later', 'send_at' => $future])->assertOk()->assertJsonPath('campaign.status', 'scheduled');
    $this->postJson("/api/admin/mailing/$id/unschedule")->assertOk()->assertJsonPath('campaign.status', 'draft');
    $this->postJson("/api/admin/mailing/$id/send", ['when' => 'later', 'send_at' => '2020-01-01T10:00'])->assertStatus(422);
});

it('starts a scheduled campaign when its time comes', function () {
    $admin = mlAdmin();
    $c = MailCampaign::query()->create(['name' => 'T', 'subject' => 'S', 'template' => 'note', 'audience' => 'me',
        'options' => ['header' => false], 'blocks' => [['type' => 'text', 'text' => 'Hi', 'strong' => false]], 'status' => 'scheduled',
        'send_at' => now()->subMinute(), 'created_by' => (string) $admin->id]);

    expect((new MailSender)->run())->toBe(1)->and($c->fresh()->status)->toBe('sent');
});

it('sends a test copy to the staff member', function () {
    $admin = mlAdmin();
    $id = $this->postJson('/api/admin/mailing', ['template' => 'offer'])->json('campaign.id');

    $this->postJson("/api/admin/mailing/$id/test")->assertOk()->assertJsonPath('sentTo', $admin->email);

    expect(mlSentCount())->toBe(1)
        ->and(Mail::mailer()->getSymfonyTransport()->messages()->first()->getOriginalMessage()->getSubject())->toStartWith('[Test] ');
});

it('stores a picture for an email and gives back its address', function () {
    \Illuminate\Support\Facades\Storage::fake(\App\Support\ImageStore::disk());
    mlAdmin();

    $r = $this->postJson('/api/admin/mailing/image', ['image' => \Illuminate\Http\UploadedFile::fake()->image('banner.png', 1400, 700)])->assertCreated();

    expect($r->json('url'))->toStartWith('http');
    $this->postJson('/api/admin/mailing/image', ['image' => \Illuminate\Http\UploadedFile::fake()->create('x.pdf', 10, 'application/pdf')])->assertStatus(422);
});

it('unsubscribes and resubscribes through the signed link', function () {
    $p = mlPerson('Ada Obi');
    $url = MailSender::unsubscribeUrl($p);

    $this->get($url)->assertOk()->assertSee('Unsubscribe me');
    expect($p->fresh()->marketing_unsubscribed_at)->toBeNull();

    $this->post($url)->assertOk()->assertSee('You are unsubscribed');
    expect($p->fresh()->marketing_unsubscribed_at)->not->toBeNull();

    $this->post($url, ['action' => 'resubscribe'])->assertOk();
    expect($p->fresh()->marketing_unsubscribed_at)->toBeNull();

    $this->get('/api/unsubscribe/'.$p->id.'?signature=bad')->assertForbidden();
});
