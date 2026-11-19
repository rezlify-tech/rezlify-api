<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Staff roles: named sets of permissions (see App\Support\StaffPermissions). Every staff member
 * has one. "Super admin" can do everything and can't be edited; the others are starting points
 * that can be changed, and more can be added.
 *
 * Existing staff keep what they could do: admins become Super admins, moderators become
 * Moderators (everything except settings, staff and confirming payments, as before).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('staff_roles', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 40)->unique();
            $table->string('name', 60);
            $table->string('description', 255)->nullable();
            $table->json('permissions');
            $table->boolean('is_system')->default(false);   // Super admin: all permissions, can't be edited or deleted
            $table->timestamps();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('staff_role_id')->nullable()->after('role')->constrained('staff_roles')->nullOnDelete();
        });

        $now = now();
        $roles = [
            ['super-admin', 'Super admin', 'Can do everything, including staff and settings.', ['*'], true],
            ['moderator', 'Moderator', 'Day-to-day running of the site: everything except settings, staff and confirming payments.', [
                'ads.review', 'reports.handle', 'towns.manage', 'users.view', 'users.suspend', 'businesses.review',
                'verifications.review', 'orders.disputes', 'bookings.disputes', 'awards.gifts',
            ], false],
            ['content-moderator', 'Content moderator', 'Ads, reports and towns.', ['ads.review', 'reports.handle', 'towns.manage', 'users.view'], false],
            ['verification-officer', 'Verification officer', 'Businesses and getting-paid checks.', ['businesses.review', 'verifications.review', 'users.view'], false],
            ['support', 'Customer support', 'Helps people: users, reports and disputes.', ['users.view', 'users.suspend', 'reports.handle', 'orders.disputes', 'bookings.disputes'], false],
            ['finance', 'Finance', 'Money: disputes, confirming payments and gifts.', ['users.view', 'orders.disputes', 'bookings.disputes', 'money.confirm', 'awards.gifts'], false],
        ];
        foreach ($roles as [$slug, $name, $description, $permissions, $system]) {
            DB::table('staff_roles')->insert([
                'slug' => $slug,
                'name' => $name,
                'description' => $description,
                'permissions' => json_encode($permissions),
                'is_system' => $system,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $super = DB::table('staff_roles')->where('slug', 'super-admin')->value('id');
        $moderator = DB::table('staff_roles')->where('slug', 'moderator')->value('id');
        DB::table('users')->where('role', 'admin')->update(['staff_role_id' => $super]);
        DB::table('users')->where('role', 'moderator')->update(['staff_role_id' => $moderator]);
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropConstrainedForeignId('staff_role_id'));
        Schema::dropIfExists('staff_roles');
    }
};
