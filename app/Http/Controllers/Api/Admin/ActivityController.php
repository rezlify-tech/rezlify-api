<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\StaffActivity;
use App\Models\User;
use App\Support\StaffActions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * GET /api/admin/activity?staff={userId}&area=&from=YYYY-MM-DD&to=YYYY-MM-DD&page=
 * What staff did in the admin, newest first (needs staff.manage).
 */
class ActivityController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $data = $request->validate([
            'staff' => ['nullable', 'string', 'size:26'],
            'area' => ['nullable', Rule::in(array_merge(array_keys(StaffActions::AREAS), ['other']))],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $page = StaffActivity::query()
            ->with('user:id,name,avatar_url,avatar_path,staff_role_id', 'user.staffRole:id,name')
            ->when($data['staff'] ?? null, fn ($q, $id) => $q->where('user_id', $id))
            ->when($data['area'] ?? null, fn ($q, $area) => $q->where('area', $area))
            ->when($data['from'] ?? null, fn ($q, $d) => $q->where('created_at', '>=', \Carbon\Carbon::createFromFormat('Y-m-d', $d, 'Africa/Lagos')->startOfDay()->utc()))
            ->when($data['to'] ?? null, fn ($q, $d) => $q->where('created_at', '<=', \Carbon\Carbon::createFromFormat('Y-m-d', $d, 'Africa/Lagos')->endOfDay()->utc()))
            ->latest('id')
            ->paginate(50);

        return response()->json([
            'data' => collect($page->items())->map(fn (StaffActivity $a) => [
                'id' => $a->id,
                'action' => $a->action,
                'area' => $a->area,
                'areaLabel' => StaffActions::AREAS[$a->area] ?? 'Other',
                'subject' => $a->subject_type ? ['type' => $a->subject_type, 'id' => $a->subject_id] : null,
                'summary' => $a->summary,
                'ip' => $a->ip,
                'at' => $a->created_at?->toIso8601String(),
                'staff' => $a->user ? [
                    'id' => $a->user->id,
                    'name' => $a->user->name,
                    'avatarUrl' => $a->user->avatar_url,
                    'role' => $a->user->staffRole?->name,
                ] : null,
            ])->values(),
            'meta' => [
                'page' => $page->currentPage(),
                'lastPage' => $page->lastPage(),
                'total' => $page->total(),
                // Everyone who has done something, for the filter (including people no longer staff).
                'people' => User::query()
                    ->whereIn('id', StaffActivity::query()->select('user_id')->whereNotNull('user_id')->distinct())
                    ->orderBy('name')
                    ->get(['id', 'name'])
                    ->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name])
                    ->values(),
                'areas' => collect(StaffActions::AREAS)->map(fn ($label, $id) => ['id' => $id, 'label' => $label])->values(),
            ],
        ]);
    }
}
