<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Site;
use App\Services\Ai\AiUnavailable;
use App\Services\Ai\SiteArchitect;
use App\Services\Ai\SiteBuilderPlan;
use App\Support\OwnerSite;
use App\Support\SiteSectionTypes;
use App\Support\SiteStarter;
use App\Support\SiteTemplates;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Throwable;

/**
 * POST /api/me/site/ai-build { description, title?, designs }
 * Creates a NEW draft website from a description. No existing website is changed and nothing is published.
 * "designs" is what the builder can do for each design (kinds of section, looks, starting words), sent by the
 * website so that it is never out of date. The words are written afterwards by /me/site/ai-fill.
 */
class SiteBuildAiController extends Controller
{
    public function build(Request $request, SiteArchitect $architect, SiteBuilderPlan $plan): JsonResponse
    {
        if (! SiteArchitect::available()) {
            abort(503, "Building with AI isn't available right now. You can pick a design yourself.");
        }
        abort_if(OwnerSite::sites($request)->count() >= SiteSectionTypes::MAX_SITES, 422, 'You can have up to '.SiteSectionTypes::MAX_SITES.' websites. Delete one to make another.');

        $data = $request->validate(
            [
                'description' => ['required', 'string', 'min:20', 'max:800'],
                'title' => ['nullable', 'string', 'max:80'],
                'designs' => ['required', 'array', 'max:60'],
            ],
            ['description.required' => 'Describe the website you want.', 'description.min' => 'Tell us a little more about the website you want.'],
        );

        $key = 'site-build:'.$request->user()->id;
        $limit = (int) config('rezlify.ai.site_builds_per_day', 3);
        if (RateLimiter::tooManyAttempts($key, $limit)) {
            abort(429, "You've built {$limit} websites with AI today. Please try again tomorrow, or pick a design yourself.");
        }
        try {
            $brief = $architect->brief($data['description']);
        } catch (Throwable $e) {
            $this->say($e);
        }

        $template = (string) ($brief['template_key'] ?? '');
        if (! in_array($template, SiteTemplates::keys(), true)) {
            abort(503, "We couldn't choose a design. Add a few more words about what you do and try again.");
        }
        // Only a build that got this far counts against the day.
        RateLimiter::hit($key, 86_400);
        $design = $this->design((array) ($data['designs'][$template] ?? []));
        $title = Str::squish((string) (($data['title'] ?? '') ?: ($brief['title'] ?? ''))) ?: 'My website';

        $site = DB::transaction(function () use ($request, $brief, $template, $title) {
            $site = new Site(['template_key' => $template, 'mode' => in_array($brief['mode'] ?? null, ['light', 'dark'], true) ? $brief['mode'] : 'light', 'title' => Str::limit($title, 80, '')]);
            $site->user_id = $request->user()->id;
            $site->shop_id = OwnerSite::shop($request)?->id;
            $site->save();
            $site->pages()->create(['key' => 'home', 'slug' => '', 'title' => 'Home', 'position' => 0]);
            SiteStarter::seed($site);

            return $site->fresh();
        });

        $plan->brand($site, $brief, $data['description']);

        // The website exists from here on. If arranging fails, the owner still has the chosen design.
        try {
            [$outline, $choices, $refs] = $plan->describe($site, $design);
            $layout = $architect->layout($data['description'], $outline, $choices);
            DB::transaction(fn () => $plan->arrange($site, $layout, $refs, $design));
        } catch (Throwable $e) {
            report($e);
        }

        if (($brief['business_kind'] ?? '') === 'company') {
            $plan->clearSamplePrices($site->fresh());
        }

        $photos = $plan->photos($site->fresh(), (string) ($brief['photo_search'] ?? ''));
        $site->touch();

        $notes = [];
        if ($photos > 0) {
            $notes[] = 'The photos at the top are stock photos: replace them with yours.';
        }
        if ($site->sections()->where('site_sections.is_visible', false)->exists()) {
            $notes[] = 'Reviews and events stay hidden until you add real ones.';
        }

        return response()->json([
            'data' => $site->fresh()->present(),
            'design' => SiteTemplates::name($template),
            'notes' => $notes,
            'remaining' => RateLimiter::remaining($key, $limit),
        ], 201);
    }

    /** Only known kinds of section, well-formed look names, and small starting words. */
    private function design(array $raw): array
    {
        $types = array_values(array_intersect(array_filter((array) ($raw['types'] ?? []), 'is_string'), SiteSectionTypes::TYPES));
        $variants = [];
        $new = [];
        foreach ($types as $type) {
            $looks = array_values(array_filter((array) ($raw['variants'][$type] ?? []), fn ($v) => is_string($v) && preg_match('/^[a-z0-9-]{1,30}$/', $v)));
            if ($looks !== []) {
                $variants[$type] = array_slice($looks, 0, 20);
            }
            $content = $raw['new'][$type] ?? null;
            if (is_array($content) && strlen((string) json_encode($content)) <= 6000) {
                $new[$type] = $content;
            }
        }

        return ['types' => $types, 'variants' => $variants, 'new' => $new];
    }

    private function say(Throwable $e): never
    {
        if (! $e instanceof AiUnavailable) {
            report($e);
        }
        abort(503, "We couldn't build your website right now. Please try again in a moment.");
    }
}
