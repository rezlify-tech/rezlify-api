<?php

use App\Models\Site;
use App\Models\User;
use App\Notifications\RezlifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

function fsSite(array $books): Site
{
    $user = User::factory()->create();
    $site = new Site(['template_key' => 'hearth', 'mode' => 'light', 'title' => 'Ada Obi', 'name' => 'fs'.random_int(1000, 9999)]);
    $site->user_id = $user->id;
    $site->save();
    $page = $site->pages()->create(['key' => 'home', 'slug' => '', 'title' => 'Home', 'position' => 0]);
    $page->sections()->create(['type' => 'books', 'variant' => 'shelf', 'position' => 0, 'is_visible' => true, 'content' => ['items' => $books], 'settings' => []]);
    $site->publish();

    return $site->fresh();
}

function fsJoin(Site $site, string $email = 'reader@example.com'): void
{
    test()->postJson("/api/sites/{$site->name}/enquiries", ['name' => 'Tola', 'email' => $email, 'service' => 'Email signup'])->assertCreated();
}

function fsWelcome(string $email = 'reader@example.com'): ?RezlifyEmail
{
    $found = null;
    Notification::assertSentOnDemand(RezlifyEmail::class, function ($n, $channels, $notifiable) use ($email, &$found) {
        if (($notifiable->routes['mail'] ?? null) === $email) {
            $found = $n;
        }

        return true;
    });

    return $found;
}

it('emails the first free sample on the shelf to a new subscriber', function () {
    Notification::fake();
    $site = fsSite([
        ['title' => 'Draft only', 'readUrl' => ''],
        ['title' => 'A Plan for the Year', 'readUrl' => '/read/abc123'],
        ['title' => 'Second', 'readUrl' => '/read/zzz'],
    ]);

    fsJoin($site);

    $mail = fsWelcome();
    expect($mail->actionText)->toBe('Read the free sample')
        ->and($mail->actionPath)->toBe(config('rezlify.web_url').'/read/abc123')
        ->and(implode(' ', $mail->lines))->toContain('A Plan for the Year');
});

it('sends only the plain thank-you when no book has a link to read', function () {
    Notification::fake();
    $site = fsSite([['title' => 'No link yet', 'readUrl' => '']]);

    fsJoin($site);

    $mail = fsWelcome();
    expect($mail->actionText)->toBeNull()->and($mail->actionPath)->toBeNull();
});

it('never sends a link that is not on Rezlify', function () {
    Notification::fake();
    $site = fsSite([['title' => 'Elsewhere', 'readUrl' => 'https://evil.example.org/read/1'], ['title' => 'Protocol relative', 'readUrl' => '//evil.example.org/x']]);

    fsJoin($site);

    expect(fsWelcome()->actionPath)->toBeNull();
});

it('sends the sample once, even if the same email joins again', function () {
    Notification::fake();
    $site = fsSite([['title' => 'A Plan for the Year', 'readUrl' => '/read/abc123']]);

    fsJoin($site);
    fsJoin($site);

    $sent = [];
    Notification::assertSentOnDemand(RezlifyEmail::class, function ($n, $channels, $notifiable) use (&$sent) {
        if (($notifiable->routes['mail'] ?? null) === 'reader@example.com') {
            $sent[] = $n->actionText;
        }

        return true;
    });
    expect($sent)->toBe(['Read the free sample', null]);
});

it('does not send a sample for an ordinary message', function () {
    Notification::fake();
    $site = fsSite([['title' => 'A Plan for the Year', 'readUrl' => '/read/abc123']]);

    $this->postJson("/api/sites/{$site->name}/enquiries", ['name' => 'Tola', 'phone' => '08031234567', 'email' => 'reader@example.com', 'service' => 'A question'])->assertCreated();

    expect(fsWelcome()->actionText)->toBeNull();
});
