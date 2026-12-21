<?php

use App\Models\MailCampaign;
use App\Models\User;
use App\Support\MailRenderer;
use App\Support\MailTemplates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function mpAdmin(): User
{
    $u = User::factory()->create(['role' => 'admin']);
    $u->forceFill(['email_verified_at' => now()])->save();
    Sanctum::actingAs($u);

    return $u;
}

beforeEach(function () {
    config(['mail.default' => 'array', 'rezlify.mail.pause_ms' => 0]);
});

it('renders the plain style as a letter, without logo, pictures, boxes or buttons', function () {
    $campaign = MailTemplates::find('books');
    $campaign['options'] = ['header' => true, 'plain' => true];
    $campaign['blocks'][] = ['type' => 'image', 'url' => 'https://example.com/a.jpg', 'alt' => 'x', 'link' => '', 'caption' => '', 'style' => 'full'];

    foreach (['light', 'dark', 'auto'] as $mode) {
        $html = (new MailRenderer)->render($campaign, ['first_name' => 'Ada', 'unsubscribe_url' => 'https://x.test/u', 'mode' => $mode]);

        expect($html)->not->toContain('<img')
            ->and($html)->not->toContain('rezlify-mark.png')
            ->and($html)->not->toContain('border-radius:999px')
            ->and($html)->toContain('Start my book')
            ->and($html)->toContain('/account/website/books')
            ->and($html)->toContain('https://x.test/u')
            ->and($html)->toContain('1. Upload or paste');
    }
});

it('makes the personal note plain by default', function () {
    expect(MailTemplates::find('note')['options'])->toBe(['header' => false, 'plain' => true]);
    foreach (['books', 'offer', 'newsletter', 'website'] as $key) {
        expect(MailTemplates::find($key)['options']['plain'] ?? false)->toBeFalse();
    }
});

it('saves the sender name and plain style, and previews them', function () {
    mpAdmin();
    $id = $this->postJson('/api/admin/mailing', ['template' => 'offer'])->json('campaign.id');

    $r = $this->patchJson("/api/admin/mailing/$id", [
        'name' => 'N', 'subject' => 'S', 'from_name' => 'Olumide from Rezlify', 'audience' => 'me',
        'options' => ['header' => true, 'plain' => true], 'blocks' => MailTemplates::find('offer')['blocks'],
    ])->assertOk();

    expect($r->json('campaign.fromName'))->toBe('Olumide from Rezlify')->and($r->json('campaign.options.plain'))->toBeTrue();

    $html = $this->postJson('/api/admin/mailing/preview', ['subject' => 'S', 'options' => ['plain' => true], 'blocks' => MailTemplates::find('offer')['blocks']])->json('html');
    expect($html)->not->toContain('<img')->and($html)->toContain('Publish your book this week.');

    $copy = $this->postJson("/api/admin/mailing/$id/duplicate")->assertCreated();
    expect($copy->json('campaign.fromName'))->toBe('Olumide from Rezlify')->and($copy->json('campaign.options.plain'))->toBeTrue();
});

it('sends with the chosen sender name', function () {
    mpAdmin();
    $c = MailCampaign::query()->create([
        'name' => 'T', 'subject' => 'S', 'from_name' => 'Olumide from Rezlify', 'template' => 'note', 'audience' => 'me',
        'options' => ['header' => false, 'plain' => true], 'blocks' => MailTemplates::find('note')['blocks'], 'status' => 'draft',
    ]);

    $this->postJson("/api/admin/mailing/{$c->id}/test")->assertOk();

    $mail = Mail::mailer()->getSymfonyTransport()->messages()->first()->getOriginalMessage();
    expect($mail->getFrom()[0]->getName())->toBe('Olumide from Rezlify');
});
