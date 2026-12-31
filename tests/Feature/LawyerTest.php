<?php

use App\Enums\ShopStatus;
use App\Enums\UserRole;
use App\Models\City;
use App\Models\LawyerPayment;
use App\Models\LawyerProfile;
use App\Models\Shop;
use App\Models\State;
use App\Models\User;
use App\Notifications\RezlifyEmail;
use Database\Seeders\StateCitySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(StateCitySeeder::class);
    Notification::fake();
    Storage::fake('local');
    Storage::fake('public');
    config(['rezlify.listings.disk' => 'public', 'rezlify.admin_emails' => ['myrezlify@gmail.com'], 'rezlify.business_bank' => ['name' => 'Test Bank', 'account_number' => '0123456789', 'account_name' => 'REZLIFY LTD']]);

    $this->lawyerShop = lawyerBusiness('Adeyemi & Co Chambers', 'ondo', 'akure');
    $this->owner = $this->lawyerShop->user->fresh();

    $this->moderator = User::factory()->create();
    $this->moderator->forceFill(['role' => UserRole::Moderator])->save();
    $this->moderator = $this->moderator->fresh();
    $this->admin = User::factory()->create();
    $this->admin->forceFill(['role' => UserRole::Admin])->save();
    $this->admin = $this->admin->fresh();
});

/** An approved business page in a town, for a new owner. */
function lawyerBusiness(string $name, string $state, string $town): Shop
{
    $st = State::where('slug', $state)->firstOrFail();
    $shop = new Shop([
        'name' => $name,
        'description' => 'Legal practice for individuals and small businesses.',
        'kind' => 'professional',
        'state_id' => $st->id,
        'city_id' => City::where('state_id', $st->id)->where('slug', $town)->value('id'),
        'address' => '12 Oba Adesida Road',
    ]);
    $shop->user_id = User::factory()->create()->id;
    $shop->forceFill(['status' => ShopStatus::Active, 'approved_at' => now()])->save();

    return $shop->load('user');
}

function lawyerDetails(array $over = []): array
{
    return array_merge([
        'enrolment_number' => 'SCN 012345',
        'call_year' => 2014,
        'nba_branch' => 'Akure',
        'firm' => 'Adeyemi & Co Chambers',
        'practice_areas' => ['Property and land', 'Corporate and commercial'],
        'languages' => ['English', 'Yoruba'],
        'consults' => ['in_person', 'online'],
        'contact_phone' => '+234 803 123 4567',
        'contact_email' => 'Chambers@Adeyemi.ng',
        'certificate' => UploadedFile::fake()->create('call-to-bar.pdf', 300, 'application/pdf'),
    ], $over);
}

/** Send details, approve them and confirm a payment: a listed lawyer. */
function listLawyer(Shop $shop, array $over = []): LawyerProfile
{
    Sanctum::actingAs($shop->user->fresh());
    test()->post('/api/me/lawyer', lawyerDetails($over), ['Accept' => 'application/json'])->assertCreated();
    $p = LawyerProfile::where('shop_id', $shop->id)->first();
    Sanctum::actingAs(test()->admin);
    test()->postJson("/api/admin/lawyers/{$p->id}/approve")->assertOk();
    test()->postJson("/api/admin/lawyers/{$p->id}/payment/confirm")->assertOk();

    return $p->fresh();
}

it('lets an approved business send lawyer details, kept privately for our team', function () {
    Sanctum::actingAs($this->owner);

    $this->getJson('/api/me/lawyer')->assertOk()
        ->assertJsonPath('data.profile', null)
        ->assertJsonPath('data.canApply', true)
        ->assertJsonPath('data.listing.feeNaira', 10000)
        ->assertJsonPath('data.listing.periodMonths', 6)
        ->assertJsonPath('data.listing.bank.accountNumber', '0123456789');

    $this->post('/api/me/lawyer', lawyerDetails(), ['Accept' => 'application/json'])
        ->assertCreated()
        ->assertJsonPath('data.profile.status', 'pending')
        ->assertJsonPath('data.profile.enrolmentNumber', 'SCN012345')
        ->assertJsonPath('data.profile.listed', false);

    $p = LawyerProfile::first();
    Storage::disk('local')->assertExists($p->certificate_path);
    Storage::disk('public')->assertMissing($p->certificate_path);
    Notification::assertSentOnDemand(RezlifyEmail::class, fn ($n) => $n->kind === 'lawyer_submitted_admin');

    // Not twice while it's being checked.
    $this->post('/api/me/lawyer', lawyerDetails(), ['Accept' => 'application/json'])->assertStatus(409);
});

