<?php

use App\Models\StaffActivity;
use App\Models\StaffRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    $this->super = User::factory()->create(['role' => 'admin', 'name' => 'Sola Super'])->fresh();
});

it('records what staff change, with their note, and not what they only look at', function () {
    $bad = User::factory()->create(['name' => 'Spam Seller'])->fresh();

    Sanctum::actingAs($this->super);
    $this->getJson('/api/admin/users')->assertOk(); // looking isn't logged
    $this->postJson("/api/admin/users/{$bad->id}/suspend", ['note' => 'Selling fake phones'])->assertOk();
    $this->patchJson('/api/admin/settings', ['fee_percent' => 2])->assertOk();
    $this->postJson("/api/admin/users/{$bad->id}/suspend", ['note' => 'Again'])->assertStatus(422); // failed: not logged

    expect(StaffActivity::count())->toBe(2);

    $this->getJson('/api/admin/activity')
        ->assertOk()
        ->assertJsonPath('data.0.action', 'Changed settings')
        ->assertJsonPath('data.0.summary', 'Changed: fee_percent')
        ->assertJsonPath('data.1.action', 'Suspended an account')
        ->assertJsonPath('data.1.area', 'users')
        ->assertJsonPath('data.1.subject.id', $bad->id)
        ->assertJsonPath('data.1.summary', 'Selling fake phones')
        ->assertJsonPath('data.1.staff.name', 'Sola Super')
        ->assertJsonPath('data.1.staff.role', 'Super admin')
        ->assertJsonPath('meta.people.0.name', 'Sola Super');

    $this->getJson('/api/admin/activity?area=settings')->assertJsonCount(1, 'data');
    $this->getJson('/api/admin/activity?staff='.$bad->id)->assertJsonCount(0, 'data');
});

it('notes the role when staff are added or changed', function () {
    $ada = User::factory()->create(['email' => 'ada@example.com'])->fresh();

    Sanctum::actingAs($this->super);
    $this->postJson('/api/admin/staff', ['email' => 'ada@example.com', 'role_id' => StaffRole::idFor('finance')])->assertOk();

    $this->getJson('/api/admin/activity')
        ->assertJsonPath('data.0.action', 'Added staff')
        ->assertJsonPath('data.0.summary', 'Email: ada@example.com · Role: Finance');
});

it('only shows the log to people who manage staff', function () {
    $finance = User::factory()->create()->fresh();
    $finance->forceFill(['staff_role_id' => StaffRole::idFor('finance')])->save();

    Sanctum::actingAs($finance->fresh());
    $this->getJson('/api/admin/activity')->assertForbidden();
});

it('records admin sign-ins', function () {
    $this->super->forceFill(['password' => 'Secret123'])->save();
    $challenge = $this->postJson('/api/admin-auth/login', ['email' => $this->super->email, 'password' => 'Secret123'])->json('challenge');
    $mail = Notification::sent($this->super, \App\Notifications\RezlifyEmail::class)->last();
    preg_match('/\b(\d{6})\b/', $mail->subject, $m);
    $this->postJson('/api/admin-auth/verify', ['challenge' => $challenge, 'code' => $m[1]])->assertOk();

    $sign = StaffActivity::where('area', 'sign_in')->first();
    expect($sign)->not->toBeNull()
        ->and($sign->user_id)->toBe($this->super->id);
});
