<?php

use App\Models\HostedReport;
use App\Models\User;
use App\Notifications\RezlifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->hostingFolder = sys_get_temp_dir().'/rz-safety-'.uniqid();
    config(['hosting.path' => $this->hostingFolder, 'hosting.min_free_bytes' => 0]);
    Notification::fake();
    Sanctum::actingAs(User::factory()->create(['email_verified_at' => now()]));
});

afterEach(fn () => File::deleteDirectory($this->hostingFolder));

function safetyPage(string $body, string $title = 'My shop'): string
{
    return "<!DOCTYPE html><html><head><title>{$title}</title></head><body>{$body}</body></html>";
}

it('refuses a website that asks for bank or card secrets', function (string $body) {
    $this->postJson('/api/me/hosted-sites', ['name' => 'quickcash', 'code' => safetyPage($body)])->assertUnprocessable()->assertJsonValidationErrors('file');
    expect(file_exists($this->hostingFolder.'/quickcash/live'))->toBeFalse();
    $this->getJson('/api/me/hosted-sites/check?name=quickcash')->assertJsonPath('data.free', true);
})->with([
    'card' => ['<form><input name="card_number"><input placeholder="CVV"></form>'],
    'otp by label' => ['<label>Enter OTP</label><input name="x">'],
    'bvn' => ['<input placeholder="Your BVN">'],
    'pin' => ['<input name="pin" type="tel">'],
    'wallet' => ['<textarea placeholder="Paste your recovery phrase"></textarea>'],
    'built by script' => ['<script>document.body.innerHTML = \'<input name="atm pin">\'</script>'],
]);

it('refuses a sign-in page that carries a bank name', function () {
    $code = safetyPage('<h1>OPay</h1><input type="email"><input type="password">', 'OPay login');
    $this->postJson('/api/me/hosted-sites', ['name' => 'oplogin', 'code' => $code])->assertUnprocessable();
});

it('lets ordinary websites through without a word', function () {
    $code = safetyPage('<h1>Mama Put</h1><p>Pin your location. We accept OPay transfers.</p><form action="https://formspree.io/f/x"><input name="phone"><input name="pincode"><textarea name="opinion"></textarea></form>');
    $this->postJson('/api/me/hosted-sites', ['name' => 'mamaput', 'code' => $code])->assertCreated();
    expect(HostedReport::count())->toBe(0);
    Notification::assertNothingSent();
});

it('publishes a doubtful website and puts it on the admin list once', function () {
    $code = safetyPage('<h1>Class portal</h1><input name="user"><input type="password">');
    $id = $this->postJson('/api/me/hosted-sites', ['name' => 'classdesk', 'code' => $code])->assertCreated()->json('data.id');
    expect(HostedReport::pluck('reason')->all())->toBe(['Automatic check: Has a password box.']);
    HostedReport::query()->update(['handled_at' => now()]);
    $this->postJson("/api/me/hosted-sites/{$id}/versions", ['code' => $code])->assertOk();
    expect(HostedReport::count())->toBe(1);
    Notification::assertSentOnDemandTimes(RezlifyEmail::class, count(config('rezlify.admin_emails')));
});

it('keeps the old version when an update is refused, and scans what is already live', function () {
    $id = $this->postJson('/api/me/hosted-sites', ['name' => 'goodshop', 'code' => safetyPage('<h1>Shop</h1>')])->assertCreated()->json('data.id');
    $this->postJson("/api/me/hosted-sites/{$id}/versions", ['code' => safetyPage('<input name="cvv">')])->assertUnprocessable();
    $live = $this->hostingFolder.'/goodshop/live/index.html';
    expect(File::get($live))->toContain('Shop');

    // A page that went live before there was a check.
    File::put($live, safetyPage('<input name="cvv">'));
    $this->artisan('hosting:scan')->expectsOutputToContain('1 to look at')->assertSuccessful();
    expect(HostedReport::first()->reason)->toContain('card numbers')->and(file_exists($live))->toBeTrue();
});
