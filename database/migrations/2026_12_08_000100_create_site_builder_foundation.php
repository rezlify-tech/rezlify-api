<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The website builder, rebuilt. A site is made of pages, a page is made of sections.
 *
 * What a section SAYS (content) is kept apart from how it LOOKS (variant) and how it BEHAVES (settings:
 * marquee, scrolling rails, animations on or off), so the owner can swap a hero style, hide a section
 * or switch off moving parts without losing any text or photos.
 *
 * This replaces the first builder's tables (one JSON blob per site). Nothing from the old builder is kept.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('site_leads');
        Schema::dropIfExists('site_payments');
        Schema::dropIfExists('sites');

        Schema::create('sites', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignId('shop_id')->unique()->constrained()->cascadeOnDelete();

            // Which design it started from (e.g. "grace", "plate") and light or dark.
            $table->string('template_key', 40);
            $table->string('mode', 5)->default('dark');
            // Owner's colour choices (accent, button, background, text), over the template's own.
            $table->json('colors')->nullable();

            $table->string('title', 80);
            $table->string('tagline', 160)->nullable();
            $table->string('logo_path')->nullable();
            // Phone, WhatsApp, email, address, opening hours: shown wherever a section asks for contact details.
            $table->json('contact')->nullable();

            // Address (name.rezlify.com) and their own domain.
            $table->string('name', 30)->nullable()->unique();
            $table->string('custom_domain', 120)->nullable()->unique();
            $table->timestamp('domain_verified_at')->nullable();

            // What the public sees: a snapshot taken when the owner publishes. Editing never touches it.
            $table->json('published')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->date('paid_until')->nullable()->index();

            $table->timestamp('suspended_at')->nullable();
            $table->string('suspended_reason', 300)->nullable();
            $table->timestamps();
        });

        Schema::create('site_pages', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('site_id')->constrained()->cascadeOnDelete();
            // home, about, services, gallery, contact… (the template decides which exist).
            $table->string('key', 30);
            $table->string('slug', 60);
            $table->string('title', 80);
            $table->unsignedSmallInteger('position')->default(0);
            $table->boolean('is_visible')->default(true);
            $table->boolean('show_in_menu')->default(true);
            $table->string('seo_title', 70)->nullable();
            $table->string('seo_description', 160)->nullable();
            $table->timestamps();

            $table->unique(['site_id', 'slug']);
            $table->unique(['site_id', 'key']);
        });

        Schema::create('site_sections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('site_page_id')->constrained('site_pages')->cascadeOnDelete();
            // hero, services, gallery, reviews, faq, contact, give, events…
            $table->string('type', 30);
            // The look: which hero / services style is used. Swapping it keeps the content.
            $table->string('variant', 30);
            $table->unsignedSmallInteger('position')->default(0);
            $table->boolean('is_visible')->default(true);
            // The words, photos, links and items.
            $table->json('content');
            // Moving parts and small options: {"marquee": false, "animations": true, "rail": "scroll"}.
            $table->json('settings')->nullable();
            $table->timestamps();

            $table->index(['site_page_id', 'position']);
        });

        Schema::create('site_social_links', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('site_id')->constrained()->cascadeOnDelete();
            // facebook, instagram, x, tiktok, youtube, linkedin, whatsapp, telegram, website
            $table->string('platform', 20);
            $table->string('url', 300);
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();

            $table->unique(['site_id', 'platform']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_social_links');
        Schema::dropIfExists('site_sections');
        Schema::dropIfExists('site_pages');
        Schema::dropIfExists('sites');
    }
};