it('checks the details', function () {
    Sanctum::actingAs($this->owner);

    $this->post('/api/me/lawyer', lawyerDetails(['enrolment_number' => '']), ['Accept' => 'application/json'])->assertJsonValidationErrors('enrolment_number');
    $this->post('/api/me/lawyer', lawyerDetails(['call_year' => now('Africa/Lagos')->year + 1]), ['Accept' => 'application/json'])->assertJsonValidationErrors('call_year');
    $this->post('/api/me/lawyer', lawyerDetails(['practice_areas' => ['Space law']]), ['Accept' => 'application/json'])->assertJsonValidationErrors('practice_areas.0');
    $this->post('/api/me/lawyer', lawyerDetails(['consults' => []]), ['Accept' => 'application/json'])->assertJsonValidationErrors('consults');
    $this->post('/api/me/lawyer', lawyerDetails(['contact_phone' => '12345']), ['Accept' => 'application/json'])->assertJsonValidationErrors('contact_phone');
    $this->post('/api/me/lawyer', lawyerDetails(['certificate' => null]), ['Accept' => 'application/json'])->assertJsonValidationErrors('certificate');

    // A business still waiting for approval can't send them yet.
    $this->lawyerShop->forceFill(['status' => ShopStatus::Pending])->save();
    $this->post('/api/me/lawyer', lawyerDetails(), ['Accept' => 'application/json'])->assertStatus(409);
});

it('stops one enrolment number being used twice', function () {
    listLawyer($this->lawyerShop);
    $other = lawyerBusiness('Copycat Chambers', 'lagos', 'ikeja');

    Sanctum::actingAs($other->user->fresh());
    $this->post('/api/me/lawyer', lawyerDetails(['enrolment_number' => 'scn012345']), ['Accept' => 'application/json'])
        ->assertJsonValidationErrors('enrolment_number');
});

it('lets staff check the certificate and approve or turn down', function () {
    Sanctum::actingAs($this->owner);
    $this->post('/api/me/lawyer', lawyerDetails(), ['Accept' => 'application/json'])->assertCreated();
    $p = LawyerProfile::first();

    // Not for ordinary users.
    $this->getJson('/api/admin/lawyers')->assertNotFound();

    Sanctum::actingAs($this->moderator);
    $this->getJson('/api/admin/lawyers')->assertOk()
        ->assertJsonPath('counts.pending', 1)
        ->assertJsonPath('data.0.enrolmentNumber', 'SCN012345')
        ->assertJsonPath('data.0.business.name', 'Adeyemi & Co Chambers')
        ->assertJsonPath('data.0.hasCertificate', true);
    $this->get("/api/admin/lawyers/{$p->id}/certificate")->assertOk();

    $this->postJson("/api/admin/lawyers/{$p->id}/reject", ['reason' => 'short'])->assertJsonValidationErrors('reason');
    $this->postJson("/api/admin/lawyers/{$p->id}/reject", ['reason' => 'The enrolment number does not match the name on the certificate.'])->assertOk();
    Notification::assertSentTo($this->owner, RezlifyEmail::class, fn ($n) => $n->kind === 'lawyer_rejected');

    // They fix it and send again; the old certificate can stay.
    Sanctum::actingAs($this->owner);
    $this->getJson('/api/me/lawyer')->assertJsonPath('data.profile.status', 'rejected')->assertJsonPath('data.profile.reason', 'The enrolment number does not match the name on the certificate.');
    $this->post('/api/me/lawyer', lawyerDetails(['enrolment_number' => 'SCN012346', 'certificate' => null]), ['Accept' => 'application/json'])
        ->assertCreated()->assertJsonPath('data.profile.status', 'pending');

    Sanctum::actingAs($this->moderator);
    $this->postJson("/api/admin/lawyers/{$p->id}/approve")->assertOk()->assertJsonPath('data.status', 'approved');
    Notification::assertSentTo($this->owner, RezlifyEmail::class, fn ($n) => $n->kind === 'lawyer_approved');
});

