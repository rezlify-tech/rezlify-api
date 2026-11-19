<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\ModerationLog;
use App\Models\StaffRole;
use App\Models\User;
use App\Services\Moderation\UserModeration;
use App\Support\StaffPermissions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Staff and their roles (needs staff.manage).
 *   GET    /api/admin/staff                      staff, roles, and every permission
 *   POST   /api/admin/staff     { email, role_id }   make an existing account staff
 *   PATCH  /api/admin/staff/{userId} { role_id }    change their role
 *   DELETE /api/admin/staff/{userId}                no longer staff
 *   POST   /api/admin/roles     { name, description?, permissions[] }
 *   PATCH  /api/admin/roles/{id} { name?, description?, permissions? }
 *   DELETE /api/admin/roles/{id}                  only if nobody has it
 * Super admin is fixed (all permissions); only a Super admin makes or changes Super admins.
 */
class StaffController extends Controller
{
    public function __construct(private UserModeration $moderation) {}

    public function index(): JsonResponse
    {
        return response()->json($this->payload());
    }

    public function add(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
            'role_id' => ['required', 'integer', Rule::exists('staff_roles', 'id')],
        ]);
        $user = User::where('email', Str::lower(trim($data['email'])))->first();
        abort_unless($user, 422, 'No account with that email. Ask them to sign up on Rezlify first.');
        abort_if($user->isStaff(), 422, "{$user->name} is already staff. Change their role instead.");

        $this->moderation->setStaffRole($user, $request->user(), StaffRole::findOrFail($data['role_id']));

        return response()->json($this->payload() + ['message' => "{$user->name} is now staff."]);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['role_id' => ['required', 'integer', Rule::exists('staff_roles', 'id')]]);
        $user = User::findOrFail($id);
        abort_unless($user->isStaff(), 422, 'They are not staff. Add them first.');

        $this->moderation->setStaffRole($user, $request->user(), StaffRole::findOrFail($data['role_id']));

        return response()->json($this->payload() + ['message' => 'Role changed.']);
    }

    public function remove(Request $request, string $id): JsonResponse
    {
        $user = User::findOrFail($id);
        abort_unless($user->isStaff(), 422, 'They are not staff.');

        $this->moderation->setStaffRole($user, $request->user(), null);

        return response()->json($this->payload() + ['message' => "{$user->name} is no longer staff."]);
    }

    public function createRole(Request $request): JsonResponse
    {
        $data = $this->validateRole($request, null);
        $role = StaffRole::create([
            'slug' => $this->uniqueSlug($data['name']),
            'name' => trim($data['name']),
            'description' => $data['description'] ?? null,
            'permissions' => array_values(array_unique($data['permissions'])),
        ]);
        ModerationLog::record($request->user(), 'staff_role', (string) $role->id, 'role_created', $role->name);

        return response()->json($this->payload() + ['message' => "Role \"{$role->name}\" created."], 201);
    }

    public function updateRole(Request $request, int $id): JsonResponse
    {
        $role = StaffRole::findOrFail($id);
        abort_if($role->is_system, 422, 'Super admin always has every permission and can\'t be changed.');
        $data = $this->validateRole($request, $role);

        $role->fill(array_filter([
            'name' => isset($data['name']) ? trim($data['name']) : null,
            'description' => array_key_exists('description', $data) ? ($data['description'] ?? '') : null,
            'permissions' => isset($data['permissions']) ? array_values(array_unique($data['permissions'])) : null,
        ], fn ($v) => $v !== null))->save();
        ModerationLog::record($request->user(), 'staff_role', (string) $role->id, 'role_changed', $role->name);

        return response()->json($this->payload() + ['message' => 'Role saved.']);
    }

    public function deleteRole(Request $request, int $id): JsonResponse
    {
        $role = StaffRole::withCount('users')->findOrFail($id);
        abort_if($role->is_system, 422, 'Super admin can\'t be deleted.');
        abort_if($role->users_count > 0, 422, "{$role->users_count} staff still have this role. Give them another role first.");

        $role->delete();
        ModerationLog::record($request->user(), 'staff_role', (string) $id, 'role_deleted', $role->name);

        return response()->json($this->payload() + ['message' => 'Role deleted.']);
    }

    /* -------------------------------- helpers -------------------------------- */

    private function validateRole(Request $request, ?StaffRole $role): array
    {
        $creating = $role === null;

        return $request->validate([
            'name' => [$creating ? 'required' : 'sometimes', 'string', 'min:2', 'max:60',
                Rule::unique('staff_roles', 'name')->ignore($role?->id)],
            'description' => ['nullable', 'string', 'max:255'],
            'permissions' => [$creating ? 'required' : 'sometimes', 'array', 'min:1'],
            'permissions.*' => ['string', Rule::in(StaffPermissions::keys())],
        ], [
            'name.unique' => 'There is already a role with that name.',
            'permissions.required' => 'Pick at least one thing this role can do.',
            'permissions.min' => 'Pick at least one thing this role can do.',
        ]);
    }

    private function uniqueSlug(string $name): string
    {
        $base = Str::slug($name) ?: 'role';
        $slug = $base;
        for ($i = 2; StaffRole::where('slug', $slug)->exists(); $i++) {
            $slug = "{$base}-{$i}";
        }

        return $slug;
    }

    private function payload(): array
    {
        $roles = StaffRole::withCount('users')->orderByDesc('is_system')->orderBy('name')->get();
        $staff = User::query()->with('staffRole')->whereNotNull('staff_role_id')->orderBy('name')->get();

        return [
            'staff' => $staff->map(fn (User $u) => [
                'id' => $u->id,
                'name' => $u->name,
                'email' => $u->email,
                'avatarUrl' => $u->avatar_url,
                'status' => $u->status->value,
                'role' => ['id' => $u->staffRole->id, 'name' => $u->staffRole->name, 'isSuperAdmin' => $u->staffRole->isSuperAdmin()],
                'lastSeenAt' => $u->last_seen_at?->toIso8601String(),
            ])->values(),
            'roles' => $roles->map(fn (StaffRole $r) => [
                'id' => $r->id,
                'slug' => $r->slug,
                'name' => $r->name,
                'description' => $r->description,
                'isSystem' => $r->is_system,
                'permissions' => $r->granted(),
                'staffCount' => (int) $r->users_count,
            ])->values(),
            'permissions' => StaffPermissions::catalog(),
        ];
    }
}
