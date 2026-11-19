<?php

use App\Enums\UserRole;
use App\Models\StaffRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/** A staff member with the given role (by slug). */
function staffWith(string $slug, array $attrs = []): User
{
    $user = User::factory()->create($attrs);
    $user->forceFill(['staff_role_id' => StaffRole::idFor($slug)])->save();

    return $user->fresh();
}

beforeEach(function () {
    $this->super = User::factory()->create(['role' => 'admin', 'name' => 'Sola Super'])->fresh();
});

it('starts with Super admin and ready-made roles, and keeps the old roles in step', function () {
    expect(StaffRole::pluck('slug')->all())->toContain('super-admin', 'moderator', 'content-moderator', 'verification-officer', 'support', 'finance');

    // The old "admin" role is a Super admin; "moderator" is a Moderator.
    expect($this->super->staffRole->slug)->toBe('super-admin')
        ->and($this->super->hasPermission('settings.manage'))->toBeTrue();
    $mod = User::factory()->create(['role' => 'moderator'])->fresh();
    expect($mod->staffRole->slug)->toBe('moderator')
        ->and($mod->hasPermission('ads.review'))->toBeTrue()
        ->and($mod->hasPermission('money.confirm'))->toBeFalse();

    // And the other way round: a staff role sets the old column.
    $finance = staffWith('finance');
    expect($finance->role)->toBe(UserRole::Moderator)->and($finance->isStaff())->toBeTrue();

    Sanctum::actingAs($finance);
    $this->getJson('/api/auth/me')
        ->assertJsonPath('data.staff.role.name', 'Finance')
        ->assertJsonPath('data.staff.permissions', fn ($p) => in_array('money.confirm', $p, true) && ! in_array('ads.review', $p, true));
});

it('lets each role into its own areas only', function () {
    Sanctum::actingAs(staffWith('finance'));
    $this->getJson('/api/admin/bookings')->assertOk();
    $this->getJson('/api/admin/awards')->assertOk();
    $this->getJson('/api/admin/listings')->assertForbidden();
    $this->getJson('/api/admin/verifications')->assertForbidden();
    $this->getJson('/api/admin/settings')->assertNotFound(); // settings stay hidden
    $this->getJson('/api/admin/staff')->assertForbidden();

    Sanctum::actingAs(staffWith('content-moderator'));
    $this->getJson('/api/admin/listings')->assertOk();
    $this->getJson('/api/admin/reports')->assertOk();
    $this->getJson('/api/admin/users')->assertOk();
    $this->getJson('/api/admin/bookings')->assertForbidden();
    $this->postJson('/api/admin/users/'.User::factory()->create()->id.'/suspend', ['note' => 'Spamming'])->assertForbidden();

    // Not staff: the admin area doesn't exist.
    Sanctum::actingAs(User::factory()->create()->fresh());
    $this->getJson('/api/admin/listings')->assertNotFound();

    // Suspended staff can't get in.
    $gone = staffWith('support');
    $gone->forceFill(['status' => 'suspended'])->save();
    Sanctum::actingAs($gone->fresh());
    $this->getJson('/api/admin/users')->assertNotFound();
});

it('lets a Super admin add, change and remove staff', function () {
    $ada = User::factory()->create(['email' => 'ada@example.com', 'name' => 'Ada'])->fresh();
    $finance = StaffRole::idFor('finance');
    $support = StaffRole::idFor('support');

    Sanctum::actingAs($this->super);
    $this->postJson('/api/admin/staff', ['email' => 'nobody@example.com', 'role_id' => $finance])->assertUnprocessable();
    $this->postJson('/api/admin/staff', ['email' => 'ADA@example.com', 'role_id' => $finance])
        ->assertOk()
        ->assertJsonPath('message', 'Ada is now staff.');
    expect($ada->fresh()->staffRole->slug)->toBe('finance');
    $this->postJson('/api/admin/staff', ['email' => 'ada@example.com', 'role_id' => $support])->assertUnprocessable(); // already staff

    $this->patchJson("/api/admin/staff/{$ada->id}", ['role_id' => $support])->assertOk();
    expect($ada->fresh()->staffRole->slug)->toBe('support');

    $this->deleteJson("/api/admin/staff/{$ada->id}")->assertOk();
    expect($ada->fresh()->isStaff())->toBeFalse()
        ->and($ada->fresh()->role)->toBe(UserRole::User);

    // Nobody changes their own role, and there's always a Super admin.
    $this->patchJson("/api/admin/staff/{$this->super->id}", ['role_id' => $support])->assertUnprocessable();
});

