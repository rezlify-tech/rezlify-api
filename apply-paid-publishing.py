#!/usr/bin/env python3
"""Wires paid publishing into the existing API: the publish gate, per-account website limits, the payment routes and webhook,
the offline page for a website that ran out, and the hourly job. Safe to run twice. Run from the API folder."""
import pathlib, sys

def load(p): return pathlib.Path(p).read_text()
def save(p, s): pathlib.Path(p).write_text(s)

def sub(path, old, new, marker, count=1):
    s = load(path)
    if marker in s:
        print(f"ok   {path} ({marker[:40]!r} already there)")
        return
    if s.count(old) != count:
        sys.exit(f"STOP {path}: expected {count} match(es) for {old[:80]!r}, found {s.count(old)}")
    save(path, s.replace(old, new)); print(f"edit {path}")

def after_line(path, needle, add, marker):
    s = load(path)
    if marker in s:
        print(f"ok   {path} ({marker[:40]!r} already there)")
        return
    lines = s.split("\n")
    hits = [i for i, l in enumerate(lines) if needle in l]
    if len(hits) != 1:
        sys.exit(f"STOP {path}: expected one line containing {needle[:70]!r}, found {len(hits)}")
    lines.insert(hits[0] + 1, add)
    save(path, "\n".join(lines)); print(f"edit {path}")

C = "app/Http/Controllers/Api/SiteBuilderController.php"
sub(C, "            'limit' => SiteSectionTypes::MAX_SITES,\n            'can_create' => $sites->count() < SiteSectionTypes::MAX_SITES,",
       "            'limit' => \\App\\Support\\PublishingAccess::siteLimit($request->user()),\n            'can_create' => $sites->count() < \\App\\Support\\PublishingAccess::siteLimit($request->user()),",
       "PublishingAccess::siteLimit($request->user()),\n            'can_create'")
sub(C, "        abort_if(OwnerSite::sites($request)->count() >= SiteSectionTypes::MAX_SITES, 422, 'You can have up to '.SiteSectionTypes::MAX_SITES.' websites. Delete one to make another.');",
       "        $siteLimit = \\App\\Support\\PublishingAccess::siteLimit($request->user());\n        abort_if(OwnerSite::sites($request)->count() >= $siteLimit, 422, 'You can have up to '.$siteLimit.' websites. Delete one to make another.');",
       "$siteLimit = \\App\\Support\\PublishingAccess::siteLimit")
sub(C, "        abort_if($site->suspended_at, 403, 'Your website is switched off. Contact us to find out why.');\n",
       "        // A website that ran out of time is switched off too, but paying brings it back, so it is not a dead end here.\n        abort_if($site->suspended_at && $site->suspended_reason !== 'expired', 403, 'Your website is switched off. Contact us to find out why.');\n",
       "$site->suspended_reason !== 'expired'")
sub(C, "        $site->publish();\n\n        return response()->json(['data' => $site->fresh()->present(), 'message' => 'Your website is live.']);",
       "        if (! \\App\\Support\\PublishingAccess::covered($site, $request->user()) || \\App\\Support\\PublishingAccess::isExpired($site)) {\n            return response()->json([\n                'message' => 'Pay ₦'.number_format(\\App\\Support\\PublishingAccess::PRICE).' to put your website live for '.\\App\\Support\\PublishingAccess::MONTHS.' months.',\n                'payment_required' => true,\n                'price' => \\App\\Support\\PublishingAccess::PRICE,\n                'months' => \\App\\Support\\PublishingAccess::MONTHS,\n            ], 402);\n        }\n\n        $site->publish();\n\n        return response()->json(['data' => $site->fresh()->present(), 'message' => 'Your website is live.']);",
       "'payment_required' => true")

R = "routes/api.php"
after_line(R, "Route::post('/me/site/gallery-packs/{reference}/check'",
 "    Route::get('/me/site/publishing', [\\App\\Http\\Controllers\\Api\\SitePublishingController::class, 'index']);\n"
 "    Route::post('/me/site/publish-payments', [\\App\\Http\\Controllers\\Api\\SitePublishingController::class, 'pay'])->middleware('throttle:20,60,post-me-site-publish-payments');\n"
 "    Route::post('/me/site/publish-payments/{reference}/check', [\\App\\Http\\Controllers\\Api\\SitePublishingController::class, 'check'])->where('reference', 'PB-[A-Z0-9]{12}')->middleware('throttle:60,60,post-me-site-publish-payment-check');",
 "SitePublishingController::class, 'index'")

K = "routes/console.php"
after_line(K, "Schedule::command('gallerypacks:remind')",
 "// Websites: switch off the ones whose paid time ran out, and remind owners before and after.\nSchedule::command('sitepublishing:run')->hourly()->withoutOverlapping();",
 "sitepublishing:run")

W = "app/Http/Controllers/Api/SitePaymentController.php"
sub(W, "SiteOrderPayments $payments, GalleryPackPayments $packs): JsonResponse", "SiteOrderPayments $payments, GalleryPackPayments $packs, \\App\\Services\\Payments\\SitePublishPayments $publishing): JsonResponse", "SitePublishPayments $publishing")
sub(W, "            if ($purchase) {\n                $packs->sync($purchase);\n            }\n",
       "            if ($purchase) {\n                $packs->sync($purchase);\n            }\n\n            // Putting a website live.\n            $publish = $reference !== '' ? \\App\\Models\\SitePublishPayment::query()->where('reference', $reference)->first() : null;\n            if ($publish) {\n                $publishing->sync($publish);\n            }\n",
       "$publishing->sync($publish)")

P = "app/Http/Controllers/Api/PublicSiteController.php"
sub(P, "    public function show(string $name): JsonResponse\n    {\n",
       "    public function show(string $name): JsonResponse\n    {\n        // A website whose paid time ran out says so (410), so the page can say \"paused\" instead of \"not found\".\n        $paused = Site::query()->where('name', $name)->whereNotNull('published')->whereNotNull('suspended_at')->where('suspended_reason', 'expired')->first();\n        if ($paused) {\n            return response()->json(['paused' => true, 'name' => $paused->name, 'title' => $paused->title], 410)->header('Cache-Control', 'public, max-age=60');\n        }\n\n",
       "'paused' => true")

S = "app/Support/AppSettings.php"
sub(S, "            'business_subscriptions' => [\n",
       "            'paid_publishing' => [\n                'group' => 'Websites',\n                'label' => 'Websites are paid to publish',\n                'hint' => 'Off: websites publish for free and never expire. On: a website goes live for 6 months for 9,800 naira, then renews. Accounts marked as free (the team) never pay. Turn this on only when the payment page is live on the website.',\n                'type' => 'choice',\n                'options' => [\n                    'off' => 'Off (free for now)',\n                    'on' => 'On (9,800 naira for 6 months)',\n                ],\n                'default' => 'off',\n            ],\n            'business_subscriptions' => [\n",
       "'paid_publishing' => [")

# The older test makes five websites on an ordinary account; ordinary accounts can now have 100, so that test is for a free (team) account.
T = "tests/Feature/AccountWebsitesTest.php"
sub(T, "    $user = User::factory()->create();\n    Sanctum::actingAs($user);\n\n    $this->getJson('/api/me/sites')->assertOk()->assertJsonPath('data.sites', [])",
       "    $user = User::factory()->create();\n    $user->forceFill(['publishing_free' => true])->save();\n    Sanctum::actingAs($user);\n\n    $this->getJson('/api/me/sites')->assertOk()->assertJsonPath('data.sites', [])",
       "forceFill(['publishing_free' => true])")
