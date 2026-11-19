<?php

namespace App\Http\Controllers\Api\Admin;

use App\Enums\ShopStatus;
use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Models\SettingChange;
use App\Models\Shop;
use App\Support\AppSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Business settings (fee, time limits, how ads go live). Only staff whose role includes
 * settings.manage; others get "not found".
 */
class SettingsController extends Controller
{
    /** GET /api/admin/settings */
    public function index(Request $request): JsonResponse
    {
        $this->adminOnly($request);

        return response()->json($this->payload());
    }

    /** PATCH /api/admin/settings { fee_percent?, fee_cap_naira?, … } (only the ones you send change) */
    public function update(Request $request): JsonResponse
    {
        $this->adminOnly($request);

        $data = $request->validate(AppSettings::rules(), [
            'fee_percent.max' => 'The fee can be at most 10%.',
            'fee_percent.decimal' => 'Use at most 2 decimal places, e.g. 1.5.',
        ]);

        DB::transaction(function () use ($data, $request) {
            foreach ($data as $key => $value) {
                $old = AppSettings::get($key);
                if ((string) $old === (string) $value) {
                    continue;
                }
                Setting::set($key, $value);
                if ($key === 'business_subscriptions' && $value === 'on') {
                    self::startPaidBusinessAccounts();
                }
                SettingChange::create([
                    'key' => $key,
                    'old_value' => (string) $old,
                    'new_value' => (string) $value,
                    'user_id' => $request->user()->id,
                ]);
            }
        });

        return response()->json($this->payload());
    }

    /**
     * Paid business accounts were just turned on: every approved business gets the free months
     * from today (or keeps a later end date it already has), so nobody is hidden by surprise.
     */
    private static function startPaidBusinessAccounts(): void
    {
        $until = now()->addMonths((int) AppSettings::get('business_trial_months'));
        Shop::query()
            ->where('status', ShopStatus::Active)
            ->where(fn ($q) => $q->whereNull('subscription_ends_at')->orWhere('subscription_ends_at', '<', $until))
            ->update(['subscription_ends_at' => $until, 'subscription_reminder' => null]);
    }

    private function payload(): array
    {
        $settings = [];
        foreach (AppSettings::definitions() as $key => $def) {
            $settings[] = [
                'key' => $key,
                'group' => $def['group'],
                'label' => $def['label'],
                'hint' => $def['hint'],
                'type' => $def['type'],
                'min' => $def['min'] ?? null,
                'max' => $def['max'] ?? null,
                'options' => isset($def['options'])
                    ? collect($def['options'])->map(fn ($label, $value) => ['value' => $value, 'label' => $label])->values()
                    : null,
                'value' => AppSettings::get($key),
            ];
        }

        $labels = collect(AppSettings::definitions())->map(fn ($d) => $d['label']);
        $changes = SettingChange::with('user:id,name')->latest('id')->limit(20)->get()->map(fn (SettingChange $c) => [
            'label' => $labels[$c->key] ?? $c->key,
            'from' => $c->old_value,
            'to' => $c->new_value,
            'by' => $c->user?->name ?? 'Unknown',
            'at' => $c->created_at->toIso8601String(),
        ]);

        return ['data' => $settings, 'changes' => $changes];
    }

    /** Staff whose role doesn't include settings don't even learn the page exists. */
    private function adminOnly(Request $request): void
    {
        if (! $request->user()?->hasPermission('settings.manage')) {
            abort(404);
        }
    }
}