it('keeps Super admins for Super admins', function () {
    // A role that manages staff, but isn't Super admin.
    $hr = StaffRole::create(['slug' => 'hr', 'name' => 'HR', 'permissions' => ['staff.manage', 'users.view']]);
    $manager = User::factory()->create()->fresh();
    $manager->forceFill(['staff_role_id' => $hr->id])->save();
    $target = User::factory()->create(['email' => 'tunde@example.com'])->fresh();

    Sanctum::actingAs($manager->fresh());
    $this->postJson('/api/admin/staff', ['email' => 'tunde@example.com', 'role_id' => StaffRole::idFor('super-admin')])->assertForbidden();
    $this->deleteJson("/api/admin/staff/{$this->super->id}")->assertForbidden();
    $this->postJson('/api/admin/staff', ['email' => 'tunde@example.com', 'role_id' => StaffRole::idFor('support')])->assertOk();
    expect($target->fresh()->staffRole->slug)->toBe('support');
});

it('lets staff managers create, edit and delete roles', function () {
    Sanctum::actingAs($this->super);

    $this->postJson('/api/admin/roles', ['name' => 'Night shift', 'permissions' => ['pilot.fly']])->assertJsonValidationErrors('permissions.0');
    $this->postJson('/api/admin/roles', ['name' => 'Night shift', 'permissions' => []])->assertJsonValidationErrors('permissions');
    $res = $this->postJson('/api/admin/roles', ['name' => 'Night shift', 'description' => 'Ads and reports overnight', 'permissions' => ['ads.review', 'reports.handle']])
        ->assertCreated();
    $role = collect($res->json('roles'))->firstWhere('name', 'Night shift');
    expect($role['slug'])->toBe('night-shift')
        ->and($role['permissions'])->toBe(['ads.review', 'reports.handle']);
    $this->postJson('/api/admin/roles', ['name' => 'Night shift', 'permissions' => ['ads.review']])->assertJsonValidationErrors('name');

    $this->patchJson("/api/admin/roles/{$role['id']}", ['permissions' => ['ads.review', 'reports.handle', 'towns.manage']])->assertOk();
    $night = staffWith('night-shift');
    expect($night->hasPermission('towns.manage'))->toBeTrue();

    // Can't delete a role someone has; can't touch Super admin.
    $this->deleteJson("/api/admin/roles/{$role['id']}")->assertUnprocessable();
    $super = StaffRole::idFor('super-admin');
    $this->patchJson("/api/admin/roles/{$super}", ['permissions' => ['ads.review']])->assertUnprocessable();
    $this->deleteJson("/api/admin/roles/{$super}")->assertUnprocessable();

    $night->forceFill(['staff_role_id' => null])->save();
    $this->deleteJson("/api/admin/roles/{$role['id']}")->assertOk();

    $this->getJson('/api/admin/staff')
        ->assertOk()
        ->assertJsonPath('permissions.0.key', 'ads.review')
        ->assertJsonPath('staff.0.role.isSuperAdmin', true);
});

it('lets report handlers suspend or take ads down only when their role allows it', function () {
    $night = StaffRole::create(['slug' => 'reports-only', 'name' => 'Reports only', 'permissions' => ['reports.handle']]);
    $staff = User::factory()->create()->fresh();
    $staff->forceFill(['staff_role_id' => $night->id])->save();
    $bad = User::factory()->create()->fresh();
    $reporter = User::factory()->create()->fresh();
    Sanctum::actingAs($reporter);
    $this->postJson('/api/reports', ['type' => 'user', 'id' => $bad->id, 'reason' => 'scam', 'details' => 'Asked me to pay first.'])->assertCreated();

    Sanctum::actingAs($staff->fresh());
    $this->postJson('/api/admin/reports/resolve', ['type' => 'user', 'id' => $bad->id, 'action' => 'suspend_user', 'note' => 'Scammer'])->assertForbidden();
    expect($bad->fresh()->isActive())->toBeTrue();
    $this->postJson('/api/admin/reports/resolve', ['type' => 'user', 'id' => $bad->id, 'action' => 'dismiss', 'note' => 'Not enough to act on'])->assertOk();
});
