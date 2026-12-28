<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Site;
use App\Services\Ai\AiUnavailable;
use App\Services\Ai\OrbitPlan;
use App\Services\Ai\SiteArchitect;
use App\Services\Ai\SiteBuilderPlan;
use App\Services\Ai\SiteFacts;
use App\Services\Ai\SiteFinisher;
use App\Services\Ai\SiteGuide;
use App\Support\OwnerSite;
use App\Support\SiteAddress;
use App\Support\SiteSectionTypes;
use App\Support\SiteStarter;
use App\Support\SiteTemplates;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Throwable;

/**
 * POST /api/me/site/ai-build { description, title?, designs, facts? }
 * Creates a NEW draft website from a description. No existing website is changed and nothing is published.
 * "designs" is what the builder can do for each design (kinds of section, looks, starting words), sent by the
 * website so that it is never out of date. The words are written afterwards by /me/site/ai-fill.
 * "facts" are the owner's answers: whatsapp, address, hours, items [{name, price}], and how many photos they have.
 */
class SiteBuildAiController extends Controller
{
    public function build(Request $request, SiteArchitect $architect, SiteBuilderPlan $plan, SiteFacts $known): JsonResponse
    {
        if (! SiteArchitect::available()) {
            abort(503, "Building with AI isn't available right now. You can pick a design yourself.");
        }
        $most = \App\Support\PublishingAccess::siteLimit($request->user());
        abort_if(OwnerSite::sites($request)->count() >= $most, 422, 'You can have up to '.$most.' websites. Delete one to make another.');

        $data = $request->validate(
            [
                'description' => ['required', 'string', 'min:20', 'max:800'],
                'title' => ['nullable', 'string', 'max:80'],
                'designs' => ['required', 'array', 'max:60'],
            ] + SiteFacts::rules(),
            ['description.required' => 'Describe the website you want.', 'description.min' => 'Tell us a little more about the website you want.'] + SiteFacts::messages(),
        );
        // An older website screen asks no questions; its websites are built as before.
        $facts = $request->exists('facts') ? SiteFacts::clean((array) ($data['facts'] ?? [])) : null;
        $told = $facts ? SiteFacts::describe($data['description'], $facts) : $data['description'];

        $key = 'site-build:'.$request->user()->id;
        $limit = (int) \App\Support\AppSettings::get('ai_site_builds_free');
        \App\Support\AiAllowance::gate($request->user()->id, 'site_build', $key, $limit, "You've built {$limit} websites with AI today. Please try again tomorrow, or pick a design yourself.");
        try {
            $brief = $architect->brief($told);
        } catch (Throwable $e) {
            $this->say($e);
        }

        $template = (string) ($brief['template_key'] ?? '');
        if (! in_array($template, SiteTemplates::keys(), true)) {
            abort(503, "We couldn't choose a design. Add a few more words about what you do and try again.");
        }
        // Only a build that got this far counts against the day.
        \App\Support\AiAllowance::count($request->user()->id, 'site_build', $key, $limit);
        // An older website screen may not know Orbit yet.
        if ($template === OrbitPlan::KEY && empty($data['designs'][$template]['types'])) {
            $template = 'studio';
        }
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
        if ($facts) {
            $known->contact($site, $facts);
        }
        SiteAddress::give($site); // From the first name of the business; the owner can change it.
        $before = $site->sections()->pluck('site_sections.id')->all();

        // The website exists from here on. If arranging fails, the owner still has the chosen design.
        $kind = SiteGuide::kind($brief);
        $planned = [];
        try {
            [$outline, $choices, $refs] = $plan->describe($site, $design, $kind, $data['description']);
            $pages = $plan->pagesAsked($data['description']);
            $want = $pages ?: SiteGuide::PAGES;
            $orbit = $template === OrbitPlan::KEY;
            // Someone who asked for one page is not handed all of the design's.
            $keep = ! $orbit && $pages !== 1;
            $layout = $architect->layout($told, $outline, $choices, $pages, $orbit ? OrbitPlan::ADVICE : ($keep ? SiteBuilderPlan::KEEP_ADVICE : ''));
            if ($keep) {
                $layout = $plan->keepDesign($layout, $site, $refs);
            }
            $layout = $orbit ? OrbitPlan::keepDesign(OrbitPlan::pad($layout, $want), $site, $refs) : $plan->pad($layout, $design, $want, $kind);
            $planned = DB::transaction(fn () => $plan->arrange($site, $layout, $refs, $design));
            $plan->orderMenu($site);
        } catch (Throwable $e) {
            report($e);
        }

        if ($template === OrbitPlan::KEY) {
            try {
                DB::transaction(fn () => OrbitPlan::tune($site->fresh(), $before));
            } catch (Throwable $e) {
                report($e);
            }
        }

        if (($brief['business_kind'] ?? '') === 'company') {
            $plan->clearSamplePrices($site->fresh());
        }

        // Their hours and items go up as typed; a menu, price list or timetable they gave nothing for is left off.
        $applied = ['keep' => [], 'products' => []];
        $planned = $planned ?: $site->pages()->where('is_visible', true)->pluck('id')->all();
        if ($facts) {
            try {
                $applied = DB::transaction(fn () => $known->apply($site->fresh(), $facts, $kind, $design, $data['description'], $planned));
            } catch (Throwable $e) {
                report($e);
            }
            Cache::put("site-facts:{$site->id}", ['text' => $told, 'keep' => $applied['keep'], 'planned' => $planned], now()->addHours(2));
        }

        $site->touch();
        // Lets ai-finish write the words and choose the pictures of this new website, and no other.
        Cache::put("site-built:{$site->id}", (string) ($brief['photo_search'] ?? ''), now()->addHours(2));

        $notes = $site->name ? ['Your web address is '.$site->name.'.rezlify.com. You can change it under Business details.'] : [];
        if ($site->sections()->where('type', 'gallery')->exists() && ($facts['photos'] ?? 0) < 2) {
            $notes[] = 'Add photos of your own work to the gallery, then turn it on.';
        }
        if ($site->sections()->where('type', 'logos')->exists()) {
            $notes[] = 'Add your client logos, then turn the logo strip on.';
        }
        if ($site->sections()->where('site_sections.is_visible', false)->where('type', '!=', 'logos')->exists()) {
            $notes[] = 'Parts that need your own details, such as reviews, events or photos, stay hidden until you add them.';
        }

        return response()->json([
            'products' => $applied['products'],
            'data' => $site->fresh()->present(),
            'design' => SiteTemplates::name($template),
            'notes' => $notes,
            'remaining' => RateLimiter::remaining($key, $limit) + \App\Support\AiAllowance::left($request->user()->id, 'site_build'),
        ], 201);
    }

