<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\ArtisanAward;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Staff: the winners each month and year, and the gifts sent to them.
 *   GET  /api/admin/awards?period=2026-10&level=town|state|nigeria&gift=waiting|sent|skipped
 *   POST /api/admin/awards/{id}/gift   { status: sent|skipped|waiting, note? }
 */
class AwardController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'period' => ['nullable', 'string', 'regex:/^20\d\d(-(0[1-9]|1[0-2]))?$/'],
            'level' => ['nullable', Rule::in(['town', 'state', 'nigeria'])],
            'gift' => ['nullable', Rule::in([ArtisanAward::WAITING, ArtisanAward::SENT, ArtisanAward::SKIPPED])],
        ]);

        $periods = ArtisanAward::query()
            ->select('period', 'period_kind')
            ->selectRaw('COUNT(*) AS winners')
            ->selectRaw("SUM(CASE WHEN gift_status = 'waiting' THEN 1 ELSE 0 END) AS waiting")
            ->groupBy('period', 'period_kind')
            ->orderByDesc('period')
            ->limit(36)
            ->get();

        $period = $data['period'] ?? $periods->first()?->period;

        $awards = $period === null ? collect() : ArtisanAward::query()
            ->with(['shop.user', 'shop.city', 'shop.state', 'giftBy'])
            ->where('period', $period)
            ->when($data['level'] ?? null, fn ($q, $level) => $q->where('level', $level))
            ->when($data['gift'] ?? null, fn ($q, $gift) => $q->where('gift_status', $gift))
            ->get()
            ->sortBy(fn (ArtisanAward $a) => [array_search($a->level, ['nigeria', 'state', 'town'], true), $a->place_name, $a->trade])
            ->values();

        return response()->json([
            'data' => $awards->map(fn (ArtisanAward $a) => $this->present($a)),
            'meta' => [
                'period' => $period,
                'periods' => $periods->map(fn ($p) => [
                    'period' => $p->period,
                    'kind' => $p->period_kind,
                    'label' => (new ArtisanAward(['period' => $p->period, 'period_kind' => $p->period_kind]))->periodLabel(),
                    'winners' => (int) $p->winners,
                    'waiting' => (int) $p->waiting,
                ])->values(),
            ],
        ]);
    }

    public function gift(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in([ArtisanAward::WAITING, ArtisanAward::SENT, ArtisanAward::SKIPPED])],
            'note' => ['nullable', 'string', 'max:500', 'required_if:status,sent'],
        ], ['note.required_if' => 'Say what you sent, e.g. "₦10,000 airtime + certificate".']);

        $award = ArtisanAward::with(['shop.user', 'shop.city', 'shop.state', 'giftBy'])->findOrFail($id);
        $waiting = $data['status'] === ArtisanAward::WAITING;
        $award->forceFill([
            'gift_status' => $data['status'],
            'gift_note' => $waiting ? null : (isset($data['note']) ? trim($data['note']) : null),
            'gift_at' => $waiting ? null : now(),
            'gift_by' => $waiting ? null : $request->user()->id,
        ])->save();

        return response()->json(['data' => $this->present($award->load('giftBy')), 'message' => 'Saved.']);
    }

    private function present(ArtisanAward $a): array
    {
        $shop = $a->shop;

        return [
            'id' => $a->id,
            'title' => $a->title(),
            'trade' => $a->tradeName(),
            'level' => $a->level,
            'place' => $a->place_name,
            'periodLabel' => $a->periodLabel(),
            'stars' => $a->stars,
            'artisan' => [
                'name' => $shop?->name,
                'slug' => $shop?->slug,
                'where' => trim(($shop?->city?->name ?? '').', '.($shop?->state?->name ?? ''), ', '),
                'address' => $shop?->address,
                'owner' => $shop?->user?->name,
                'email' => $shop?->user?->email,
                'phone' => $shop?->user?->phone,
            ],
            'gift' => [
                'status' => $a->gift_status,
                'note' => $a->gift_note,
                'at' => $a->gift_at?->toIso8601String(),
                'by' => $a->giftBy?->name,
            ],
        ];
    }
}