it('lists a lawyer only once their payment is confirmed, for the set period', function () {
    Sanctum::actingAs($this->owner);
    $this->post('/api/me/lawyer', lawyerDetails(), ['Accept' => 'application/json'])->assertCreated();
    $p = LawyerProfile::first();

    // Can't pay before the details are confirmed.
    $this->postJson('/api/me/lawyer/payment')->assertStatus(409);

    Sanctum::actingAs($this->moderator);
    $this->postJson("/api/admin/lawyers/{$p->id}/approve")->assertOk();
    $this->getJson('/api/lawyers')->assertJsonPath('meta.total', 0); // checked, but not paid

    Sanctum::actingAs($this->owner);
    $this->postJson('/api/me/lawyer/payment', ['payer_name' => 'Tunde Adeyemi'])->assertCreated()->assertJsonPath('data.profile.pendingPayment.amountNaira', 10000);
    $this->postJson('/api/me/lawyer/payment')->assertStatus(409);
    Notification::assertSentOnDemand(RezlifyEmail::class, fn ($n) => $n->kind === 'lawyer_payment_requested_admin');

    // Moderators can't confirm money.
    Sanctum::actingAs($this->moderator);
    $this->postJson("/api/admin/lawyers/{$p->id}/payment/confirm")->assertForbidden();

    $this->freezeTime();
    Sanctum::actingAs($this->admin);
    $this->getJson('/api/admin/lawyers?status=payments')->assertJsonPath('data.0.pendingPayment.payerName', 'Tunde Adeyemi');
    $this->postJson("/api/admin/lawyers/{$p->id}/payment/confirm")->assertOk()->assertJsonPath('data.listed', true);

    expect($p->fresh()->listed_until->toDateString())->toBe(now('Africa/Lagos')->startOfDay()->addMonthsNoOverflow(6)->toDateString())
        ->and(LawyerPayment::first()->status)->toBe(LawyerPayment::CONFIRMED);
    Notification::assertSentTo($this->owner, RezlifyEmail::class, fn ($n) => $n->kind === 'lawyer_listed');

    app('auth')->forgetGuards();
    $this->getJson('/api/lawyers')->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.name', 'Adeyemi & Co Chambers')
        ->assertJsonPath('data.0.callYear', 2014)
        ->assertJsonPath('data.0.verified', true)
        ->assertJsonPath('data.0.phone', '08031234567')
        ->assertJsonPath('data.0.whatsapp', '2348031234567')
        ->assertJsonPath('data.0.email', 'chambers@adeyemi.ng')
        ->assertJsonMissingPath('data.0.enrolmentNumber');
    $this->getJson("/api/shops/{$this->lawyerShop->slug}")->assertJsonPath('shop.lawyer.firm', 'Adeyemi & Co Chambers');

    // Paying again before it ends adds the new period on to the end.
    $this->postJson("/api/admin/lawyers/{$p->id}/payment/confirm")->assertUnauthorized();
    Sanctum::actingAs($this->admin);
    $this->postJson("/api/admin/lawyers/{$p->id}/payment/confirm")->assertOk();
    expect($p->fresh()->listed_until->toDateString())->toBe(now('Africa/Lagos')->startOfDay()->addMonthsNoOverflow(6)->addMonthsNoOverflow(6)->toDateString());

    // Past the end, they drop out of the directory (the badge and page stay).
    $this->travelTo(now()->addMonths(13));
    $this->getJson('/api/lawyers')->assertJsonPath('meta.total', 0);
});

it('declines a payment it cannot find, with a reason', function () {
    Sanctum::actingAs($this->owner);
    $this->post('/api/me/lawyer', lawyerDetails(), ['Accept' => 'application/json'])->assertCreated();
    $p = LawyerProfile::first();
    $p->forceFill(['status' => LawyerProfile::APPROVED])->save();
    $this->postJson('/api/me/lawyer/payment')->assertCreated();

    Sanctum::actingAs($this->admin);
    $this->postJson("/api/admin/lawyers/{$p->id}/payment/decline", ['reason' => 'No transfer with your reference has arrived yet.'])->assertOk();

    Sanctum::actingAs($this->owner);
    $this->getJson('/api/me/lawyer')
        ->assertJsonPath('data.profile.pendingPayment', null)
        ->assertJsonPath('data.profile.lastDeclined.reason', 'No transfer with your reference has arrived yet.');
});

it('filters the directory by place, practice area and online consultations', function () {
    listLawyer($this->lawyerShop);
    listLawyer(lawyerBusiness('Lagos Law Partners', 'lagos', 'ikeja'), ['enrolment_number' => 'SCN099999', 'practice_areas' => ['Family and divorce'], 'consults' => ['in_person']]);
    listLawyer(lawyerBusiness('Abuja Online Legal', 'fct-abuja', 'abuja'), ['enrolment_number' => 'SCN055555', 'practice_areas' => ['Corporate and commercial'], 'consults' => ['online']]);

    app('auth')->forgetGuards();
    $this->getJson('/api/lawyers')->assertJsonPath('meta.total', 3);
    // Ondo: the Akure lawyer first, then those who consult online from elsewhere.
    $this->getJson('/api/lawyers?state=ondo')->assertJsonPath('meta.total', 2)->assertJsonPath('data.0.name', 'Adeyemi & Co Chambers');
    $this->getJson('/api/lawyers?state=lagos&city=ikeja')->assertJsonPath('meta.total', 3)->assertJsonPath('data.0.name', 'Lagos Law Partners');
    $this->getJson('/api/lawyers?area='.urlencode('Family and divorce'))->assertJsonPath('meta.total', 1);
    $this->getJson('/api/lawyers?online=1')->assertJsonPath('meta.total', 2);
    $this->getJson('/api/lawyers?area=Astrology')->assertJsonValidationErrors('area');
});

it('reminds lawyers a week before their listing ends, once', function () {
    $p = listLawyer($this->lawyerShop);
    $p->forceFill(['listed_until' => now('Africa/Lagos')->addDays(5)->toDateString()])->save();

    Artisan::call('lawyers:remind');
    Artisan::call('lawyers:remind');

    $reminders = Notification::sent($this->owner, RezlifyEmail::class, fn ($n) => $n->kind === 'lawyer_ending_soon');
    expect($reminders)->toHaveCount(1);
    expect($p->fresh()->reminded_at)->not->toBeNull();
});