    /**
     * POST /api/me/site/ai-finish { description, step: words|pictures, design, photos?, item_photos? }
     * The second half of a build, on the website just made: all of its words, then its stock pictures.
     */
    public function finish(Request $request, SiteFinisher $finisher, SiteFacts $known): JsonResponse
    {
        $site = OwnerSite::resolve($request);
        $data = $request->validate([
            'description' => ['required', 'string', 'min:20', 'max:800'],
            'step' => ['required', 'in:words,pictures'],
            'design' => ['nullable', 'array'],
            'photos' => ['nullable', 'array', 'max:'.SiteFacts::MAX_PHOTOS],
            'photos.*' => ['string', 'max:500'],
            'item_photos' => ['nullable', 'array', 'max:'.SiteFacts::MAX_ITEMS],
            'item_photos.*.name' => ['required', 'string', 'max:80'],
            'item_photos.*.url' => ['required', 'string', 'max:500'],
        ]);
        abort_unless(Cache::has("site-built:{$site->id}"), 409, 'This website was built a while ago. Edit it in the builder.');

        $facts = (array) Cache::get("site-facts:{$site->id}", []);
        $told = (string) ($facts['text'] ?? $data['description']);

        if ($data['step'] === 'pictures') {
            // Their own photos go up first, so free photos only fill what is left.
            if (! empty($data['photos']) || ! empty($data['item_photos'])) {
                $known->photos($site, $data['photos'] ?? [], $data['item_photos'] ?? [], $facts['planned'] ?? $site->pages()->where('is_visible', true)->pluck('id')->all());
            }
            $result = $finisher->pictures($site, (string) Cache::get("site-built:{$site->id}"), $data['description']);
            if (! $result['more']) {
                Cache::forget("site-built:{$site->id}");
            }

            return response()->json(['data' => $site->fresh()->present(), 'count' => $result['filled'], 'more' => $result['more']]);
        }

        try {
            $result = $finisher->words($site, $told, $this->layoutOf((array) ($data['design'] ?? [])), $facts['keep'] ?? []);
        } catch (Throwable $e) {
            Log::warning('Build with AI: could not write the words. '.Str::limit($e->getMessage(), 300));
            abort(503, "We couldn't write the words just now. Use \"Fill with AI\" in the builder in a few minutes.");
        }

        return response()->json(['data' => $site->fresh()->present(), 'count' => $result['written'], 'more' => $result['more']]);
    }

    /** Where the pictures and rows of each look are, as the builder knows them. Only simple, small values are kept. */
    private function layoutOf(array $raw): array
    {
        $slots = [];
        $rows = [];
        $word = fn ($v) => is_string($v) && preg_match('/^[A-Za-z0-9_-]{1,30}$/', $v) === 1;
        foreach (SiteSectionTypes::TYPES as $type) {
            foreach (array_slice((array) ($raw['slots'][$type] ?? []), 0, 20, true) as $look => $list) {
                foreach (array_slice((array) $list, 0, 3) as $slot) {
                    if (in_array($slot['key'] ?? null, ['photo', 'photos'], true)) {
                        $slots[$type][$look][] = ['key' => $slot['key'], 'many' => ($slot['many'] ?? false) === true];
                    }
                }
            }
            foreach (array_slice((array) ($raw['rows'][$type] ?? []), 0, 20, true) as $look => $spec) {
                $keys = array_values(array_filter(array_slice((array) ($spec['keys'] ?? []), 0, 12), $word));
                $rows[$type][$look] = ['keys' => $keys, 'photo' => ($spec['photo'] ?? false) === true];
            }
        }

        return ['slots' => $slots, 'rows' => $rows];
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
                // Empty boxes arrive as null. A section keeps them as empty words, as the builder expects.
                array_walk_recursive($content, fn (&$value) => $value ??= '');
                $new[$type] = $content;
            }
        }

        $labels = [];
        foreach ($variants as $type => $looks) {
            foreach ($looks as $look) {
                $label = $raw['labels'][$type][$look] ?? null;
                if (is_string($label)) {
                    $labels[$type][$look] = Str::limit(Str::squish($label), 80, '');
                }
            }
        }

        return ['types' => $types, 'variants' => $variants, 'new' => $new, 'labels' => $labels];
    }

    private function say(Throwable $e): never
    {
        if (! $e instanceof AiUnavailable) {
            report($e);
        }
        abort(503, "We couldn't build your website right now. Please try again in a moment.");
    }
}
