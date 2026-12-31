<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\HostedSite;
use App\Services\Hosting\Hosting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Websites people brought themselves: newest first, reported ones on top. Rezlify can take one offline. */
class HostedSiteController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $q = strtolower(trim((string) $request->query('q')));

        $page = HostedSite::query()
            ->with(['user', 'reports' => fn ($r) => $r->whereNull('handled_at')->latest('id')])
            ->withCount(['reports as open_reports' => fn ($r) => $r->whereNull('handled_at')])
            ->when($q !== '', fn ($query) => $query->where('name', 'like', '%'.addcslashes($q, '%_\\').'%'))
            ->orderByDesc('open_reports')
            ->orderByDesc('updated_at')
            ->paginate(20)
            ->withQueryString();

        return response()->json([
            'data' => collect($page->items())->map(fn (HostedSite $site) => $this->row($site))->all(),
            'meta' => ['page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    public function remove(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:300']]);
        $site = HostedSite::query()->findOrFail($id);
        $site->forceFill(['removed_at' => now(), 'removed_reason' => $data['reason']])->save();
        $site->reports()->whereNull('handled_at')->update(['handled_at' => now()]);
        Hosting::sync($site);

        return response()->json(['data' => $this->row($site->load('user', 'reports')->loadCount(['reports as open_reports' => fn ($r) => $r->whereNull('handled_at')]))]);
    }

    public function allow(string $id): JsonResponse
    {
        $site = HostedSite::query()->findOrFail($id);
        $site->forceFill(['removed_at' => null, 'removed_reason' => null])->save();
        Hosting::sync($site);

        return response()->json(['data' => ['id' => $site->id, 'status' => $site->status()]]);
    }

    /** The reports were read and the site is fine. */
    public function dismiss(string $id): JsonResponse
    {
        $site = HostedSite::query()->findOrFail($id);
        $site->reports()->whereNull('handled_at')->update(['handled_at' => now()]);

        return response()->json(['data' => ['id' => $site->id, 'open_reports' => 0]]);
    }

    /** @return array<string, mixed> */
    private function row(HostedSite $site): array
    {
        return $site->present() + [
            'owner' => $site->user ? ['id' => $site->user->id, 'name' => $site->user->name, 'email' => $site->user->email] : null,
            'open_reports' => (int) $site->open_reports,
            'reports' => $site->reports->whereNull('handled_at')->take(10)->map(fn ($r) => [
                'reason' => $r->reason, 'email' => $r->email, 'created_at' => $r->created_at?->toIso8601String(),
            ])->values()->all(),
        ];
    }
}
