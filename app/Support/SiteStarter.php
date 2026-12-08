<?php

namespace App\Support;

use App\Models\Site;

/**
 * What a new website starts with: the pages and sections of the design the owner picked, filled with
 * friendly words in [brackets] for them to replace. A design we don't have starter content for yet
 * starts with just a home page.
 *
 * Words (content) are kept apart from the look (variant) and the moving parts (settings), so the owner
 * can swap a style or switch a part off without losing anything they typed.
 */
class SiteStarter
{
    /** Template keys that have starter content. */
    public static function has(string $templateKey): bool
    {
        return method_exists(self::class, 'for'.ucfirst($templateKey)) && $templateKey !== 'blank';
    }

    /** Fills a site's pages. The site must already have its home page. */
    public static function seed(Site $site): void
    {
        $pages = self::has($site->template_key) ? self::{'for'.ucfirst($site->template_key)}() : [];
        $home = $site->pages()->where('key', 'home')->first();

        foreach ($pages as $position => $page) {
            $row = $page['key'] === 'home'
                ? $home
                : $site->pages()->create([
                    'key' => $page['key'],
                    'slug' => $page['slug'],
                    'title' => $page['title'],
                    'position' => $position,
                    'show_in_menu' => $page['menu'] ?? true,
                ]);

            foreach ($page['sections'] as $order => [$type, $variant, $content, $settings]) {
                $row->sections()->create([
                    'type' => $type,
                    'variant' => $variant,
                    'position' => $order,
                    'content' => $content,
                    'settings' => $settings,
                ]);
            }
        }
    }

    /** Anchor: a bold, modern church website. Seven pages. */
    private static function forAnchor(): array
    {
        $moving = ['marquee' => true, 'animations' => true];

        $hero = ['hero', 'photo-pill', [
            'eyebrow' => '[Church name] · [City]',
            'badge' => 'Sundays [8:00 AM · 10:30 AM]',
            'headlineStart' => 'Welcome',
            'headlineEnd' => 'home.',
            'intro' => '[A short, warm welcome, e.g. A church for every family. Come as you are and find your place.]',
            'primaryLabel' => 'Plan your visit',
            'secondaryLabel' => 'Watch online',
        ], $moving];

        $statement = ['about', 'statement', [
            'before' => 'We are a church for ',
            'highlight' => '[every kind of family]',
            'after' => '. [Add one or two sentences on your vision, e.g. We exist to know God, grow together and serve our city.]',
        ], ['animations' => true]];

        $times = ['services', 'times', ['items' => [
            ['label' => 'Sunday', 'value' => '8:00 · 10:30 AM'],
            ['label' => 'Wednesday', 'value' => '5:30 PM'],
            ['label' => 'Friday', 'value' => '6:00 AM'],
            ['label' => 'Saturday', 'value' => 'Youth · 4 PM'],
        ]], ['animations' => true]];

        $groups = ['ministries', 'tabs', [
            'title' => 'Find your people',
            'intro' => 'Pick a group to learn more.',
            'joinLabel' => 'Join this group',
            'items' => [
                ['name' => 'Kids', 'text' => '[Two lines on who this group is for, when it meets and how to join.]'],
                ['name' => 'Youth', 'text' => '[Two lines on who this group is for, when it meets and how to join.]'],
                ['name' => 'Young adults', 'text' => '[Two lines on who this group is for, when it meets and how to join.]'],
                ['name' => 'Women', 'text' => '[Two lines on who this group is for, when it meets and how to join.]'],
                ['name' => 'Men', 'text' => '[Two lines on who this group is for, when it meets and how to join.]'],
            ],
        ], ['animations' => true]];

        $messages = ['sermons', 'player', [
            'title' => 'Latest message',
            'intro' => 'Listen, watch or download.',
            'items' => array_map(fn ($n) => ['title' => '[Message title]', 'speaker' => '[Pastor name]', 'length' => '[42] min', 'date' => '[Date]'], range(1, 4)),
        ], ['animations' => true]];

        $events = ['events', 'cards', [
            'title' => 'What’s on',
            'intro' => 'See what is coming up.',
            'items' => array_map(fn ($n) => ['day' => '[12]', 'month' => '[DEC]', 'name' => '[Event name]', 'time' => '[6:00 PM]', 'place' => '[Main auditorium]'], range(1, 3)),
        ], ['animations' => true, 'rail' => true]];

        $steps = ['steps', 'cards', [
            'title' => 'Your next step',
            'items' => [
                ['title' => 'Visit', 'text' => 'Join us on a Sunday. We will save you a seat.'],
                ['title' => 'Connect', 'text' => 'Meet people in a small group near you.'],
                ['title' => 'Serve', 'text' => 'Use your gifts to help our church and city.'],
            ],
        ], ['animations' => true]];

        $quote = ['about', 'quote', [
            'quote' => '[A short personal note from your pastor, welcoming visitors and sharing the heart of your church.]',
            'name' => '[Pastor’s name]',
            'role' => 'Senior Pastor',
        ], ['animations' => true]];

        $give = ['give', 'band', [
            'title' => 'Give.',
            'text' => 'Your gift keeps the doors open and helps people in need.',
            'primaryLabel' => 'Give once',
            'secondaryLabel' => 'Give monthly',
        ], ['animations' => true]];

        $gallery = ['gallery', 'grid', ['title' => 'Follow along', 'intro' => '[@yourchurch]'], ['animations' => true]];

        $faq = ['faq', 'list', [
            'title' => 'First time?',
            'items' => [
                ['q' => 'What should I expect?', 'a' => '[Your answer, e.g. Friendly people, great music and a message that is easy to follow. About 90 minutes.]'],
                ['q' => 'What about my kids?', 'a' => '[Your answer, e.g. Safe, fun kids church for ages 0 to 12 during both services.]'],
                ['q' => 'Do I need to dress up?', 'a' => '[Your answer, e.g. No. Wear whatever is comfortable.]'],
            ],
        ], ['animations' => true]];

        $visit = ['contact', 'visit', [
            'title' => 'Come visit.',
            'buttonLabel' => 'Tell us you are coming',
            'note' => 'No account needed.',
        ], ['animations' => true]];

        return [
            ['key' => 'home', 'slug' => '', 'title' => 'Home', 'sections' => [$hero, $statement, $times, $groups, $messages, $events, $steps, $quote, $give, $gallery, $faq, $visit]],
            ['key' => 'about', 'slug' => 'about', 'title' => 'About', 'sections' => [$statement, $quote, $steps, $gallery]],
            ['key' => 'messages', 'slug' => 'messages', 'title' => 'Messages', 'sections' => [$messages]],
            ['key' => 'groups', 'slug' => 'groups', 'title' => 'Groups', 'sections' => [$groups, $steps]],
            ['key' => 'events', 'slug' => 'events', 'title' => 'Events', 'sections' => [$events, $times]],
            ['key' => 'give', 'slug' => 'give', 'title' => 'Give', 'sections' => [$give, $faq]],
            ['key' => 'visit', 'slug' => 'visit', 'title' => 'Visit', 'sections' => [$times, $visit, $faq]],
        ];
    }
}
