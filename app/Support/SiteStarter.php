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

    /** The pages and sections a design starts with, as plain data (the home page comes first). */
    public static function pages(string $templateKey): array
    {
        return self::has($templateKey) ? self::{'for'.ucfirst($templateKey)}() : [];
    }

    /** The pages a design shows off in the picker: the ones a visitor would see. Pages that start hidden are left out. */
    public static function designPages(string $templateKey): array
    {
        return array_values(array_filter(self::pages($templateKey), fn (array $page) => $page['visible'] ?? true));
    }

    /** Fills a site's pages. The site must already have its home page. */
    public static function seed(Site $site): void
    {
        $pages = self::pages($site->template_key);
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
                ] + (($page['visible'] ?? true) ? [] : ['is_visible' => false]));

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

        SiteLinks::relink($site);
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

    /**
     * Hearth: a calm, modern church website in light or dark. Seven pages, filled with sample words, messages and events
     * that the owner replaces or deletes.
     */
    private static function forHearth(): array
    {
        $anim = ['animations' => true];

        $hero = ['hero', 'tilted', [
            'headlineStart' => 'Come as you are.',
            'headlineEnd' => 'Stay and belong.',
            'intro' => 'A church family for every season of life. Worship with us, find your people and take your next step.',
            'primaryLabel' => 'Plan your visit',
            'secondaryLabel' => 'Watch a message',
            'announcement' => 'Sundays at 9am and 11am.',
            'announcementLabel' => 'Plan your visit',
        ], $anim];

        $start = ['steps', 'default', [
            'title' => 'Start here',
            'intro' => 'Not sure where to begin? These are good first steps.',
            'items' => [
                ['icon' => 'user', 'title' => 'I am new', 'text' => 'See what to expect on your first Sunday.'],
                ['icon' => 'users', 'title' => 'Home groups', 'text' => 'Find friends near you and grow together.'],
                ['icon' => 'heart', 'title' => 'Prayer requests', 'text' => 'Share a need and we will pray with you.'],
                ['icon' => 'pin', 'title' => 'Services', 'text' => 'Times, location and how to join online.'],
                ['icon' => 'smile', 'title' => 'Volunteer', 'text' => 'Find a team that fits your gifts.'],
                ['icon' => 'gift', 'title' => 'Give', 'text' => 'Give once or monthly, in a minute.'],
            ],
        ], $anim];

        $times = ['services', 'times', ['items' => [
            ['label' => 'Sunday service', 'value' => '9:00 AM · 11:00 AM'],
            ['label' => 'Midweek Bible study', 'value' => 'Wed · 5:30 PM'],
            ['label' => 'Prayer meeting', 'value' => 'Fri · 6:00 AM'],
        ]], $anim];

        $mission = ['about', 'mission', [
            'eyebrow' => 'Our mission',
            'title' => 'We exist to help people know God, grow together and serve our city.',
            'text' => '',
            'byline' => '',
            'buttonLabel' => 'Learn more',
        ], $anim];

        $messages = ['sermons', 'featured', [
            'title' => 'Messages',
            'intro' => 'Watch or listen, wherever you are.',
            'items' => [
                ['title' => 'Why prayer comes first', 'speaker' => 'Pastor Tunde', 'date' => '23 Oct 2026', 'length' => '48 min', 'text' => 'A short note about this message, so people know what they will hear before they press play.', 'photo' => '', 'videoUrl' => '', 'audioUrl' => ''],
                ['title' => 'The power of forgiveness', 'speaker' => 'Pastor Tunde', 'date' => '18 Sep 2026', 'length' => '41 min', 'text' => '', 'photo' => '', 'videoUrl' => '', 'audioUrl' => ''],
                ['title' => 'Walking in love', 'speaker' => 'Pastor Ada', 'date' => '9 Oct 2026', 'length' => '52 min', 'text' => '', 'photo' => '', 'videoUrl' => '', 'audioUrl' => ''],
                ['title' => 'Learning the ways of Jesus', 'speaker' => 'Guest speaker', 'date' => '2 Oct 2026', 'length' => '36 min', 'text' => '', 'photo' => '', 'videoUrl' => '', 'audioUrl' => ''],
            ],
        ], $anim];

        $books = ['books', 'shelf', [
            'title' => 'Sermon books',
            'intro' => 'Messages you can read, keep and share.',
            'items' => [
                ['title' => 'Why prayer comes first', 'series' => 'Prayer', 'text' => 'A short note about this book, so people know what they will find inside.', 'photo' => '', 'price' => 'Free', 'pages' => '64 pages', 'readUrl' => '', 'pdfUrl' => '', 'buyUrl' => ''],
                ['title' => 'The power of forgiveness', 'series' => 'Grace', 'text' => '', 'photo' => '', 'price' => 'Free', 'pages' => '48 pages', 'readUrl' => '', 'pdfUrl' => '', 'buyUrl' => ''],
                ['title' => 'Walking in love', 'series' => 'Love', 'text' => '', 'photo' => '', 'price' => '₦2,000', 'pages' => '96 pages', 'readUrl' => '', 'pdfUrl' => '', 'buyUrl' => ''],
                ['title' => 'Learning the ways of Jesus', 'series' => 'Discipleship', 'text' => '', 'photo' => '', 'price' => '₦3,500', 'pages' => '120 pages', 'readUrl' => '', 'pdfUrl' => '', 'buyUrl' => ''],
            ],
        ], $anim];

        $events = ['events', 'list', [
            'title' => 'Upcoming events',
            'intro' => 'See what is happening at church.',
            'items' => [
                ['name' => 'Grow with Christ', 'day' => '14', 'month' => 'NOV', 'time' => '9:00 AM', 'place' => 'Main campus', 'text' => 'Five days to connect with others, go deeper in the Word and find out what comes next for you.', 'photo' => ''],
                ['name' => 'Love conference', 'day' => '4', 'month' => 'DEC', 'time' => '5:00 PM', 'place' => 'City hall', 'text' => 'Two days of teaching and worship, focused on love for God, family and neighbours.', 'photo' => ''],
            ],
        ], $anim];

        $involved = ['ministries', 'tiles', [
            'title' => 'Get involved',
            'intro' => 'There is a place for you to serve.',
            'items' => [
                ['name' => 'Sound team', 'text' => 'Help the room hear every word of the service.', 'photo' => ''],
                ['name' => 'Welcome team', 'text' => 'Be the first smile someone sees on Sunday.', 'photo' => ''],
                ['name' => 'Media team', 'text' => 'Share what God is doing through photo and video.', 'photo' => ''],
                ['name' => 'Kids', 'text' => 'Serve the next generation every week.', 'photo' => ''],
                ['name' => 'Worship team', 'text' => 'Sing, play and lead others into worship.', 'photo' => ''],
                ['name' => 'Outreach', 'text' => 'Serve the city beyond our walls.', 'photo' => ''],
            ],
        ], $anim];

        $pastors = ['team', 'cards', [
            'title' => 'Our pastors',
            'intro' => '',
            'items' => [
                ['name' => 'Pastor name and spouse', 'role' => 'Lead pastors', 'text' => 'A short note about your pastors, how they came to lead and what they love about this city and this church family.', 'photo' => ''],
            ],
        ], $anim];

        $photos = ['albums', 'cards', ['title' => 'Photos', 'intro' => 'Moments from our services and events.'], $anim];

        $give = ['give', 'cards', [
            'title' => 'Give to what God is doing here',
            'text' => 'Tithe, offering or a project. No account needed.',
            'primaryLabel' => 'Give now',
            'giveLink' => '',
            'items' => [
                ['title' => 'Tithe', 'text' => 'Return the first of your increase.'],
                ['title' => 'Offering', 'text' => 'Give a freewill gift.'],
                ['title' => 'Projects', 'text' => 'Support our building and outreach.'],
            ],
        ], $anim];

        $prayer = ['booking', 'prayer', [
            'title' => 'How can we pray for you?',
            'intro' => 'Share your request. Our prayer team will pray with you, and it stays private.',
            'buttonLabel' => 'Send request',
            'thanks' => 'Thank you. We are praying for you.',
            'note' => 'No account needed.',
        ], $anim];

        $stories = ['reviews', 'cards', [
            'title' => 'Their stories',
            'items' => [
                ['name' => 'Member name', 'text' => 'A short testimony from a member of your church, in their own words.', 'role' => 'Home group member'],
                ['name' => 'Member name', 'text' => 'Another short testimony. Replace these with real stories, or delete this section.', 'role' => 'Volunteer'],
                ['name' => 'Member name', 'text' => 'A third short testimony about what God has done in their life.', 'role' => 'New here'],
            ],
        ], $anim];

        $faq = ['faq', 'list', [
            'title' => 'New here?',
            'items' => [
                ['q' => 'What should I wear?', 'a' => 'Come as you are. Most people wear smart casual.'],
                ['q' => 'Do you have a children’s church?', 'a' => 'Yes. Children from 3 to 12 have their own service during the 11:00 AM meeting.'],
                ['q' => 'How long is the service?', 'a' => 'About 2 hours.'],
            ],
        ], $anim];

        $banner = ['cta', 'banner', [
            'eyebrow' => 'Join us',
            'title' => 'Your seat is waiting this Sunday.',
            'text' => 'Come as you are. We would love to meet you.',
            'buttonLabel' => 'Plan your visit',
        ], $anim];

        $signup = ['signup', 'simple', [
            'title' => 'Stay in the loop',
            'intro' => 'Sunday times, events and encouragement, straight to your inbox.',
            'buttonLabel' => 'Sign up',
            'thanks' => 'Thank you. You are on the list.',
            'note' => 'We only use your email to share church news.',
        ], $anim];

        $visit = ['contact', 'visit', [
            'title' => 'Plan your visit',
            'buttonLabel' => 'Get directions',
            'note' => '',
        ], $anim];

        return [
            ['key' => 'home', 'slug' => '', 'title' => 'Home', 'sections' => [$hero, $start, $mission, $messages, $books, $events, $involved, $pastors, $photos, $give, $prayer, $stories, $faq, $banner, $signup, $visit]],
            ['key' => 'about', 'slug' => 'about', 'title' => 'About', 'sections' => [$mission, $pastors, $stories, $faq]],
            ['key' => 'messages', 'slug' => 'messages', 'title' => 'Messages', 'sections' => [$messages, $books]],
            ['key' => 'groups', 'slug' => 'get-involved', 'title' => 'Get involved', 'sections' => [$involved]],
            ['key' => 'events', 'slug' => 'events', 'title' => 'Events', 'sections' => [$events, $times]],
            ['key' => 'give', 'slug' => 'give', 'title' => 'Give', 'sections' => [$give, $faq]],
            ['key' => 'visit', 'slug' => 'visit', 'title' => 'Visit', 'sections' => [$times, $visit, $prayer]],
        ];
    }

    /**
     * Cornerstone: a traditional, tidy church website in light or dark. It has every part Hearth has (so books, photo albums,
     * signup, social links and the rest work the same), with its own layouts and sample words, sermons and events that the
     * owner replaces or deletes. Seven pages.
     */
    private static function forCornerstone(): array
    {
        $anim = ['animations' => true];

        $beliefs = ['faq', 'carousel', [
            'title' => 'What we believe',
            'intro' => 'The convictions we hold in common as a church family.',
            'items' => [
                ['q' => 'The Bible', 'a' => 'The Bible is God’s word. It is true, it is enough, and it is our guide for how we live.'],
                ['q' => 'God', 'a' => 'There is one God, Father, Son and Holy Spirit, who made everything and loves the people he made.'],
                ['q' => 'Salvation', 'a' => 'We are saved by grace, through faith in Jesus Christ, and not by anything we do.'],
                ['q' => 'The church', 'a' => 'The church is a family of believers, sent to worship together, care for one another and serve our city.'],
                ['q' => 'Prayer', 'a' => 'We pray because God hears us. It is how we ask, give thanks and listen.'],
                ['q' => 'Hope', 'a' => 'Jesus will return. Until then we live with hope, and we share it with others.'],
            ],
        ], $anim];

        $social = ['social', 'pills', ['title' => 'Follow along', 'intro' => 'See what is happening between Sundays.'], $anim];

        $retune = [
            'hero' => ['tabs', [
                'eyebrow' => 'Sundays · 9am and 11am',
                'headlineStart' => 'Built on Christ,',
                'headlineEnd' => 'open to everyone.',
                'intro' => 'A church family in Akure learning to love God and our neighbours. Come and meet us this Sunday.',
                'primaryLabel' => 'Plan your visit',
                'secondaryLabel' => 'Watch a message',
                'announcement' => 'Join us on Sundays at 9am and 11am.',
                'announcementLabel' => 'Plan your visit',
                'photo' => '',
            ]],
            'steps' => ['default', [
                'title' => 'Start here',
                'intro' => 'Three easy steps to your first Sunday.',
                'width' => 'edge',
                'items' => [
                    ['icon' => 'pin', 'title' => 'Plan your visit', 'text' => 'Service times, parking and how to find us.'],
                    ['icon' => 'user', 'title' => 'Meet someone', 'text' => 'A greeter will welcome you and show you around.'],
                    ['icon' => 'users', 'title' => 'Find your place', 'text' => 'Join a group and make friends who care.'],
                ],
            ]],
            'about' => ['split', [
                'eyebrow' => 'Our story',
                'title' => 'A family of believers in Akure',
                'text' => 'Cornerstone began in 1998 with twelve people in a living room. Today we gather every Sunday to worship, learn from Scripture and serve our city together.',
                'byline' => '',
                'buttonLabel' => 'Our story',
                'photo' => '',
            ]],
            'sermons' => ['stack', [
                'title' => 'Latest sermons',
                'intro' => 'Watch or listen, wherever you are.',
                'width' => 'edge',
                'items' => [
                    ['title' => 'Faith that stands firm', 'speaker' => 'Pastor Tunde Adeyemi', 'date' => '7 Dec 2026', 'length' => '46 min', 'text' => 'What it looks like to keep trusting God when the answer takes longer than we hoped.', 'photo' => '', 'videoUrl' => '', 'audioUrl' => ''],
                    ['title' => 'The long obedience', 'speaker' => 'Pastor Tunde Adeyemi', 'date' => '30 Nov 2026', 'length' => '41 min', 'text' => 'Small, steady steps of obedience shape a life far more than one big moment.', 'photo' => '', 'videoUrl' => '', 'audioUrl' => ''],
                    ['title' => 'Rest for the weary', 'speaker' => 'Pastor Ada Bello', 'date' => '23 Nov 2026', 'length' => '38 min', 'text' => 'Jesus invites the tired to come to him. We look at what he means by rest.', 'photo' => '', 'videoUrl' => '', 'audioUrl' => ''],
                    ['title' => 'Hope in waiting', 'speaker' => 'Pastor Tunde Adeyemi', 'date' => '16 Nov 2026', 'length' => '44 min', 'text' => 'Waiting is not wasted time. A look at how God works while we wait.', 'photo' => '', 'videoUrl' => '', 'audioUrl' => ''],
                    ['title' => 'Walking in love', 'speaker' => 'Guest speaker', 'date' => '9 Nov 2026', 'length' => '52 min', 'text' => 'Love is the clearest sign of a changed life.', 'photo' => '', 'videoUrl' => '', 'audioUrl' => ''],
                ],
            ]],
            'books' => ['shelf', [
                'title' => 'Sermon books',
                'intro' => 'Messages you can read, keep and share.',
                'items' => [
                    ['title' => 'Faith that stands firm', 'series' => 'Faith', 'text' => 'Ten short chapters on trusting God through long seasons.', 'photo' => '', 'price' => '₦3,500', 'pages' => '120 pages', 'readUrl' => '', 'pdfUrl' => '', 'buyUrl' => ''],
                    ['title' => 'Rest', 'series' => 'Grace', 'text' => 'A gentle guide to slowing down and finding rest in Jesus.', 'photo' => '', 'price' => 'Free', 'pages' => '48 pages', 'readUrl' => '', 'pdfUrl' => '', 'buyUrl' => ''],
                    ['title' => 'Hope in waiting', 'series' => 'Hope', 'text' => 'Notes from our series on waiting well.', 'photo' => '', 'price' => '₦2,500', 'pages' => '80 pages', 'readUrl' => '', 'pdfUrl' => '', 'buyUrl' => ''],
                    ['title' => 'Walking in love', 'series' => 'Love', 'text' => 'How love shows up at home, at work and at church.', 'photo' => '', 'price' => 'Free', 'pages' => '64 pages', 'readUrl' => '', 'pdfUrl' => '', 'buyUrl' => ''],
                ],
            ]],
            'events' => ['feature', [
                'title' => 'Upcoming events',
                'intro' => 'Come and be part of what God is doing.',
                'width' => 'edge',
                'items' => [
                    ['name' => 'Holy Spirit conference', 'day' => '16', 'month' => 'JAN', 'time' => '5:00 PM', 'place' => 'Main auditorium', 'text' => 'Three evenings of teaching, worship and prayer.', 'photo' => ''],
                    ['name' => 'Together', 'day' => '6', 'month' => 'FEB', 'time' => '10:00 AM', 'place' => 'Church grounds', 'text' => 'A day for families: food, games and fellowship.', 'photo' => ''],
                    ['name' => 'Young adults at the park', 'day' => '20', 'month' => 'FEB', 'time' => '4:00 PM', 'place' => 'Alagbaka Park', 'text' => 'An afternoon to meet new friends and share a meal.', 'photo' => ''],
                ],
            ]],
            'ministries' => ['rows', [
                'title' => 'Get involved',
                'intro' => 'There is a place for you to serve.',
                'items' => [
                    ['name' => 'Children’s church', 'text' => 'Ages 3 to 12, every Sunday at 11am.', 'photo' => ''],
                    ['name' => 'Youth fellowship', 'text' => 'Teens meet on Fridays at 5pm.', 'photo' => ''],
                    ['name' => 'Choir and music', 'text' => 'Sing, play and lead others in worship.', 'photo' => ''],
                    ['name' => 'Welcome team', 'text' => 'Be the first smile someone sees on Sunday.', 'photo' => ''],
                    ['name' => 'Media team', 'text' => 'Share what God is doing with photo and video.', 'photo' => ''],
                    ['name' => 'Outreach', 'text' => 'Serve our city beyond the church walls.', 'photo' => ''],
                ],
            ]],
            'team' => ['cards', [
                'title' => 'Our pastors',
                'intro' => '',
                'items' => [
                    ['name' => 'Pastor Tunde and Ada Adeyemi', 'role' => 'Lead pastors', 'text' => 'Tunde and Ada have led Cornerstone since 2008. They love this city, and they love seeing people find a home in church.', 'photo' => ''],
                ],
            ]],
            'albums' => ['cards', ['title' => 'Photos', 'intro' => 'Moments from our services and events.', 'width' => 'edge']],
            'reviews' => ['quote', [
                'title' => 'Their stories',
                'items' => [
                    ['name' => 'Tolu and Ife', 'text' => 'We walked in as strangers on a Sunday and left feeling like family. Two years on, this is home.', 'role' => 'Home group members', 'photo' => ''],
                    ['name' => 'Chidi', 'text' => 'The youth fellowship gave me friends who pray for me and push me to grow.', 'role' => 'Youth fellowship', 'photo' => ''],
                    ['name' => 'Mrs Bakare', 'text' => 'When my husband was sick, the church brought food, prayed with us and stayed close.', 'role' => 'Member since 2012', 'photo' => ''],
                ],
            ]],
            'faq' => ['list', [
                'title' => 'New here?',
                'width' => 'edge',
                'items' => [
                    ['q' => 'What should I wear?', 'a' => 'Come as you are. Most people wear smart casual.'],
                    ['q' => 'Is there a children’s programme?', 'a' => 'Yes. Children from 3 to 12 have their own service during the 11:00 AM meeting.'],
                    ['q' => 'How long is the service?', 'a' => 'About two hours, with time to say hello afterwards.'],
                    ['q' => 'Where do I park?', 'a' => 'There is free parking on the church grounds. Marshals will guide you.'],
                ],
            ]],
            'cta' => ['banner', [
                'eyebrow' => 'Join us',
                'title' => 'Gather with us',
                'text' => 'Everyone is welcome. Sundays at 9am and 11am, at 12 Oba Adesida Road, Akure.',
                'buttonLabel' => 'Plan your visit',
            ]],
        ];

        $pages = array_map(function (array $page) use ($retune) {
            $page['sections'] = array_map(function (array $section) use ($retune) {
                [$type, $variant, $content, $settings] = $section;
                if (isset($retune[$type])) {
                    [$variant, $words] = $retune[$type];
                    $content = array_merge($content, $words);
                }

                return [$type, $variant, $content, $settings];
            }, $page['sections']);

            return $page;
        }, self::forHearth());

        // The home page: the welcome, then beliefs, and the social links before the signup.
        foreach ($pages as $i => $page) {
            if ($page['key'] !== 'home') {
                continue;
            }
            $sections = [];
            foreach ($page['sections'] as $section) {
                $sections[] = $section;
                if ($section[0] === 'hero') {
                    $sections[] = $beliefs;
                }
                if ($section[0] === 'cta') {
                    $sections[] = $social;
                }
            }
            // The order of the design: welcome, beliefs, then sermons, with the closing parts last.
            $order = ['hero', 'faq/carousel', 'sermons', 'about', 'steps', 'ministries', 'events', 'books', 'team', 'albums', 'give', 'booking', 'reviews', 'faq/list', 'cta', 'social', 'signup', 'contact'];
            $rank = function (array $section) use ($order) {
                $found = array_search($section[0].'/'.$section[1], $order, true);
                $found = $found === false ? array_search($section[0], $order, true) : $found;

                return $found === false ? count($order) : $found;
            };
            usort($sections, fn ($a, $b) => $rank($a) <=> $rank($b));
            $pages[$i]['sections'] = $sections;
        }

        // The about page also shows the beliefs.
        foreach ($pages as $i => $page) {
            if ($page['key'] === 'about') {
                $pages[$i]['sections'] = array_merge([$beliefs], $page['sections']);
            }
        }

        return $pages;
    }


    /**
     * Lumen: an open, friendly church website in light or dark. It has every part Hearth has (so books, photo albums,
     * signup, social links and the rest work the same), with its own layouts and sample words, sermons and events that the
     * owner replaces or deletes. Seven pages.
     */
    private static function forLumen(): array
    {
        $anim = ['animations' => true];

        $beliefs = ['faq', 'carousel', [
            'title' => 'What we believe',
            'intro' => 'The convictions we hold in common as a church family.',
            'width' => 'edge',
            'items' => [
                ['q' => 'The Bible', 'a' => 'The Bible is God’s word. It is true, it is enough, and it is our guide for how we live.'],
                ['q' => 'God', 'a' => 'There is one God, Father, Son and Holy Spirit, who made everything and loves the people he made.'],
                ['q' => 'Salvation', 'a' => 'We are saved by grace, through faith in Jesus Christ, and not by anything we do.'],
                ['q' => 'The church', 'a' => 'The church is a family of believers, sent to worship together, care for one another and serve our city.'],
                ['q' => 'Prayer', 'a' => 'We pray because God hears us. It is how we ask, give thanks and listen.'],
                ['q' => 'Hope', 'a' => 'Jesus will return. Until then we live with hope, and we share it with others.'],
            ],
        ], $anim];

        $social = ['social', 'pills', ['title' => 'Follow along', 'intro' => 'See what is happening between Sundays.'], $anim];

        $retune = [
            'hero' => ['message', [
                'headlineStart' => 'Come as you are.',
                'headlineEnd' => 'Stay and belong.',
                'intro' => 'A church family in Akure learning to love God and our neighbours.',
                'primaryLabel' => '',
                'secondaryLabel' => 'More sermons',
                'announcement' => 'Join us on Sundays at 9am and 11am.',
                'announcementLabel' => 'Plan your visit',
                'photo' => '',
            ]],
            'steps' => ['default', [
                'title' => 'Start here',
                'intro' => 'Three easy steps to your first Sunday.',
                'items' => [
                    ['icon' => 'pin', 'title' => 'Plan your visit', 'text' => 'Service times, parking and how to find us.'],
                    ['icon' => 'user', 'title' => 'Meet someone', 'text' => 'A greeter will welcome you and show you around.'],
                    ['icon' => 'users', 'title' => 'Find your place', 'text' => 'Join a group and make friends who care.'],
                ],
            ]],
            'about' => ['split', [
                'eyebrow' => 'Our mission',
                'title' => 'Help people know God, grow together and serve our city',
                'text' => 'We are a church family in Akure that loves Jesus and loves our neighbours. Everyone is welcome here, whatever your story.',
                'byline' => '',
                'buttonLabel' => 'Who we are',
                'photo' => '',
            ]],
            'sermons' => ['grid', [
                'title' => 'Latest sermons',
                'intro' => 'Watch or listen, wherever you are.',
                'items' => [
                    ['title' => 'Faith that stands firm', 'speaker' => 'Pastor Tunde Adeyemi', 'date' => '7 Dec 2026', 'length' => '46 min', 'text' => 'What it looks like to keep trusting God when the answer takes longer than we hoped.', 'photo' => '', 'videoUrl' => '', 'audioUrl' => ''],
                    ['title' => 'The long obedience', 'speaker' => 'Pastor Tunde Adeyemi', 'date' => '30 Nov 2026', 'length' => '41 min', 'text' => 'Small, steady steps of obedience shape a life far more than one big moment.', 'photo' => '', 'videoUrl' => '', 'audioUrl' => ''],
                    ['title' => 'Rest for the weary', 'speaker' => 'Pastor Ada Adeyemi', 'date' => '23 Nov 2026', 'length' => '38 min', 'text' => 'Jesus invites the tired to come to him. We look at what he means by rest.', 'photo' => '', 'videoUrl' => '', 'audioUrl' => ''],
                    ['title' => 'Hope in waiting', 'speaker' => 'Pastor Tunde Adeyemi', 'date' => '16 Nov 2026', 'length' => '44 min', 'text' => 'Waiting is not wasted time. A look at how God works while we wait.', 'photo' => '', 'videoUrl' => '', 'audioUrl' => ''],
                    ['title' => 'Walking in love', 'speaker' => 'Guest speaker', 'date' => '9 Nov 2026', 'length' => '52 min', 'text' => 'Love is the clearest sign of a changed life.', 'photo' => '', 'videoUrl' => '', 'audioUrl' => ''],
                    ['title' => 'A table for everyone', 'speaker' => 'Pastor Ada Adeyemi', 'date' => '2 Nov 2026', 'length' => '39 min', 'text' => 'How a church becomes a place where everyone has a seat.', 'photo' => '', 'videoUrl' => '', 'audioUrl' => ''],
                ],
            ]],
            'books' => ['shelf', [
                'title' => 'Sermon books',
                'intro' => 'Messages you can read, keep and share.',
                'width' => 'edge',
                'items' => [
                    ['title' => 'Faith that stands firm', 'series' => 'Faith', 'text' => 'Ten short chapters on trusting God through long seasons.', 'photo' => '', 'price' => '₦3,500', 'pages' => '120 pages', 'readUrl' => '', 'pdfUrl' => '', 'buyUrl' => ''],
                    ['title' => 'Rest', 'series' => 'Grace', 'text' => 'A gentle guide to slowing down and finding rest in Jesus.', 'photo' => '', 'price' => 'Free', 'pages' => '48 pages', 'readUrl' => '', 'pdfUrl' => '', 'buyUrl' => ''],
                    ['title' => 'Hope in waiting', 'series' => 'Hope', 'text' => 'Notes from our series on waiting well.', 'photo' => '', 'price' => '₦2,500', 'pages' => '80 pages', 'readUrl' => '', 'pdfUrl' => '', 'buyUrl' => ''],
                    ['title' => 'Walking in love', 'series' => 'Love', 'text' => 'How love shows up at home, at work and at church.', 'photo' => '', 'price' => 'Free', 'pages' => '64 pages', 'readUrl' => '', 'pdfUrl' => '', 'buyUrl' => ''],
                ],
            ]],
            'events' => ['float', [
                'title' => 'Upcoming events',
                'intro' => '',
                'width' => 'edge',
                'items' => [
                    ['name' => 'Holy Spirit conference', 'day' => '16', 'month' => 'JAN', 'time' => '5:00 PM', 'place' => 'Main auditorium', 'text' => 'Three evenings of teaching, worship and prayer.', 'photo' => ''],
                    ['name' => 'Together', 'day' => '6', 'month' => 'FEB', 'time' => '10:00 AM', 'place' => 'Church grounds', 'text' => 'A day for families: food, games and fellowship.', 'photo' => ''],
                    ['name' => 'Young adults at the park', 'day' => '20', 'month' => 'FEB', 'time' => '4:00 PM', 'place' => 'Alagbaka Park', 'text' => 'An afternoon to meet new friends and share a meal.', 'photo' => ''],
                    ['name' => 'Outreach day', 'day' => '6', 'month' => 'MAR', 'time' => '9:00 AM', 'place' => 'City centre', 'text' => 'We serve our city with food, prayer and free medical checks.', 'photo' => ''],
                ],
            ]],
            'ministries' => ['icons', [
                'title' => 'Be the hands and feet of Jesus',
                'intro' => '',
                'width' => 'edge',
                'items' => [
                    ['name' => 'Small groups', 'icon' => 'users', 'text' => 'Small groups are the heartbeat of our church, a place to connect with others, grow in faith and share life together.', 'linkLabel' => 'Find a small group', 'link' => '', 'photo' => ''],
                    ['name' => 'Kids', 'icon' => 'smile', 'text' => 'A safe, joyful place for children aged 3 to 12 every Sunday at 11am.', 'linkLabel' => 'See kids church', 'link' => '', 'photo' => ''],
                    ['name' => 'Youth', 'icon' => 'bolt', 'text' => 'Teens meet on Fridays at 5pm for games, worship and real conversations.', 'linkLabel' => 'Meet the youth team', 'link' => '', 'photo' => ''],
                    ['name' => 'Serving', 'icon' => 'heart', 'text' => 'Welcome, sound, media or outreach: find a team that fits your gifts.', 'linkLabel' => 'Join a team', 'link' => '', 'photo' => ''],
                    ['name' => 'Giving', 'icon' => 'gift', 'text' => 'Give once or monthly, to the church and to projects that serve our city.', 'linkLabel' => 'Give now', 'link' => '', 'photo' => ''],
                ],
            ]],
            'team' => ['split', [
                'title' => 'Our pastors',
                'intro' => '',
                'items' => [
                    ['name' => 'Tunde and Ada Adeyemi', 'role' => 'Lead pastors', 'text' => "Tunde and Ada have led Lumen Church since 2008. Tunde is a gifted teacher with a heart for evangelism, and Ada leads our worship.\n\nThey are committed to building a strong, Christ-centred community where people can grow in their walk with God and with one another, and they love this city.", 'photo' => ''],
                ],
            ]],
            'albums' => ['cards', ['title' => 'Photos', 'intro' => 'Moments from our services and events.']],
            'reviews' => ['quote', [
                'title' => 'Their stories',
                'width' => 'edge',
                'items' => [
                    ['name' => 'Tolu and Ife', 'text' => 'We walked in as strangers on a Sunday and left feeling like family. Two years on, this is home.', 'role' => 'Home group members', 'photo' => ''],
                    ['name' => 'Chidi', 'text' => 'The youth fellowship gave me friends who pray for me and push me to grow.', 'role' => 'Youth fellowship', 'photo' => ''],
                    ['name' => 'Mrs Bakare', 'text' => 'When my husband was sick, the church brought food, prayed with us and stayed close.', 'role' => 'Member since 2012', 'photo' => ''],
                ],
            ]],
            'faq' => ['list', [
                'title' => 'New here?',
                'items' => [
                    ['q' => 'What should I wear?', 'a' => 'Come as you are. Most people wear smart casual.'],
                    ['q' => 'Is there a children’s programme?', 'a' => 'Yes. Children from 3 to 12 have their own service during the 11:00 AM meeting.'],
                    ['q' => 'How long is the service?', 'a' => 'About two hours, with time to say hello afterwards.'],
                    ['q' => 'Where do I park?', 'a' => 'There is free parking on the church grounds. Marshals will guide you.'],
                ],
            ]],
            'cta' => ['banner', [
                'eyebrow' => 'Join us',
                'title' => 'Your seat is waiting this Sunday',
                'text' => 'Come as you are. Sundays at 9am and 11am, at 12 Oba Adesida Road, Akure.',
                'buttonLabel' => 'Plan your visit',
            ]],
        ];

        $pages = array_map(function (array $page) use ($retune) {
            $page['sections'] = array_map(function (array $section) use ($retune) {
                [$type, $variant, $content, $settings] = $section;
                if (isset($retune[$type])) {
                    [$variant, $words] = $retune[$type];
                    $content = array_merge($content, $words);
                }

                return [$type, $variant, $content, $settings];
            }, $page['sections']);

            return $page;
        }, self::forHearth());

        // The home page: the welcome, the mission, ways to get involved, then the rest, with beliefs and social links added.
        foreach ($pages as $i => $page) {
            if ($page['key'] !== 'home') {
                continue;
            }
            $sections = [];
            foreach ($page['sections'] as $section) {
                $sections[] = $section;
                if ($section[0] === 'hero') {
                    $sections[] = $beliefs;
                }
                if ($section[0] === 'cta') {
                    $sections[] = $social;
                }
            }
            $order = ['hero', 'about', 'ministries', 'sermons', 'events', 'team', 'faq/carousel', 'steps', 'books', 'albums', 'reviews', 'faq/list', 'give', 'booking', 'cta', 'social', 'signup', 'contact'];
            $rank = function (array $section) use ($order) {
                $found = array_search($section[0].'/'.$section[1], $order, true);
                $found = $found === false ? array_search($section[0], $order, true) : $found;

                return $found === false ? count($order) : $found;
            };
            usort($sections, fn ($a, $b) => $rank($a) <=> $rank($b));
            $pages[$i]['sections'] = $sections;
        }

        // The about page also shows the beliefs.
        foreach ($pages as $i => $page) {
            if ($page['key'] === 'about') {
                $pages[$i]['sections'] = array_merge([$beliefs], $page['sections']);
            }
        }

        return $pages;
    }

    /**
     * Beacon: a bold church website with a dark welcome in light or dark. It has every part Hearth has (so books, photo albums,
     * signup, social links and the rest work the same), with its own layouts and sample words, sermons and events that the
     * owner replaces or deletes. Seven pages.
     */
    private static function forBeacon(): array
    {
        $anim = ['animations' => true];

        $beliefs = ['faq', 'carousel', [
            'title' => 'What we believe',
            'intro' => 'The convictions we hold in common as a church family.',
            'width' => 'edge',
            'items' => [
                ['q' => 'The Bible', 'a' => 'The Bible is God’s word. It is true, it is enough, and it is our guide for how we live.'],
                ['q' => 'God', 'a' => 'There is one God, Father, Son and Holy Spirit, who made everything and loves the people he made.'],
                ['q' => 'Salvation', 'a' => 'We are saved by grace, through faith in Jesus Christ, and not by anything we do.'],
                ['q' => 'The church', 'a' => 'The church is a family of believers, sent to worship together, care for one another and serve our city.'],
                ['q' => 'Prayer', 'a' => 'We pray because God hears us. It is how we ask, give thanks and listen.'],
                ['q' => 'Hope', 'a' => 'Jesus will return. Until then we live with hope, and we share it with others.'],
            ],
        ], $anim];

        $latestMessages = ['sermons', 'list', ['title' => 'Latest messages', 'intro' => 'Watch or listen, wherever you are.', 'items' => []], $anim];

        $social = ['social', 'pills', ['title' => 'Follow along', 'intro' => 'See what is happening between Sundays.'], $anim];

        $retune = [
            'hero' => ['night', [
                'eyebrow' => 'Join us this weekend.',
                'headlineStart' => 'A house of hope',
                'headlineEnd' => 'and welcome',
                'intro' => '',
                'primaryLabel' => '',
                'secondaryLabel' => '',
                'announcement' => 'Sundays at 9am and 11am, and live on YouTube.',
                'announcementLabel' => 'Join us live',
                'photo' => '',
            ]],
            'steps' => ['default', [
                'title' => 'Start here',
                'intro' => 'Three easy steps to your first Sunday.',
                'items' => [
                    ['icon' => 'pin', 'title' => 'Plan your visit', 'text' => 'Service times, parking and how to find us.'],
                    ['icon' => 'user', 'title' => 'Meet someone', 'text' => 'A greeter will welcome you and show you around.'],
                    ['icon' => 'users', 'title' => 'Find your place', 'text' => 'Join a group and make friends who care.'],
                ],
            ]],
            'about' => ['marquee', [
                'eyebrow' => 'Our mission',
                'title' => 'The mission of Beacon Church is to help people know God, grow together and serve our city, until every heart has heard the good news of Jesus.',
                'text' => '',
                'byline' => '',
                'buttonLabel' => 'Our leadership',
                'photo' => '',
            ]],
            'sermons' => ['latest', [
                'title' => 'Latest sermons',
                'intro' => 'Watch or listen, wherever you are.',
                'items' => [
                    ['title' => 'Faith that stands firm', 'speaker' => 'Pastor Tunde Adeyemi', 'date' => '7 Dec 2026', 'length' => '46 min', 'text' => 'What it looks like to keep trusting God when the answer takes longer than we hoped.', 'photo' => '', 'videoUrl' => '', 'audioUrl' => ''],
                    ['title' => 'The long obedience', 'speaker' => 'Pastor Tunde Adeyemi', 'date' => '30 Nov 2026', 'length' => '41 min', 'text' => 'Small, steady steps of obedience shape a life far more than one big moment.', 'photo' => '', 'videoUrl' => '', 'audioUrl' => ''],
                    ['title' => 'Rest for the weary', 'speaker' => 'Pastor Ada Adeyemi', 'date' => '23 Nov 2026', 'length' => '38 min', 'text' => 'Jesus invites the tired to come to him. We look at what he means by rest.', 'photo' => '', 'videoUrl' => '', 'audioUrl' => ''],
                    ['title' => 'Hope in waiting', 'speaker' => 'Pastor Tunde Adeyemi', 'date' => '16 Nov 2026', 'length' => '44 min', 'text' => 'Waiting is not wasted time. A look at how God works while we wait.', 'photo' => '', 'videoUrl' => '', 'audioUrl' => ''],
                    ['title' => 'Walking in love', 'speaker' => 'Guest speaker', 'date' => '9 Nov 2026', 'length' => '52 min', 'text' => 'Love is the clearest sign of a changed life.', 'photo' => '', 'videoUrl' => '', 'audioUrl' => ''],
                    ['title' => 'A table for everyone', 'speaker' => 'Pastor Ada Adeyemi', 'date' => '2 Nov 2026', 'length' => '39 min', 'text' => 'How a church becomes a place where everyone has a seat.', 'photo' => '', 'videoUrl' => '', 'audioUrl' => ''],
                ],
            ]],
            'books' => ['shelf', [
                'title' => 'Sermon books',
                'intro' => 'Messages you can read, keep and share.',
                'items' => [
                    ['title' => 'Faith that stands firm', 'series' => 'Faith', 'text' => 'Ten short chapters on trusting God through long seasons.', 'photo' => '', 'price' => '₦3,500', 'pages' => '120 pages', 'readUrl' => '', 'pdfUrl' => '', 'buyUrl' => ''],
                    ['title' => 'Rest', 'series' => 'Grace', 'text' => 'A gentle guide to slowing down and finding rest in Jesus.', 'photo' => '', 'price' => 'Free', 'pages' => '48 pages', 'readUrl' => '', 'pdfUrl' => '', 'buyUrl' => ''],
                    ['title' => 'Hope in waiting', 'series' => 'Hope', 'text' => 'Notes from our series on waiting well.', 'photo' => '', 'price' => '₦2,500', 'pages' => '80 pages', 'readUrl' => '', 'pdfUrl' => '', 'buyUrl' => ''],
                    ['title' => 'Walking in love', 'series' => 'Love', 'text' => 'How love shows up at home, at work and at church.', 'photo' => '', 'price' => 'Free', 'pages' => '64 pages', 'readUrl' => '', 'pdfUrl' => '', 'buyUrl' => ''],
                ],
            ]],
            'events' => ['three', [
                'title' => 'Upcoming events',
                'intro' => '',
                'items' => [
                    ['name' => 'Holy Spirit conference', 'day' => '16', 'month' => 'JAN', 'time' => '5:00 PM', 'place' => 'Main auditorium', 'text' => 'Three evenings of teaching, worship and prayer.', 'photo' => ''],
                    ['name' => 'Together', 'day' => '6', 'month' => 'FEB', 'time' => '10:00 AM', 'place' => 'Church grounds', 'text' => 'A day for families: food, games and fellowship.', 'photo' => ''],
                    ['name' => 'Young adults at the park', 'day' => '20', 'month' => 'FEB', 'time' => '4:00 PM', 'place' => 'Alagbaka Park', 'text' => 'An afternoon to meet new friends and share a meal.', 'photo' => ''],
                    ['name' => 'Outreach day', 'day' => '6', 'month' => 'MAR', 'time' => '9:00 AM', 'place' => 'City centre', 'text' => 'We serve our city with food, prayer and free medical checks.', 'photo' => ''],
                ],
            ]],
            'ministries' => ['names', [
                'title' => 'Ministries',
                'intro' => '',
                'items' => [
                    ['name' => 'Children’s', 'text' => 'Ages 3 to 12, every Sunday at 11am.', 'photo' => ''],
                    ['name' => 'Youth', 'text' => 'Teens meet on Fridays at 5pm.', 'photo' => ''],
                    ['name' => 'Young adults', 'text' => 'Friends, food and faith for ages 18 to 30.', 'photo' => ''],
                    ['name' => 'Worship', 'text' => 'Sing, play and lead others in worship.', 'photo' => ''],
                ],
            ]],
            'team' => ['split', [
                'title' => 'Our pastors',
                'intro' => '',
                'items' => [
                    ['name' => 'Tunde and Ada Adeyemi', 'role' => 'Lead pastors', 'text' => "Tunde and Ada have led Beacon Church since 2008. Tunde is a gifted teacher with a heart for evangelism, and Ada leads our worship.\n\nThey are committed to building a strong, Christ-centred community where people can grow in their walk with God and with one another, and they love this city.", 'photo' => ''],
                ],
            ]],
            'albums' => ['cards', ['title' => 'Photos', 'intro' => 'Moments from our services and events.']],
            'reviews' => ['quote', [
                'title' => 'Their stories',
                'items' => [
                    ['name' => 'Tolu and Ife', 'text' => 'We walked in as strangers on a Sunday and left feeling like family. Two years on, this is home.', 'role' => 'Home group members', 'photo' => ''],
                    ['name' => 'Chidi', 'text' => 'The youth fellowship gave me friends who pray for me and push me to grow.', 'role' => 'Youth fellowship', 'photo' => ''],
                    ['name' => 'Mrs Bakare', 'text' => 'When my husband was sick, the church brought food, prayed with us and stayed close.', 'role' => 'Member since 2012', 'photo' => ''],
                ],
            ]],
            'faq' => ['list', [
                'title' => 'New here?',
                'items' => [
                    ['q' => 'What should I wear?', 'a' => 'Come as you are. Most people wear smart casual.'],
                    ['q' => 'Is there a children’s programme?', 'a' => 'Yes. Children from 3 to 12 have their own service during the 11:00 AM meeting.'],
                    ['q' => 'How long is the service?', 'a' => 'About two hours, with time to say hello afterwards.'],
                    ['q' => 'Where do I park?', 'a' => 'There is free parking on the church grounds. Marshals will guide you.'],
                ],
            ]],
            'cta' => ['banner', [
                'eyebrow' => 'Join us',
                'title' => 'Your seat is waiting this Sunday',
                'text' => 'Come as you are. Sundays at 9am and 11am, at 12 Oba Adesida Road, Akure.',
                'buttonLabel' => 'Plan your visit',
            ]],
        ];

        $pages = array_map(function (array $page) use ($retune) {
            $page['sections'] = array_map(function (array $section) use ($retune) {
                [$type, $variant, $content, $settings] = $section;
                if (isset($retune[$type])) {
                    [$variant, $words] = $retune[$type];
                    $content = array_merge($content, $words);
                }

                return [$type, $variant, $content, $settings];
            }, $page['sections']);

            return $page;
        }, self::forHearth());

        // The home page: the dark welcome, events, mission and the latest sermon first, with beliefs, more messages and social links added.
        foreach ($pages as $i => $page) {
            if ($page['key'] !== 'home') {
                continue;
            }
            $sections = [];
            foreach ($page['sections'] as $section) {
                $sections[] = $section;
                if ($section[0] === 'hero') {
                    $sections[] = $beliefs;
                }
                if ($section[0] === 'sermons') {
                    $latestMessages[2]['items'] = $section[2]['items'];
                    $sections[] = $latestMessages;
                }
                if ($section[0] === 'cta') {
                    $sections[] = $social;
                }
            }
            foreach ($sections as $k => $section) {
                if ($section[0] === 'events') {
                    $sections[$k][2]['items'] = array_slice($section[2]['items'], 0, 3);
                }
            }
            $order = ['hero', 'events', 'about', 'sermons/latest', 'ministries', 'steps', 'sermons/list', 'faq/carousel', 'books', 'albums', 'team', 'reviews', 'faq/list', 'give', 'booking', 'cta', 'social', 'signup', 'contact'];
            $rank = function (array $section) use ($order) {
                $found = array_search($section[0].'/'.$section[1], $order, true);
                $found = $found === false ? array_search($section[0], $order, true) : $found;

                return $found === false ? count($order) : $found;
            };
            usort($sections, fn ($a, $b) => $rank($a) <=> $rank($b));
            $pages[$i]['sections'] = $sections;
        }

        // Away from the home page the messages are a plain list, not one big card.
        foreach ($pages as $i => $page) {
            if ($page['key'] === 'home') {
                continue;
            }
            foreach ($page['sections'] as $j => $section) {
                if ($section[0] === 'sermons') {
                    $pages[$i]['sections'][$j][1] = 'list';
                }
            }
        }

        // The about page also shows the beliefs.
        foreach ($pages as $i => $page) {
            if ($page['key'] === 'about') {
                $pages[$i]['sections'] = array_merge([$beliefs], $page['sections']);
            }
        }

        return $pages;
    }

    /** Grace: a warm, rounded church website. Seven pages. */
    private static function forGrace(): array
    {
        $anim = ['animations' => true];

        $hero = ['hero', 'welcome', [
            'eyebrow' => '[Church name] · [City]',
            'headlineStart' => 'A place to',
            'headlineEnd' => 'belong.',
            'intro' => '[A short, warm welcome, e.g. Come as you are. Worship, learn and grow with us every week.]',
            'primaryLabel' => 'Plan your visit',
            'secondaryLabel' => 'Watch a sermon',
        ], $anim];

        $times = ['services', 'times', ['items' => [
            ['label' => 'Sunday service', 'value' => '8:00 AM · 10:30 AM'],
            ['label' => 'Midweek Bible study', 'value' => 'Wed · 5:30 PM'],
            ['label' => 'Prayer meeting', 'value' => 'Fri · 6:00 AM'],
        ]], $anim];

        $welcome = ['about', 'welcome', [
            'eyebrow' => 'WELCOME',
            'title' => 'We are glad you are here.',
            'text' => '[Two or three lines about your church and what people can expect when they visit. Keep it warm and simple.]',
            'name' => '[Pastor’s name]',
            'role' => 'Senior Pastor',
            'items' => [
                ['title' => 'Faith', 'text' => '[One line]'],
                ['title' => 'Family', 'text' => '[One line]'],
                ['title' => 'Service', 'text' => '[One line]'],
            ],
        ], $anim];

        $sermons = ['sermons', 'photo-player', [
            'title' => 'Latest sermons',
            'intro' => 'Watch online or listen on the go.',
            'items' => array_map(fn ($n) => ['title' => '[Sermon title]', 'speaker' => '[Pastor name]', 'length' => '[42] min', 'date' => '[Date]'], range(1, 3)),
        ], $anim];

        $groups = ['ministries', 'tiles', [
            'title' => 'Find your place',
            'intro' => 'There is a group for everyone.',
            'items' => [
                ['name' => 'Children', 'text' => '[Who this group is for, when it meets and how to join.]'],
                ['name' => 'Youth', 'text' => '[Who this group is for, when it meets and how to join.]'],
                ['name' => 'Women', 'text' => '[Who this group is for, when it meets and how to join.]'],
                ['name' => 'Men', 'text' => '[Who this group is for, when it meets and how to join.]'],
                ['name' => 'Choir', 'text' => '[Who this group is for, when it meets and how to join.]'],
                ['name' => 'Outreach', 'text' => '[Who this group is for, when it meets and how to join.]'],
            ],
        ], $anim];

        $events = ['events', 'list', [
            'title' => 'Coming up',
            'intro' => 'See what is happening at church.',
            'remindLabel' => 'Remind me',
            'items' => array_map(fn ($n) => ['day' => '[12]', 'month' => '[DEC]', 'name' => '[Event name]', 'time' => '[6:00 PM]', 'place' => '[Main auditorium]'], range(1, 4)),
        ], $anim];

        $give = ['give', 'cards', [
            'title' => 'Give cheerfully.',
            'text' => 'Your gift keeps the doors open and helps people in need.',
            'primaryLabel' => 'Give now',
            'giveLink' => '',
            'items' => [
                ['title' => 'Tithe', 'text' => 'Return the first of your increase.'],
                ['title' => 'Offering', 'text' => 'Give a freewill gift.'],
                ['title' => 'Projects', 'text' => 'Support our building and outreach.'],
            ],
        ], $anim];

        $prayer = ['booking', 'prayer', [
            'title' => 'How can we pray for you?',
            'intro' => '[Share your request. Our prayer team will pray with you. It stays private.]',
            'buttonLabel' => 'Send request',
            'thanks' => 'Thank you. We are praying for you.',
            'note' => 'No account needed.',
        ], $anim];

        $stories = ['reviews', 'cards', [
            'title' => 'Their stories',
            'items' => array_map(fn ($n) => ['name' => '[Member name]', 'text' => '[A short testimony from a member of your church.]', 'role' => ''], range(1, 3)),
        ], $anim];

        $faq = ['faq', 'list', [
            'title' => 'New here?',
            'items' => [
                ['q' => 'What should I wear?', 'a' => '[Your answer, e.g. Come as you are. Most people wear smart casual.]'],
                ['q' => 'Do you have a children’s church?', 'a' => '[Your answer, e.g. Yes. Children from 3 to 12 have their own service during the 10:30 AM meeting.]'],
                ['q' => 'How long is the service?', 'a' => '[Your answer, e.g. About 2 hours.]'],
            ],
        ], $anim];

        $visit = ['contact', 'visit', [
            'title' => 'Plan your visit.',
            'buttonLabel' => 'Get directions',
            'note' => '',
        ], $anim];

        return [
            ['key' => 'home', 'slug' => '', 'title' => 'Home', 'sections' => [$hero, $times, $welcome, $sermons, $groups, $events, $give, $prayer, $stories, $faq, $visit]],
            ['key' => 'about', 'slug' => 'about', 'title' => 'About', 'sections' => [$welcome, $stories, $faq]],
            ['key' => 'messages', 'slug' => 'sermons', 'title' => 'Sermons', 'sections' => [$sermons]],
            ['key' => 'groups', 'slug' => 'groups', 'title' => 'Groups', 'sections' => [$groups]],
            ['key' => 'events', 'slug' => 'events', 'title' => 'Events', 'sections' => [$events, $times]],
            ['key' => 'give', 'slug' => 'give', 'title' => 'Give', 'sections' => [$give, $faq]],
            ['key' => 'visit', 'slug' => 'visit', 'title' => 'Visit', 'sections' => [$times, $visit, $prayer]],
        ];
    }

    /**
     * Haven: a warm, traditional church website. It has the same parts and fields as Grace, with its own wording.
     * Seven pages.
     */
    private static function forHaven(): array
    {
        $words = [
            'hero' => ['eyebrow' => '[Church name] · [City]', 'headlineStart' => 'Come, rest and', 'headlineEnd' => 'worship.', 'intro' => '[A short, gentle welcome, e.g. A church family rooted in the Word, open to everyone.]', 'primaryLabel' => 'Plan your visit', 'secondaryLabel' => 'Watch a sermon'],
            'about' => ['eyebrow' => 'WELCOME', 'title' => 'A home for your faith.', 'text' => '[Two or three lines about your church, its history and what people can expect when they visit.]'],
            'sermons' => ['title' => 'Recent messages', 'intro' => 'Listen again, or catch up on a Sunday you missed.'],
            'ministries' => ['title' => 'Ways to belong', 'intro' => 'Find a group to grow and serve with.'],
            'events' => ['title' => 'On the calendar', 'intro' => 'Gatherings, services and special days.'],
            'give' => ['title' => 'Give with thanks.', 'text' => 'Your gifts keep the church open and care for those in need.'],
            'booking' => ['title' => 'Let us pray with you.', 'intro' => '[Share your request. Our prayer team will pray with you. It stays private.]'],
            'reviews' => ['title' => 'Stories of faith'],
            'faq' => ['title' => 'Before you visit'],
            'contact' => ['title' => 'Find us.'],
        ];

        // Same pages, parts and fields as Grace; only some starter words change.
        return array_map(function (array $page) use ($words) {
            $page['sections'] = array_map(function (array $section) use ($words) {
                [$type, $variant, $content, $settings] = $section;
                $content = array_merge($content, $words[$type] ?? []);

                return [$type, $variant, $content, $settings];
            }, $page['sections']);

            return $page;
        }, self::forGrace());
    }

    /** Aura: a glassy, glowing website for trades and services, with a problem picker that leads to the quote form. Seven pages. */
    private static function forAura(): array
    {
        $anim = ['animations' => true];

        $hero = ['hero', 'aurora', [
            'badge' => 'Taking jobs this week in [City]',
            'headlineStart' => 'Done right.',
            'headlineEnd' => 'Done today.',
            'intro' => '[What you do and who for, e.g. Repairs, installs and servicing for homes and offices. Price agreed first.]',
            'primaryLabel' => 'Get a free quote',
            'secondaryLabel' => 'Message us',
            'trustLabel' => 'Verified on Rezlify',
            'pickerTitle' => 'What do you need?',
            'pickerButton' => 'Get a price for this',
            'items' => [
                ['name' => 'Something is broken', 'text' => '[Often a simple fix. We check it and send the price first.]'],
                ['name' => 'Not working well', 'text' => '[Usually a worn part or a build-up. A quick fix in most cases.]'],
                ['name' => 'Regular servicing', 'text' => '[Regular care keeps bills low and things lasting.]'],
                ['name' => 'New install', 'text' => '[We size it for your place and fit it neatly.]'],
            ],
        ], $anim];

        $services = ['pricing', 'cards', [
            'title' => 'What we do',
            'intro' => 'Every job gets a price before we start.',
            'buttonLabel' => 'All services',
            'items' => [
                ['name' => '[Service one]', 'text' => '[One line on what this includes.]', 'price' => ''],
                ['name' => '[Service two]', 'text' => '[One line on what this includes.]', 'price' => ''],
                ['name' => '[Service three]', 'text' => '[One line on what this includes.]', 'price' => ''],
                ['name' => '[Service four]', 'text' => '[One line on what this includes.]', 'price' => ''],
            ],
        ], $anim];

        $about = ['about', 'statement', [
            'text' => 'A small team in [your city]. Price before we start. On time. Tested before we leave.',
            'items' => [
                ['value' => '[9]', 'label' => 'years in business'],
                ['value' => '[700]+', 'label' => 'jobs done'],
                ['value' => '[4.9]★', 'label' => 'on Rezlify'],
            ],
        ], $anim];

        $steps = ['steps', 'cards', [
            'title' => 'Sorted in three steps',
            'items' => [
                ['title' => 'Tell us the problem', 'text' => 'Pick it above or send a message. A photo helps.'],
                ['title' => 'Agree price and day', 'text' => 'We send a price, or check first if needed.'],
                ['title' => 'Pay when it is done', 'text' => 'Pay through Rezlify, released after you confirm.'],
            ],
        ], $anim];

        $work = ['gallery', 'work', [
            'title' => 'Recent work',
            'buttonLabel' => 'See all',
            'items' => array_map(fn ($n) => ['title' => '[What you did]', 'place' => '[Area]', 'photo' => ''], range(1, 3)),
        ], $anim];

        $reviews = ['reviews', 'cards', [
            'title' => 'What people say',
            'badge' => 'Verified Rezlify reviews',
            'intro' => 'Shows only after you have real reviews.',
            'items' => array_map(fn ($n) => ['name' => '[Customer name]', 'text' => '[A real review from one of your Rezlify customers shows here, in their own words.]', 'role' => '[Area]'], range(1, 3)),
        ], $anim];

        $faq = ['faq', 'list', [
            'title' => 'Good to know',
            'items' => [
                ['q' => 'Do you charge to come and check?', 'a' => '[Your answer, e.g. whether you charge a visit fee and if it is removed from the final price.]'],
                ['q' => 'How soon can you come?', 'a' => '[Your usual waiting time.]'],
                ['q' => 'How do I pay?', 'a' => 'Through Rezlify. Your money is held safely and released after you confirm the work.'],
            ],
        ], $anim];

        $quote = ['booking', 'quote', [
            'title' => 'Let us fix it.',
            'intro' => 'We reply with a price. No account needed.',
            'buttonLabel' => 'Send request',
            'thanks' => 'Thank you. We will reply with a price shortly.',
            'note' => 'No account needed.',
        ], $anim];

        $contact = ['contact', 'find', [
            'title' => 'Find us.',
            'buttonLabel' => 'Get directions',
            'note' => '',
        ], $anim];

        return [
            ['key' => 'home', 'slug' => '', 'title' => 'Home', 'sections' => [$hero, $services, $about, $steps, $work, $reviews, $faq, $quote]],
            ['key' => 'services', 'slug' => 'services', 'title' => 'Services', 'sections' => [$services, $steps, $faq]],
            ['key' => 'work', 'slug' => 'work', 'title' => 'Our work', 'sections' => [$work, $reviews]],
            ['key' => 'about', 'slug' => 'about', 'title' => 'About', 'sections' => [$about, $steps]],
            ['key' => 'reviews', 'slug' => 'reviews', 'title' => 'Reviews', 'sections' => [$reviews]],
            ['key' => 'quote', 'slug' => 'quote', 'title' => 'Get a quote', 'sections' => [$quote, $faq]],
            ['key' => 'contact', 'slug' => 'contact', 'title' => 'Contact', 'sections' => [$contact, $quote]],
        ];
    }

    /** Lens: a simple, editorial website for photographers: full-screen photos, a lit-up statement, a list of what you shoot with hover photos, a filterable grid, packages and open dates. Seven pages. */
    private static function forLens(): array
    {
        $anim = ['animations' => true];

        $hero = ['hero', 'reel', [
            'badge' => 'Booking [Month Year]',
            'headlineStart' => 'Light,',
            'headlineEnd' => 'held still.',
            'intro' => '[What you shoot and who for, e.g. Weddings, portraits and events, photographed honestly and delivered fast.]',
            'primaryLabel' => 'Book a shoot',
            'secondaryLabel' => 'See the work',
            'place' => '[City] · Available worldwide',
            'photos' => [],
        ], $anim];

        $ticker = ['text', 'ticker', [
            'items' => array_map(fn ($w) => ['word' => $w], ['Weddings', 'Portraits', 'Events', 'Brands', 'Families', 'Newborns']),
        ], ['animations' => true, 'marquee' => true]];

        $kinds = ['Weddings', 'Portraits', 'Events', 'Brands'];
        $work = ['gallery', 'work', [
            'eyebrow' => 'Selected work',
            'title' => 'Frames we love',
            'buttonLabel' => 'See all work',
            'items' => array_map(fn ($n) => ['title' => '[Photo title]', 'category' => $kinds[($n - 1) % 4], 'photo' => ''], range(1, 8)),
        ], $anim];

        $strip = ['gallery', 'strip', [
            'eyebrow' => 'Contact sheet',
            'title' => 'The latest rolls',
            'items' => array_map(fn ($n) => ['title' => '[Photo title]', 'category' => $kinds[($n - 1) % 4], 'photo' => ''], range(1, 6)),
        ], ['animations' => true, 'marquee' => true]];

        $numbers = [
            ['value' => '[9]', 'label' => 'years behind the lens'],
            ['value' => '[300]+', 'label' => 'shoots delivered'],
            ['value' => '[48]h', 'label' => 'for your first sneak peek'],
        ];
        $statement = ['about', 'statement', [
            'eyebrow' => 'Hello',
            'text' => 'I photograph *real moments*, weddings, portraits and events, with a calm eye and an honest *style*. [Edit these words to tell people who you are.]',
            'items' => $numbers,
        ], $anim];

        $about = ['about', 'portrait', [
            'eyebrow' => 'Behind the lens',
            'caption' => '[Your name]',
            'text' => '[A few honest lines about you: how you started, how you shoot, and what it feels like to be in front of your camera.]',
            'items' => $numbers,
        ], $anim];

        $shoot = ['pricing', 'list', [
            'eyebrow' => 'Services',
            'title' => 'What I shoot',
            'intro' => 'Hover a row to see a frame. Tap one to book it.',
            'buttonLabel' => 'See all work',
            'items' => [
                ['name' => 'Weddings', 'text' => 'Full-day stories, told honestly.', 'price' => '[From ₦250,000]', 'photo' => ''],
                ['name' => 'Portraits', 'text' => 'Relaxed, guided, never stiff.', 'price' => '[From ₦60,000]', 'photo' => ''],
                ['name' => 'Events', 'text' => 'Birthdays, launches and parties.', 'price' => '[From ₦120,000]', 'photo' => ''],
                ['name' => 'Brands', 'text' => 'Product and team photos that sell.', 'price' => '[From ₦150,000]', 'photo' => ''],
            ],
        ], $anim];

        $packages = ['pricing', 'cards', [
            'eyebrow' => 'Packages',
            'title' => 'Ways to work together',
            'intro' => 'Every package is a starting point. Tell us what you need.',
            'badge' => 'Most booked',
            'buttonLabel' => 'Book this',
            'items' => [
                ['name' => 'Essential', 'price' => '[From ₦100,000]', 'text' => "[1 hour shoot]\n[20 edited photos]\n[Online gallery to download]"],
                ['name' => 'Signature', 'price' => '[From ₦250,000]', 'text' => "[Half-day shoot]\n[60 edited photos]\n[Sneak peek in 48 hours]\n[Online gallery and prints]"],
                ['name' => 'Full story', 'price' => '[From ₦500,000]', 'text' => "[Full-day coverage]\n[150 edited photos]\n[Second photographer]\n[Printed album]"],
            ],
        ], $anim];

        $steps = ['steps', 'cards', [
            'eyebrow' => 'How it works',
            'title' => 'From hello to gallery',
            'items' => [
                ['title' => 'Say hello', 'text' => 'Send your date, place and what you have in mind.'],
                ['title' => 'Plan it', 'text' => 'We agree the look, the timing and the package.'],
                ['title' => 'Shoot', 'text' => 'Relaxed, guided and never stiff. You just show up.'],
                ['title' => 'Receive', 'text' => 'A sneak peek in days, the full gallery soon after.'],
            ],
        ], $anim];

        $team = ['team', 'cards', [
            'eyebrow' => 'The team',
            'title' => 'The people behind the lens',
            'items' => [
                ['name' => '[Your name]', 'role' => 'Lead photographer', 'text' => '[One line about you.]', 'photo' => ''],
                ['name' => '[Name]', 'role' => 'Second shooter', 'text' => '[One line about them.]', 'photo' => ''],
                ['name' => '[Name]', 'role' => 'Editor', 'text' => '[One line about them.]', 'photo' => ''],
            ],
        ], $anim];

        $reviews = ['reviews', 'cards', [
            'badge' => 'Kind words',
            'title' => 'Kind words',
            'intro' => 'Shows only after you have real reviews.',
            'items' => array_map(fn ($n) => ['name' => '[Client name]', 'text' => '[A real review from one of your Rezlify clients shows here, in their own words.]', 'role' => '[Kind of shoot]'], range(1, 3)),
        ], $anim];

        $faq = ['faq', 'list', [
            'title' => 'Good to know',
            'items' => [
                ['q' => 'How do I book my date?', 'a' => '[Your answer, e.g. send an enquiry, we confirm the date, and a deposit holds it.]'],
                ['q' => 'When do I get my photos?', 'a' => '[Your delivery time, e.g. a sneak peek in 48 hours and the full gallery in two weeks.]'],
                ['q' => 'Do you travel?', 'a' => '[Where you shoot and any travel costs.]'],
                ['q' => 'Can I get prints and albums?', 'a' => '[Your answer.]'],
            ],
        ], $anim];

        $book = ['booking', 'enquiry', [
            'eyebrow' => 'Book a shoot',
            'title' => "Let's make something.",
            'intro' => 'Tell us the date, the place and what you have in mind. We reply the same day.',
            'datesTitle' => 'Open dates',
            'buttonLabel' => 'Send enquiry',
            'thanks' => 'Thank you. We will reply shortly to confirm your date.',
            'note' => 'No payment needed to ask.',
            'items' => [
                ['name' => '[Sat 12 Apr]', 'text' => 'Open'],
                ['name' => '[Sun 20 Apr]', 'text' => 'Booked'],
                ['name' => '[Sat 3 May]', 'text' => 'Open'],
                ['name' => '[Sat 17 May]', 'text' => 'Open'],
            ],
        ], $anim];

        $contact = ['contact', 'find', [
            'title' => 'Come say hello.',
            'buttonLabel' => 'Get directions',
            'note' => '',
        ], $anim];

        return [
            ['key' => 'home', 'slug' => '', 'title' => 'Home', 'sections' => [$hero, $statement, $work, $shoot, $about, $reviews, $faq, $book]],
            ['key' => 'portfolio', 'slug' => 'portfolio', 'title' => 'Portfolio', 'sections' => [$work, $strip]],
            ['key' => 'packages', 'slug' => 'packages', 'title' => 'Packages', 'sections' => [$packages, $steps, $faq]],
            ['key' => 'about', 'slug' => 'about', 'title' => 'About', 'sections' => [$about, $team]],
            ['key' => 'reviews', 'slug' => 'reviews', 'title' => 'Reviews', 'sections' => [$reviews]],
            ['key' => 'book', 'slug' => 'book', 'title' => 'Book a shoot', 'sections' => [$book, $faq]],
            ['key' => 'contact', 'slug' => 'contact', 'title' => 'Contact', 'sections' => [$contact, $book]],
        ];
    }

    /** Shiloh: a lively church website with a countdown and weekly programs. Seven pages. */
    private static function forShiloh(): array
    {
        $anim = ['animations' => true];

        $hero = ['hero', 'live', [
            'badge' => 'Live every Sunday',
            'title' => 'Join us this Sunday.',
            'intro' => '[A short, warm welcome, e.g. Worship, the Word and a family that is glad you came.]',
            'serviceDay' => 'Sunday',
            'serviceTime' => '10:30 AM',
            'remindLabel' => 'Remind me',
            'streamBadge' => 'Live',
            'streamKicker' => 'SUNDAY CELEBRATION',
            'streamTitle' => '[This week’s message title]',
            'streamUrl' => '',
            'watchLabel' => 'Watch now',
            'visitLabel' => 'Visit in person',
        ], $anim];

        $programs = ['services', 'tabs', [
            'title' => 'Every week, together',
            'intro' => 'Choose a day to see what happens.',
            'buttonLabel' => 'Plan your visit',
            'items' => [
                ['day' => 'Sunday', 'name' => 'Sunday Celebration', 'time' => '10:30 AM', 'text' => '[What happens at this meeting and who it is for.]', 'photo' => ''],
                ['day' => 'Wednesday', 'name' => 'Midweek Bible Study', 'time' => '5:30 PM', 'text' => '[What happens at this meeting and who it is for.]', 'photo' => ''],
                ['day' => 'Friday', 'name' => 'Prayer Meeting', 'time' => '6:00 AM', 'text' => '[What happens at this meeting and who it is for.]', 'photo' => ''],
            ],
        ], $anim];

        $beliefs = ['faq', 'numbered', [
            'title' => 'What we believe',
            'items' => [
                ['q' => 'The Bible', 'a' => '[A short line on what your church believes about the Bible.]'],
                ['q' => 'Jesus Christ', 'a' => '[A short line on what your church believes about Jesus.]'],
                ['q' => 'The Holy Spirit', 'a' => '[A short line on what your church believes about the Holy Spirit.]'],
                ['q' => 'The Church', 'a' => '[A short line on what your church believes about the church.]'],
            ],
        ], $anim];

        $leaders = ['team', 'cards', [
            'title' => 'Our leaders',
            'intro' => 'People who love you and serve alongside you.',
            'items' => [
                ['name' => '[Pastor name]', 'role' => 'Senior Pastor', 'text' => '[One line about them.]', 'photo' => ''],
                ['name' => '[Pastor name]', 'role' => 'Associate Pastor', 'text' => '[One line about them.]', 'photo' => ''],
                ['name' => '[Leader name]', 'role' => 'Youth Pastor', 'text' => '[One line about them.]', 'photo' => ''],
            ],
        ], $anim];

        $life = ['gallery', 'mosaic', ['title' => 'Life at church', 'intro' => 'A few moments from our community.'], $anim];

        $series = ['sermons', 'tiles', [
            'title' => 'Sermon series',
            'intro' => 'Catch up on any message.',
            'items' => array_map(fn ($n) => ['title' => '[Series title]', 'count' => '[6] messages', 'link' => '', 'photo' => ''], range(1, 4)),
        ], $anim];

        $give = ['give', 'amounts', [
            'title' => 'Give with a glad heart.',
            'text' => 'Your gift keeps our doors open and helps people in need.',
            'amounts' => '5,000, 10,000, 25,000, 50,000',
            'primaryLabel' => 'Give now',
            'giveLink' => '',
            'note' => 'Tithe, offering or project. No account needed.',
        ], $anim];

        $stories = ['reviews', 'cards', [
            'title' => 'Stories of grace',
            'items' => array_map(fn ($n) => ['name' => '[Member name]', 'text' => '[A short testimony from a member of your church.]', 'role' => ''], range(1, 4)),
        ], $anim];

        $connect = ['booking', 'connect', [
            'title' => 'I’m new here.',
            'intro' => '[Tell us a little about you and our welcome team will reach out.]',
            'buttonLabel' => 'Connect with us',
            'thanks' => 'Thank you. Someone from our welcome team will be in touch.',
            'note' => 'No account needed.',
        ], $anim];

        $know = ['faq', 'list', [
            'title' => 'Good to know',
            'items' => [
                ['q' => 'What should I wear?', 'a' => '[Your answer, e.g. Come as you are.]'],
                ['q' => 'Is there something for my children?', 'a' => '[Your answer, e.g. Yes. Children from 3 to 12 have their own service.]'],
                ['q' => 'How long is the service?', 'a' => '[Your answer, e.g. About 2 hours.]'],
            ],
        ], $anim];

        $events = ['events', 'list', [
            'title' => 'Coming up',
            'intro' => 'See what is happening at church.',
            'items' => array_map(fn ($n) => ['day' => '[12]', 'month' => '[DEC]', 'name' => '[Event name]', 'time' => '[6:00 PM]', 'place' => '[Main auditorium]'], range(1, 3)),
        ], $anim];

        $visit = ['contact', 'visit', [
            'title' => 'Come and see.',
            'buttonLabel' => 'Get directions',
            'note' => '',
        ], $anim];

        return [
            ['key' => 'home', 'slug' => '', 'title' => 'Home', 'sections' => [$hero, $programs, $beliefs, $leaders, $life, $series, $give, $stories, $connect, $know, $visit]],
            ['key' => 'about', 'slug' => 'about', 'title' => 'About', 'sections' => [$beliefs, $leaders, $life]],
            ['key' => 'programs', 'slug' => 'programs', 'title' => 'Programs', 'sections' => [$programs, $events]],
            ['key' => 'messages', 'slug' => 'messages', 'title' => 'Messages', 'sections' => [$series]],
            ['key' => 'give', 'slug' => 'give', 'title' => 'Give', 'sections' => [$give, $know]],
            ['key' => 'connect', 'slug' => 'connect', 'title' => 'Connect', 'sections' => [$connect, $stories]],
            ['key' => 'visit', 'slug' => 'visit', 'title' => 'Visit', 'sections' => [$programs, $visit, $know]],
        ];
    }

    /** Volt: a bold, modern website for trades and services. Seven pages. */
    private static function forVolt(): array
    {
        $anim = ['animations' => true];

        $hero = ['hero', 'glow', [
            'badge' => 'Taking jobs this week in [City]',
            'title' => 'Work that just works.',
            'intro' => '[What you do and who for, e.g. Repairs, installs and servicing for homes and businesses. Clear prices, on-time visits, work we stand behind.]',
            'primaryLabel' => 'Get a free quote',
            'secondaryLabel' => 'Message us',
            'trustLabel' => 'Verified on Rezlify',
            'priceTitle' => 'Price agreed first',
            'priceText' => 'Then pay safely through Rezlify',
        ], $anim];

        $ticker = ['text', 'ticker', ['items' => array_map(fn ($w) => ['word' => $w], ['[Service one]', '[Service two]', '[Service three]', '[Service four]', '[Service five]', '[Service six]'])], ['marquee' => true]];

        $services = ['pricing', 'cards', [
            'title' => 'What we do',
            'buttonLabel' => 'All services',
            'items' => [
                ['name' => '[Service one]', 'text' => '[One line on what this includes.]', 'price' => ''],
                ['name' => '[Service two]', 'text' => '[One line on what this includes.]', 'price' => ''],
                ['name' => '[Service three]', 'text' => '[One line on what this includes.]', 'price' => ''],
                ['name' => '[Service four]', 'text' => '[One line on what this includes.]', 'price' => ''],
            ],
        ], $anim];

        $about = ['about', 'split', [
            'eyebrow' => 'About us',
            'text' => 'We are a small team in [your city]. We tell you the price before we start, turn up on the day we promise and check every job before we leave.',
            'buttonLabel' => 'More about us',
        ], $anim];

        $steps = ['steps', 'cards', [
            'title' => 'From problem to fixed in three steps',
            'intro' => 'No surprises about the price, the day or who is coming.',
            'items' => [
                ['title' => 'Tell us what you need', 'text' => 'Send the form or a message. A photo helps us price it faster.'],
                ['title' => 'Agree price and day', 'text' => 'We send a price, or visit first if needed. You pick the day.'],
                ['title' => 'Pay when it is done', 'text' => 'Pay through Rezlify. The money is released after you confirm.'],
            ],
        ], $anim];

        $work = ['gallery', 'work', [
            'title' => 'Recent work',
            'buttonLabel' => 'See all',
            'items' => array_map(fn ($n) => ['title' => '[What you did]', 'place' => '[Area]', 'photo' => ''], range(1, 3)),
        ], $anim];

        $reviews = ['reviews', 'cards', [
            'title' => 'What customers say',
            'badge' => 'Verified Rezlify reviews',
            'items' => array_map(fn ($n) => ['name' => '[Customer name]', 'text' => '[A short, honest review from a real customer, in their own words.]', 'role' => '[Area]'], range(1, 3)),
        ], $anim];

        $faq = ['faq', 'list', [
            'title' => 'Questions people ask',
            'items' => [
                ['q' => 'Do you charge to come and look?', 'a' => '[Your answer, e.g. whether you charge a visit fee and if it comes off the final price.]'],
                ['q' => 'How soon can you come?', 'a' => '[Your usual waiting time.]'],
                ['q' => 'How do I pay?', 'a' => 'Through Rezlify. Your money is held safely and released after you confirm the work.'],
                ['q' => 'Do you bring the materials?', 'a' => '[Your answer.]'],
            ],
        ], $anim];

        $quote = ['booking', 'quote', [
            'title' => 'Tell us what you need.',
            'intro' => 'We reply with a price. No account needed.',
            'buttonLabel' => 'Send request',
            'thanks' => 'Thank you. We will reply with a price shortly.',
            'note' => 'No account needed.',
        ], $anim];

        $contact = ['contact', 'find', [
            'title' => 'Find us.',
            'buttonLabel' => 'Get directions',
            'note' => '',
        ], $anim];

        return [
            ['key' => 'home', 'slug' => '', 'title' => 'Home', 'sections' => [$hero, $ticker, $services, $about, $steps, $work, $reviews, $faq, $quote]],
            ['key' => 'services', 'slug' => 'services', 'title' => 'Services', 'sections' => [$services, $steps, $faq]],
            ['key' => 'work', 'slug' => 'work', 'title' => 'Our work', 'sections' => [$work, $reviews]],
            ['key' => 'about', 'slug' => 'about', 'title' => 'About', 'sections' => [$about, $steps]],
            ['key' => 'reviews', 'slug' => 'reviews', 'title' => 'Reviews', 'sections' => [$reviews]],
            ['key' => 'quote', 'slug' => 'quote', 'title' => 'Get a quote', 'sections' => [$quote, $faq]],
            ['key' => 'contact', 'slug' => 'contact', 'title' => 'Contact', 'sections' => [$contact, $quote]],
        ];
    }

    /** Studio: a clean website for people who sell their time and skill. Seven pages, with a booking form. */
    private static function forStudio(): array
    {
        $anim = ['animations' => true];

        $hero = ['hero', 'split', [
            'eyebrow' => '[Business name] · [City]',
            'headline' => 'Quality service you can trust.',
            'intro' => '[One or two sentences on what you do and who it is for, e.g. Hair, nails and skin care for busy women in Akure. Friendly, on time, every time.]',
            'primaryLabel' => 'Book now',
            'secondaryLabel' => 'See our prices',
        ], $anim];

        $trust = ['stats', 'strip', ['items' => [
            ['icon' => 'award', 'value' => '[5+ years]', 'label' => 'Doing this every day'],
            ['icon' => 'clock', 'value' => 'On time', 'label' => 'We respect your time'],
            ['icon' => 'check', 'value' => 'Fair prices', 'label' => 'Clear prices, no surprises'],
            ['icon' => 'bolt', 'value' => 'Reply fast', 'label' => 'We answer on WhatsApp'],
        ]], $anim];

        $services = ['pricing', 'list', [
            'title' => 'What we do',
            'intro' => 'Tap Book now on any service and we will fix a time.',
            'items' => [
                ['name' => '[Service one]', 'text' => '[A short line on what is included.]', 'price' => '[₦5,000]'],
                ['name' => '[Service two]', 'text' => '[A short line on what is included.]', 'price' => '[₦8,000]'],
                ['name' => '[Service three]', 'text' => '[A short line on what is included.]', 'price' => '[₦12,000]'],
                ['name' => '[Service four]', 'text' => '[A short line on what is included.]', 'price' => '[From ₦15,000]'],
            ],
        ], $anim];

        $story = ['about', 'split', [
            'title' => 'About us',
            'text' => "[Tell people who you are and how you started. Two or three short sentences are enough.]\n\n[Then say what makes your work different, e.g. trained experts, clean tools, or a free repeat visit if you are not happy.]",
        ], $anim];

        $statement = ['about', 'statement', [
            'before' => 'We care about ',
            'highlight' => '[what you are proud of]',
            'after' => '. [Add one sentence on what every client can count on.]',
        ], $anim];

        $team = ['team', 'cards', [
            'title' => 'Meet the team',
            'intro' => 'The people you will be talking to.',
            'items' => array_map(fn ($n) => ['name' => '[Name]', 'role' => '[What they do]', 'text' => '[One friendly line about them.]'], range(1, 3)),
        ], $anim];

        $steps = ['steps', 'cards', [
            'title' => 'How it works',
            'items' => [
                ['icon' => 'chat', 'title' => 'Send a message', 'text' => 'Tell us what you need and when. It takes one minute.'],
                ['icon' => 'phone', 'title' => 'We call you', 'text' => 'We confirm the time and the price with you.'],
                ['icon' => 'sparkle', 'title' => 'We do the work', 'text' => '[Describe where it happens, e.g. at our studio, or we come to you.]'],
                ['icon' => 'smile', 'title' => 'You are happy', 'text' => 'Not happy? Tell us and we will make it right.'],
            ],
        ], $anim];

        $reviews = ['reviews', 'cards', [
            'title' => 'What clients say',
            'intro' => 'Real words from people we have served.',
            'items' => array_map(fn ($n) => ['name' => '[Client name]', 'text' => '[A short, honest review from a real client.]', 'role' => '[City]'], range(1, 3)),
        ], $anim];

        $gallery = ['gallery', 'grid', ['title' => 'Our work', 'intro' => '[@yourbusiness]'], $anim];

        $faq = ['faq', 'list', [
            'title' => 'Good to know',
            'items' => [
                ['q' => 'How do I book?', 'a' => 'Fill in the form on this page. We will call you to confirm the time.'],
                ['q' => 'Do I pay before the work?', 'a' => '[Your answer, e.g. You pay after the work. For bigger jobs we ask for a small deposit.]'],
                ['q' => 'What if I need to change my time?', 'a' => '[Your answer, e.g. Just tell us a day before and we will move it.]'],
            ],
        ], $anim];

        $booking = ['booking', 'form', [
            'title' => 'Book or ask us anything',
            'intro' => 'Fill this in and we will call you soon.',
            'buttonLabel' => 'Send',
            'thanks' => 'Thank you! We will call you soon.',
            'services' => "[Service one]\n[Service two]\n[Service three]",
        ], $anim];

        $contact = ['contact', 'find', ['title' => 'Find us', 'buttonLabel' => 'Chat with us', 'note' => 'We usually reply within the hour.'], $anim];

        return [
            ['key' => 'home', 'slug' => '', 'title' => 'Home', 'sections' => [$hero, $trust, $services, $story, $steps, $reviews, $booking]],
            ['key' => 'services', 'slug' => 'services', 'title' => 'Services', 'sections' => [$services, $steps, $faq]],
            ['key' => 'about', 'slug' => 'about', 'title' => 'About', 'sections' => [$story, $statement, $trust]],
            ['key' => 'team', 'slug' => 'team', 'title' => 'Team', 'sections' => [$team, $statement]],
            ['key' => 'gallery', 'slug' => 'gallery', 'title' => 'Gallery', 'sections' => [$gallery, $reviews]],
            ['key' => 'reviews', 'slug' => 'reviews', 'title' => 'Reviews', 'sections' => [$reviews, $booking]],
            ['key' => 'book', 'slug' => 'book', 'title' => 'Book', 'sections' => [$booking, $contact, $faq]],
        ];
    }

    /** Feast: a warm website for restaurants, bakeries and caterers. Seven pages, with a menu and a reservation or order form. */
    private static function forFeast(): array
    {
        $anim = ['animations' => true];

        $hero = ['hero', 'split', [
            'eyebrow' => '[Restaurant name] · [City]',
            'headline' => 'Good food, made fresh for you.',
            'intro' => '[One or two sentences on your food and your place, e.g. Home-cooked Nigerian meals, jollof, soups and grills, served hot every day.]',
            'primaryLabel' => 'Reserve a table',
            'secondaryLabel' => 'See the menu',
        ], $anim];

        $trust = ['stats', 'strip', ['items' => [
            ['icon' => 'leaf', 'value' => 'Made fresh', 'label' => 'Cooked daily, never reheated'],
            ['icon' => 'clock', 'value' => '[Open daily]', 'label' => '[Your opening times]'],
            ['icon' => 'truck', 'value' => 'Order ahead', 'label' => 'Pickup or delivery, ask us'],
            ['icon' => 'heart', 'value' => 'Cooked with love', 'label' => '[Your signature touch]'],
        ]], $anim];

        $favourites = ['menu', 'list', [
            'title' => 'Our favourites',
            'intro' => 'The dishes people come back for.',
            'orderLabel' => 'Order',
            'items' => [
                ['group' => '', 'name' => '[Signature dish]', 'text' => '[What is in it, in a few words.]', 'price' => '[₦3,500]', 'photo' => ''],
                ['group' => '', 'name' => '[Second favourite]', 'text' => '[What is in it, in a few words.]', 'price' => '[₦4,000]', 'photo' => ''],
                ['group' => '', 'name' => '[Third favourite]', 'text' => '[What is in it, in a few words.]', 'price' => '[₦2,500]', 'photo' => ''],
                ['group' => '', 'name' => '[Fourth favourite]', 'text' => '[What is in it, in a few words.]', 'price' => '[₦1,500]', 'photo' => ''],
            ],
        ], $anim];

        $dish = fn (string $group, string $n) => ['group' => $group, 'name' => "[{$n}]", 'text' => '[What is in it, in a few words.]', 'price' => '[₦3,000]', 'photo' => ''];

        $menu = ['menu', 'list', [
            'title' => 'The menu',
            'intro' => 'Prices are in naira. Ask us about anything not listed.',
            'orderLabel' => 'Order',
            'items' => [
                $dish('Starters', 'Starter one'), $dish('Starters', 'Starter two'),
                $dish('Mains', 'Main one'), $dish('Mains', 'Main two'), $dish('Mains', 'Main three'),
                $dish('Drinks', 'Drink one'), $dish('Drinks', 'Drink two'),
                $dish('Desserts', 'Dessert one'), $dish('Desserts', 'Dessert two'),
            ],
        ], $anim];

        $story = ['about', 'split', [
            'title' => 'Our story',
            'text' => "[Tell guests who you are and how the kitchen started. Two or three short sentences are enough.]\n\n[Then say what makes your food special, e.g. family recipes, ingredients from the local market, or a chef trained abroad.]",
        ], $anim];

        $statement = ['about', 'statement', [
            'before' => 'We cook ',
            'highlight' => '[what you are known for]',
            'after' => '. [Add one sentence on what every guest can count on.]',
        ], $anim];

        $steps = ['steps', 'cards', [
            'title' => 'How to order',
            'items' => [
                ['icon' => 'book', 'title' => 'Pick from the menu', 'text' => 'Choose what you would like, or ask us for today\'s special.'],
                ['icon' => 'chat', 'title' => 'Send us a message', 'text' => 'Use the form on this site. It takes one minute.'],
                ['icon' => 'phone', 'title' => 'We confirm', 'text' => 'We call you to confirm the time, the price and the details.'],
                ['icon' => 'smile', 'title' => 'Enjoy', 'text' => '[Come and eat with us, or we bring it to you.]'],
            ],
        ], $anim];

        $reviews = ['reviews', 'cards', [
            'title' => 'What guests say',
            'intro' => 'Kind words from people who have eaten with us.',
            'items' => array_map(fn ($n) => ['name' => '[Guest name]', 'text' => '[A short, honest review from a real guest.]', 'role' => '[City]'], range(1, 3)),
        ], $anim];

        $gallery = ['gallery', 'grid', ['title' => 'From our kitchen', 'intro' => '[@yourrestaurant]'], $anim];

        $faq = ['faq', 'list', [
            'title' => 'Good to know',
            'items' => [
                ['q' => 'Do I need to reserve?', 'a' => '[Your answer, e.g. Walk-ins are welcome. For groups of 6 or more, please reserve a day ahead.]'],
                ['q' => 'Do you deliver?', 'a' => '[Your answer, e.g. Yes, within Akure. Delivery cost depends on your area.]'],
                ['q' => 'Can you cater my event?', 'a' => '[Your answer, e.g. Yes. Tell us the date and number of guests and we will send a price.]'],
            ],
        ], $anim];

        $booking = ['booking', 'form', [
            'title' => 'Reserve a table or place an order',
            'intro' => 'Fill this in and we will call you to confirm.',
            'buttonLabel' => 'Send',
            'thanks' => 'Thank you! We will call you to confirm.',
            'services' => "Reserve a table\nOrder for pickup\nOrder for delivery\nCatering or event",
        ], $anim];

        $contact = ['contact', 'find', ['title' => 'Find us', 'buttonLabel' => 'Chat with us', 'note' => 'We usually reply within the hour.'], $anim];

        $cta = ['cta', 'band', ['title' => 'Hungry yet?', 'text' => 'Reserve a table or place an order in one minute.', 'buttonLabel' => 'Reserve a table'], $anim];

        return [
            ['key' => 'home', 'slug' => '', 'title' => 'Home', 'sections' => [$hero, $trust, $favourites, $story, $steps, $reviews, $cta]],
            ['key' => 'menu', 'slug' => 'menu', 'title' => 'Menu', 'sections' => [$menu, $cta]],
            ['key' => 'about', 'slug' => 'about', 'title' => 'About', 'sections' => [$story, $statement, $trust]],
            ['key' => 'gallery', 'slug' => 'gallery', 'title' => 'Gallery', 'sections' => [$gallery, $reviews]],
            ['key' => 'reviews', 'slug' => 'reviews', 'title' => 'Reviews', 'sections' => [$reviews, $cta]],
            ['key' => 'book', 'slug' => 'reserve', 'title' => 'Reserve', 'sections' => [$booking, $steps, $faq]],
            ['key' => 'contact', 'slug' => 'contact', 'title' => 'Contact', 'sections' => [$contact, $faq]],
            self::shopPage('Order online', 'Order online', 'Pick what you like and place your order. We confirm it by phone.', $cta),
        ];
    }

    /**
     * An online shop page that starts hidden. The owner adds products, then shows the page; until then
     * visitors never see an empty shop.
     */
    private static function shopPage(string $title, string $heading, string $intro, array $cta): array
    {
        $products = ['products', 'grid', ['title' => $heading, 'intro' => $intro, 'count' => 24], ['animations' => true]];

        return ['key' => 'shop', 'slug' => 'shop', 'title' => $title, 'visible' => false, 'sections' => [$products, $cta]];
    }

    /** Muse: an editorial website for beauty and fashion. Seven pages, with a lookbook and a booking form. */
    private static function forMuse(): array
    {
        $anim = ['animations' => true];

        $hero = ['hero', 'banner', [
            'eyebrow' => '[Business name] · [City]',
            'headline' => 'Beauty and style, made for you.',
            'intro' => '[One or two sentences on what you do, e.g. Hair, makeup and custom outfits for weddings, events and everyday glam.]',
            'primaryLabel' => 'Book now',
            'secondaryLabel' => 'See the lookbook',
        ], $anim];

        $trust = ['stats', 'big', ['items' => [
            ['icon' => 'sparkle', 'value' => '[500+]', 'label' => 'Happy clients'],
            ['icon' => 'award', 'value' => '[5 years]', 'label' => 'In the business'],
            ['icon' => 'heart', 'value' => 'Made with care', 'label' => 'Every single time'],
            ['icon' => 'clock', 'value' => 'On time', 'label' => 'We respect your day'],
        ]], $anim];

        $services = ['pricing', 'cards', [
            'title' => 'Services',
            'intro' => 'Pick what you need, then book a time.',
            'items' => [
                ['name' => '[Hair styling]', 'text' => '[A short line on what is included.]', 'price' => '[From ₦8,000]'],
                ['name' => '[Makeup]', 'text' => '[A short line on what is included.]', 'price' => '[From ₦15,000]'],
                ['name' => '[Nails]', 'text' => '[A short line on what is included.]', 'price' => '[From ₦6,000]'],
                ['name' => '[Custom outfit]', 'text' => '[A short line on what is included.]', 'price' => '[From ₦25,000]'],
            ],
        ], $anim];

        $lookbook = ['gallery', 'lookbook', ['title' => 'The lookbook', 'intro' => '[@yourbusiness]'], $anim];

        $story = ['about', 'split', [
            'title' => 'About us',
            'text' => "[Tell clients who you are and how you started. Two or three short sentences are enough.]\n\n[Then say what makes your work special, e.g. trained abroad, premium products, or designs made to measure.]",
        ], $anim];

        $statement = ['about', 'statement', [
            'before' => 'We believe ',
            'highlight' => '[what you stand for]',
            'after' => '. [Add one sentence on what every client can expect.]',
        ], $anim];

        $team = ['team', 'cards', [
            'title' => 'Meet the team',
            'intro' => 'The people behind the work.',
            'items' => array_map(fn ($n) => ['name' => '[Name]', 'role' => '[What they do]', 'text' => '[One friendly line about them.]'], range(1, 3)),
        ], $anim];

        $steps = ['steps', 'list', [
            'title' => 'How booking works',
            'items' => [
                ['icon' => 'chat', 'title' => 'Tell us what you want', 'text' => 'Send a message with the service and the day you have in mind.'],
                ['icon' => 'phone', 'title' => 'We confirm', 'text' => 'We call to agree the time, the price and any deposit.'],
                ['icon' => 'sparkle', 'title' => 'We get to work', 'text' => '[Describe where it happens, e.g. at our studio, or we come to you.]'],
                ['icon' => 'smile', 'title' => 'You love it', 'text' => 'Not happy? Tell us and we will make it right.'],
            ],
        ], $anim];

        $reviews = ['reviews', 'spotlight', [
            'title' => 'Kind words',
            'intro' => 'From clients who trusted us with their look.',
            'items' => array_map(fn ($n) => ['name' => '[Client name]', 'text' => '[A short, honest review from a real client.]', 'role' => '[City]'], range(1, 3)),
        ], $anim];

        $faq = ['faq', 'list', [
            'title' => 'Good to know',
            'items' => [
                ['q' => 'Do I need to pay a deposit?', 'a' => '[Your answer, e.g. For bridal and custom outfits we ask for half upfront. Everything else is paid after.]'],
                ['q' => 'Can you come to me?', 'a' => '[Your answer, e.g. Yes, within Akure. Travel cost depends on the distance.]'],
                ['q' => 'How early should I book?', 'a' => '[Your answer, e.g. A week ahead for normal days, a month for weddings and big events.]'],
            ],
        ], $anim];

        $booking = ['booking', 'form', [
            'title' => 'Book your appointment',
            'intro' => 'Fill this in and we will call you to confirm.',
            'buttonLabel' => 'Send',
            'thanks' => 'Thank you! We will call you to confirm.',
            'services' => "[Hair styling]\n[Makeup]\n[Nails]\n[Custom outfit]",
        ], $anim];

        $contact = ['contact', 'find', ['title' => 'Find us', 'buttonLabel' => 'Chat with us', 'note' => 'We usually reply within the hour.'], $anim];

        $cta = ['cta', 'centered', ['title' => 'Ready for your new look?', 'text' => 'Book in one minute. We will take it from there.', 'buttonLabel' => 'Book now'], $anim];

        return [
            ['key' => 'home', 'slug' => '', 'title' => 'Home', 'sections' => [$hero, $trust, $services, $lookbook, $story, $reviews, $cta]],
            ['key' => 'services', 'slug' => 'services', 'title' => 'Services', 'sections' => [$services, $steps, $faq]],
            ['key' => 'lookbook', 'slug' => 'lookbook', 'title' => 'Lookbook', 'sections' => [$lookbook, $cta]],
            ['key' => 'about', 'slug' => 'about', 'title' => 'About', 'sections' => [$story, $statement, $trust]],
            ['key' => 'team', 'slug' => 'team', 'title' => 'Team', 'sections' => [$team, $statement]],
            ['key' => 'reviews', 'slug' => 'reviews', 'title' => 'Reviews', 'sections' => [$reviews, $cta]],
            ['key' => 'book', 'slug' => 'book', 'title' => 'Book', 'sections' => [$booking, $contact, $faq]],
            self::shopPage('Shop', 'Shop the look', 'Take your favourites home. Order online and we will confirm by phone.', $cta),
        ];
    }

    /** Home: a friendly online shop. Three pages; the whole collection lives on the home page. */
    private static function forHome(): array
    {
        $anim = ['animations' => true];

        $hero = ['hero', 'rooms', [
            'eyebrow' => '[Shop name] · [City]',
            'headline' => 'Everything for your home.',
            'intro' => '[One or two sentences on what you sell, e.g. Good furniture and home goods, delivered across Akure.]',
            'primaryLabel' => 'Shop now',
            'secondaryLabel' => 'Chat on Rezlify',
            'photos' => [],
        ], $anim];

        $perks = ['stats', 'strip', ['items' => [
            ['icon' => 'truck', 'value' => 'Delivery', 'label' => '[Where you deliver and how long it takes]'],
            ['icon' => 'shield', 'value' => 'Safe payment', 'label' => 'Pay on Rezlify. Your money is held until you confirm.'],
            ['icon' => 'chat', 'value' => 'Chat with us', 'label' => 'Ask anything on Rezlify before you buy'],
            ['icon' => 'gift', 'value' => '[Your promise]', 'label' => '[e.g. Easy returns within 7 days]'],
        ]], $anim];

        $categories = ['categories', 'default', [
            'title' => 'Shop by category',
            'intro' => '',
            'items' => array_map(fn ($n) => ['name' => "[Category {$n}]", 'text' => '[120+ items]', 'photo' => ''], range(1, 4)),
        ], $anim];

        $products = ['products', 'shop', [
            'title' => 'Our products',
            'intro' => 'Pick what you like and order in one tap. Chat with us on Rezlify if you need help.',
            'count' => 60,
        ], $anim];

        $promos = ['promos', 'default', ['items' => [
            ['title' => 'Up to 40% off', 'text' => '[What is on offer this week.]', 'label' => 'Shop now', 'link' => '', 'photo' => ''],
            ['title' => 'New arrivals', 'text' => '[What just landed.]', 'label' => 'See what is new', 'link' => '', 'photo' => ''],
        ]], $anim];

        $sale = ['sale', 'default', [
            'title' => 'Flash sale!',
            'text' => '[What is on sale and why people should hurry.]',
            'endsAt' => '',
            'buttonLabel' => 'Shop the sale',
            'photo' => '',
        ], $anim];

        $reviews = ['reviews', 'cards', [
            'title' => 'What customers say',
            'intro' => 'Kind words from people who shopped with us.',
            'items' => array_map(fn ($n) => ['name' => '[Customer name]', 'text' => '[A short, honest review from a real customer.]', 'role' => '[City]'], range(1, 3)),
        ], $anim];

        $logos = ['logos', 'default', [
            'title' => 'Brands we sell',
            'items' => array_map(fn ($n) => ['name' => "[Brand {$n}]", 'photo' => ''], range(1, 6)),
        ], $anim];

        $faq = ['faq', 'list', [
            'title' => 'Good to know',
            'items' => [
                ['q' => 'How do I order?', 'a' => 'Add what you like to your basket and check out. You can also chat with us on Rezlify.'],
                ['q' => 'Do you deliver?', 'a' => '[Your answer, e.g. Yes, within Akure. Delivery cost depends on your area.]'],
                ['q' => 'Can I return something?', 'a' => '[Your answer, e.g. Yes, within 7 days if it is unused.]'],
            ],
        ], $anim];

        $cta = ['cta', 'band', ['title' => 'Ready to shop?', 'text' => 'Browse everything, or ask us a question on Rezlify.', 'buttonLabel' => 'Shop now'], $anim];

        $story = ['about', 'split', [
            'title' => 'About us',
            'text' => "[Tell customers who you are and how the shop started. Two or three short sentences are enough.]\n\n[Then say what makes your products special, e.g. made locally, hand picked, or direct from the maker.]",
        ], $anim];

        $statement = ['about', 'statement', [
            'before' => 'We sell ',
            'highlight' => '[what you are known for]',
            'after' => '. [Add one sentence on what every customer can count on.]',
        ], $anim];

        $contact = ['contact', 'find', ['title' => 'Talk to us', 'buttonLabel' => 'Chat on Rezlify', 'note' => 'We usually reply within the hour.'], $anim];

        $deliverySteps = ['steps', 'cards', [
            'title' => 'How delivery works',
            'items' => [
                ['icon' => 'cart', 'title' => 'Place your order', 'text' => 'Add what you like to your basket and check out, or chat with us on Rezlify.'],
                ['icon' => 'phone', 'title' => 'We confirm', 'text' => 'We confirm the price, the stock and your delivery details with you.'],
                ['icon' => 'truck', 'title' => 'We deliver', 'text' => '[Say how and when, e.g. Same day in Akure, 2 to 4 days to other states.]'],
                ['icon' => 'smile', 'title' => 'You confirm', 'text' => 'Check your order, then confirm on Rezlify so we get paid.'],
            ],
        ], $anim];

        $returns = ['faq', 'list', [
            'title' => 'Delivery and returns',
            'items' => [
                ['q' => 'How much is delivery?', 'a' => '[Your answer, e.g. It depends on your area. Chat with us for the exact price before you pay.]'],
                ['q' => 'How long does delivery take?', 'a' => '[Your answer, e.g. Same day in Akure. Other states take 2 to 4 days.]'],
                ['q' => 'Can I return something?', 'a' => '[Your answer, e.g. Yes, within 7 days if it is unused and in its box.]'],
                ['q' => 'What if it arrives damaged?', 'a' => 'Tell us on Rezlify straight away, with a photo. We will make it right.'],
            ],
        ], $anim];

        $allQuestions = ['faq', 'list', [
            'title' => 'Questions people ask',
            'items' => array_merge($faq[2]['items'], [
                ['q' => 'How do I pay?', 'a' => 'Pay safely on Rezlify when you check out. Your money is held until you confirm your order.'],
                ['q' => 'Can I change or cancel an order?', 'a' => 'Yes, before we send it out. Chat with us on Rezlify as soon as you can.'],
                ['q' => 'How do I check on my order?', 'a' => 'Use "Check an order" at the bottom of any page, with your order number and phone number.'],
            ]),
        ], $anim];

        $shopAll = ['products', 'shop', [
            'title' => 'Shop everything',
            'intro' => 'Search, pick a category, or filter by price.',
            'count' => 60,
        ], $anim];

        return [
            ['key' => 'home', 'slug' => '', 'title' => 'Home', 'sections' => [$hero, $perks, $categories, $products, $promos, $sale, $reviews, $logos, $faq, $cta]],
            ['key' => 'shop', 'slug' => 'shop', 'title' => 'Shop', 'sections' => [$categories, $shopAll, $cta]],
            ['key' => 'about', 'slug' => 'about', 'title' => 'About', 'sections' => [$story, $statement, $perks, $reviews]],
            ['key' => 'delivery', 'slug' => 'delivery', 'title' => 'Delivery and returns', 'sections' => [$deliverySteps, $perks, $returns]],
            ['key' => 'reviews', 'slug' => 'reviews', 'title' => 'Reviews', 'sections' => [$reviews, $cta]],
            ['key' => 'faq', 'slug' => 'faq', 'title' => 'Questions', 'sections' => [$allQuestions, $cta]],
            ['key' => 'contact', 'slug' => 'contact', 'title' => 'Contact', 'sections' => [$contact, $faq]],
        ];
    }

    /** Tech: a bright, sharp online shop for phones and gadgets. Three pages; the whole collection lives on the home page. */
    private static function forTech(): array
    {
        $anim = ['animations' => true];

        $hero = ['hero', 'slider', [
            'eyebrow' => '[Shop name] · [City]',
            'headline' => 'The latest tech, at fair prices.',
            'intro' => '[One or two sentences on what you sell, e.g. Phones, laptops and accessories, with warranty and delivery across Akure.]',
            'primaryLabel' => 'Shop now',
            'secondaryLabel' => 'Chat on Rezlify',
            'photo' => '',
            'items' => [
                ['tag' => '[New arrival]', 'title' => '[The latest phones are here.]', 'text' => '[Original, sealed and with a warranty.]', 'label' => 'Shop now', 'link' => '', 'photo' => ''],
                ['tag' => '[Up to 40% off]', 'title' => '[Laptops for work and school.]', 'text' => '[Say which brands and the starting price.]', 'label' => 'Shop now', 'link' => '', 'photo' => ''],
                ['tag' => '[Free delivery]', 'title' => '[Audio you will love.]', 'text' => '[Earbuds, speakers and headphones.]', 'label' => 'Shop now', 'link' => '', 'photo' => ''],
            ],
        ], $anim];

        $perks = ['stats', 'strip', ['items' => [
            ['icon' => 'shield', 'value' => '[Warranty]', 'label' => '[e.g. 12 months on every phone]'],
            ['icon' => 'truck', 'value' => 'Delivery', 'label' => '[Where you deliver and how long it takes]'],
            ['icon' => 'card', 'value' => 'Safe payment', 'label' => 'Pay on Rezlify. Your money is held until you confirm.'],
            ['icon' => 'chat', 'value' => 'Chat with us', 'label' => 'Ask anything on Rezlify before you buy'],
        ]], $anim];

        $categories = ['categories', 'round', [
            'title' => 'Shop by category',
            'intro' => '',
            'items' => array_map(fn ($n) => ['name' => "[Category {$n}]", 'text' => '', 'photo' => ''], range(1, 6)),
        ], $anim];

        $sale = ['sale', 'dark', [
            'title' => 'Flash sale!',
            'text' => '[What is on sale and why people should hurry.]',
            'endsAt' => '',
            'buttonLabel' => 'Shop the sale',
            'photo' => '',
        ], $anim];

        $products = ['products', 'shop', [
            'title' => 'Our products',
            'intro' => 'Pick what you like and order in one tap. Chat with us on Rezlify if you need help choosing.',
            'count' => 60,
        ], $anim];

        $promos = ['promos', 'default', ['items' => [
            ['title' => 'Up to 40% off', 'text' => '[What is on offer this week.]', 'label' => 'Shop now', 'link' => '', 'photo' => ''],
            ['title' => 'New arrivals', 'text' => '[What just landed.]', 'label' => 'See what is new', 'link' => '', 'photo' => ''],
        ]], $anim];

        $logos = ['logos', 'default', [
            'title' => 'Brands we sell',
            'items' => array_map(fn ($n) => ['name' => "[Brand {$n}]", 'photo' => ''], range(1, 6)),
        ], $anim];

        $reviews = ['reviews', 'cards', [
            'title' => 'What customers say',
            'intro' => 'Kind words from people who shopped with us.',
            'items' => array_map(fn ($n) => ['name' => '[Customer name]', 'text' => '[A short, honest review from a real customer.]', 'role' => '[City]'], range(1, 3)),
        ], $anim];

        $faq = ['faq', 'list', [
            'title' => 'Good to know',
            'items' => [
                ['q' => 'Are your products original?', 'a' => '[Your answer, e.g. Yes. Everything we sell is brand new, sealed and original.]'],
                ['q' => 'Is there a warranty?', 'a' => '[Your answer, e.g. Yes, phones carry a 12 month warranty.]'],
                ['q' => 'Do you deliver?', 'a' => '[Your answer, e.g. Yes, within Akure the same day. Other states take 2 to 4 days.]'],
            ],
        ], $anim];

        $cta = ['cta', 'band', ['title' => 'Ready to shop?', 'text' => 'Browse everything, or ask us a question on Rezlify.', 'buttonLabel' => 'Shop now'], $anim];

        $story = ['about', 'split', [
            'title' => 'About us',
            'text' => "[Tell customers who you are and how the shop started. Two or three short sentences are enough.]\n\n[Then say what makes you different, e.g. original products only, honest prices, or fast repairs.]",
        ], $anim];

        $statement = ['about', 'statement', [
            'before' => 'We sell ',
            'highlight' => '[what you are known for]',
            'after' => '. [Add one sentence on what every customer can count on.]',
        ], $anim];

        $contact = ['contact', 'find', ['title' => 'Talk to us', 'buttonLabel' => 'Chat on Rezlify', 'note' => 'We usually reply within the hour.'], $anim];

        $deliverySteps = ['steps', 'cards', [
            'title' => 'How delivery works',
            'items' => [
                ['icon' => 'cart', 'title' => 'Place your order', 'text' => 'Add what you like to your basket and check out, or chat with us on Rezlify.'],
                ['icon' => 'phone', 'title' => 'We confirm', 'text' => 'We confirm the price, the stock and your delivery details with you.'],
                ['icon' => 'truck', 'title' => 'We deliver', 'text' => '[Say how and when, e.g. Same day in Akure, 2 to 4 days to other states.]'],
                ['icon' => 'smile', 'title' => 'You confirm', 'text' => 'Check your order, then confirm on Rezlify so we get paid.'],
            ],
        ], $anim];

        $returns = ['faq', 'list', [
            'title' => 'Delivery and returns',
            'items' => [
                ['q' => 'How much is delivery?', 'a' => '[Your answer, e.g. It depends on your area. Chat with us for the exact price before you pay.]'],
                ['q' => 'How long does delivery take?', 'a' => '[Your answer, e.g. Same day in Akure. Other states take 2 to 4 days.]'],
                ['q' => 'Can I return something?', 'a' => '[Your answer, e.g. Yes, within 7 days if it is unused and in its box.]'],
                ['q' => 'What if it arrives damaged?', 'a' => 'Tell us on Rezlify straight away, with a photo. We will make it right.'],
            ],
        ], $anim];

        $allQuestions = ['faq', 'list', [
            'title' => 'Questions people ask',
            'items' => array_merge($faq[2]['items'], [
                ['q' => 'How do I pay?', 'a' => 'Pay safely on Rezlify when you check out. Your money is held until you confirm your order.'],
                ['q' => 'Can I change or cancel an order?', 'a' => 'Yes, before we send it out. Chat with us on Rezlify as soon as you can.'],
                ['q' => 'How do I check on my order?', 'a' => 'Use "Check an order" at the bottom of any page, with your order number and phone number.'],
            ]),
        ], $anim];

        $shopAll = ['products', 'shop', [
            'title' => 'Shop everything',
            'intro' => 'Search, pick a category, or filter by price.',
            'count' => 60,
        ], $anim];

        return [
            ['key' => 'home', 'slug' => '', 'title' => 'Home', 'sections' => [$hero, $perks, $categories, $sale, $products, $promos, $logos, $reviews, $faq, $cta]],
            ['key' => 'shop', 'slug' => 'shop', 'title' => 'Shop', 'sections' => [$categories, $shopAll, $cta]],
            ['key' => 'about', 'slug' => 'about', 'title' => 'About', 'sections' => [$story, $statement, $perks, $reviews]],
            ['key' => 'delivery', 'slug' => 'delivery', 'title' => 'Delivery and returns', 'sections' => [$deliverySteps, $perks, $returns]],
            ['key' => 'reviews', 'slug' => 'reviews', 'title' => 'Reviews', 'sections' => [$reviews, $cta]],
            ['key' => 'faq', 'slug' => 'faq', 'title' => 'Questions', 'sections' => [$allQuestions, $cta]],
            ['key' => 'contact', 'slug' => 'contact', 'title' => 'Contact', 'sections' => [$contact, $faq]],
        ];
    }

    /** Mall: a busy general store with a category menu beside the banner. Seven pages; the whole collection lives on the home page. */
    private static function forMall(): array
    {
        $anim = ['animations' => true];

        $hero = ['hero', 'slider', [
            'eyebrow' => '[Shop name] · [City]',
            'headline' => 'Everything you need, in one place.',
            'intro' => '[One or two sentences on what you sell, e.g. Phones, fashion, home goods and groceries, with delivery across Akure.]',
            'primaryLabel' => 'Shop now',
            'secondaryLabel' => 'Chat on Rezlify',
            'photo' => '',
            'items' => [
                ['tag' => '[New arrival]', 'title' => '[Fresh deals every week.]', 'text' => '[Phones, fashion, home goods and groceries.]', 'label' => 'Shop now', 'link' => '', 'photo' => ''],
                ['tag' => '[Up to 40% off]', 'title' => '[Home and kitchen sale.]', 'text' => '[Say what is on offer and the starting price.]', 'label' => 'Shop now', 'link' => '', 'photo' => ''],
                ['tag' => '[Free delivery]', 'title' => '[Groceries to your door.]', 'text' => '[Say how fast you deliver.]', 'label' => 'Shop now', 'link' => '', 'photo' => ''],
            ],
        ], $anim];

        $perks = ['stats', 'strip', ['items' => [
            ['icon' => 'shield', 'value' => '[Your promise]', 'label' => '[e.g. Original products only]'],
            ['icon' => 'truck', 'value' => 'Delivery', 'label' => '[Where you deliver and how long it takes]'],
            ['icon' => 'card', 'value' => 'Safe payment', 'label' => 'Pay on Rezlify. Your money is held until you confirm.'],
            ['icon' => 'chat', 'value' => 'Chat with us', 'label' => 'Ask anything on Rezlify before you buy'],
        ]], $anim];

        $categories = ['categories', 'default', [
            'title' => 'Shop by category',
            'intro' => '',
            'items' => array_map(fn ($n) => ['name' => "[Category {$n}]", 'text' => '', 'photo' => ''], range(1, 6)),
        ], $anim];

        $sale = ['sale', 'default', [
            'title' => 'Flash sale!',
            'text' => '[What is on sale and why people should hurry.]',
            'endsAt' => '',
            'buttonLabel' => 'Shop the sale',
            'photo' => '',
        ], $anim];

        $products = ['products', 'shop', [
            'title' => 'Our products',
            'intro' => 'Pick what you like and order in one tap. Chat with us on Rezlify if you need help choosing.',
            'count' => 60,
        ], $anim];

        $promos = ['promos', 'default', ['items' => [
            ['title' => 'Up to 40% off', 'text' => '[What is on offer this week.]', 'label' => 'Shop now', 'link' => '', 'photo' => ''],
            ['title' => 'New arrivals', 'text' => '[What just landed.]', 'label' => 'See what is new', 'link' => '', 'photo' => ''],
        ]], $anim];

        $logos = ['logos', 'default', [
            'title' => 'Brands we sell',
            'items' => array_map(fn ($n) => ['name' => "[Brand {$n}]", 'photo' => ''], range(1, 6)),
        ], $anim];

        $reviews = ['reviews', 'cards', [
            'title' => 'What customers say',
            'intro' => 'Kind words from people who shopped with us.',
            'items' => array_map(fn ($n) => ['name' => '[Customer name]', 'text' => '[A short, honest review from a real customer.]', 'role' => '[City]'], range(1, 3)),
        ], $anim];

        $faq = ['faq', 'list', [
            'title' => 'Good to know',
            'items' => [
                ['q' => 'Are your products original?', 'a' => '[Your answer, e.g. Yes. Everything we sell is brand new and original.]'],
                ['q' => 'What do you sell?', 'a' => '[Your answer, e.g. Phones, fashion, home goods and groceries. Chat with us if you cannot find something.]'],
                ['q' => 'Do you deliver?', 'a' => '[Your answer, e.g. Yes, within Akure the same day. Other states take 2 to 4 days.]'],
            ],
        ], $anim];

        $cta = ['cta', 'band', ['title' => 'Ready to shop?', 'text' => 'Browse everything, or ask us a question on Rezlify.', 'buttonLabel' => 'Shop now'], $anim];

        $story = ['about', 'split', [
            'title' => 'About us',
            'text' => "[Tell customers who you are and how the shop started. Two or three short sentences are enough.]\n\n[Then say what makes you different, e.g. original products only, honest prices, or fast repairs.]",
        ], $anim];

        $statement = ['about', 'statement', [
            'before' => 'We sell ',
            'highlight' => '[what you are known for]',
            'after' => '. [Add one sentence on what every customer can count on.]',
        ], $anim];

        $contact = ['contact', 'find', ['title' => 'Talk to us', 'buttonLabel' => 'Chat on Rezlify', 'note' => 'We usually reply within the hour.'], $anim];

        $deliverySteps = ['steps', 'cards', [
            'title' => 'How delivery works',
            'items' => [
                ['icon' => 'cart', 'title' => 'Place your order', 'text' => 'Add what you like to your basket and check out, or chat with us on Rezlify.'],
                ['icon' => 'phone', 'title' => 'We confirm', 'text' => 'We confirm the price, the stock and your delivery details with you.'],
                ['icon' => 'truck', 'title' => 'We deliver', 'text' => '[Say how and when, e.g. Same day in Akure, 2 to 4 days to other states.]'],
                ['icon' => 'smile', 'title' => 'You confirm', 'text' => 'Check your order, then confirm on Rezlify so we get paid.'],
            ],
        ], $anim];

        $returns = ['faq', 'list', [
            'title' => 'Delivery and returns',
            'items' => [
                ['q' => 'How much is delivery?', 'a' => '[Your answer, e.g. It depends on your area. Chat with us for the exact price before you pay.]'],
                ['q' => 'How long does delivery take?', 'a' => '[Your answer, e.g. Same day in Akure. Other states take 2 to 4 days.]'],
                ['q' => 'Can I return something?', 'a' => '[Your answer, e.g. Yes, within 7 days if it is unused and in its box.]'],
                ['q' => 'What if it arrives damaged?', 'a' => 'Tell us on Rezlify straight away, with a photo. We will make it right.'],
            ],
        ], $anim];

        $allQuestions = ['faq', 'list', [
            'title' => 'Questions people ask',
            'items' => array_merge($faq[2]['items'], [
                ['q' => 'How do I pay?', 'a' => 'Pay safely on Rezlify when you check out. Your money is held until you confirm your order.'],
                ['q' => 'Can I change or cancel an order?', 'a' => 'Yes, before we send it out. Chat with us on Rezlify as soon as you can.'],
                ['q' => 'How do I check on my order?', 'a' => 'Use "Check an order" at the bottom of any page, with your order number and phone number.'],
            ]),
        ], $anim];

        $shopAll = ['products', 'shop', [
            'title' => 'Shop everything',
            'intro' => 'Search, pick a category, or filter by price.',
            'count' => 60,
        ], $anim];

        return [
            ['key' => 'home', 'slug' => '', 'title' => 'Home', 'sections' => [$hero, $perks, $categories, $sale, $products, $promos, $logos, $reviews, $faq, $cta]],
            ['key' => 'shop', 'slug' => 'shop', 'title' => 'Shop', 'sections' => [$categories, $shopAll, $cta]],
            ['key' => 'about', 'slug' => 'about', 'title' => 'About', 'sections' => [$story, $statement, $perks, $reviews]],
            ['key' => 'delivery', 'slug' => 'delivery', 'title' => 'Delivery and returns', 'sections' => [$deliverySteps, $perks, $returns]],
            ['key' => 'reviews', 'slug' => 'reviews', 'title' => 'Reviews', 'sections' => [$reviews, $cta]],
            ['key' => 'faq', 'slug' => 'faq', 'title' => 'Questions', 'sections' => [$allQuestions, $cta]],
            ['key' => 'contact', 'slug' => 'contact', 'title' => 'Contact', 'sections' => [$contact, $faq]],
        ];
    }

    /** Fashion: a soft, neutral shop for clothes, shoes, bags and beauty. Seven pages; the whole collection lives on the home page. */
    private static function forFashion(): array
    {
        $anim = ['animations' => true];

        $hero = ['hero', 'slider', [
            'eyebrow' => '[Shop name] · [City]',
            'headline' => 'Style that fits you.',
            'intro' => '[One or two sentences on what you sell, e.g. Clothes, shoes and bags for every day and every occasion, delivered across Akure.]',
            'primaryLabel' => 'Shop now',
            'secondaryLabel' => 'Chat on Rezlify',
            'photo' => '',
            'items' => [
                ['tag' => '[New season]', 'title' => '[Dress the week well.]', 'text' => '[Clothes, shoes and bags for every day.]', 'label' => 'Shop new in', 'link' => '', 'photo' => ''],
                ['tag' => '[Up to 30% off]', 'title' => '[The end of season sale.]', 'text' => '[Say what is on offer and until when.]', 'label' => 'Shop the sale', 'link' => '', 'photo' => ''],
                ['tag' => '[Back in stock]', 'title' => '[Your favourites are back.]', 'text' => '[Say what people kept asking for.]', 'label' => 'Shop now', 'link' => '', 'photo' => ''],
            ],
        ], $anim];

        $perks = ['stats', 'strip', ['items' => [
            ['icon' => 'shield', 'value' => '[Your promise]', 'label' => '[e.g. Easy exchange within 7 days]'],
            ['icon' => 'truck', 'value' => 'Delivery', 'label' => '[Where you deliver and how long it takes]'],
            ['icon' => 'card', 'value' => 'Safe payment', 'label' => 'Pay on Rezlify. Your money is held until you confirm.'],
            ['icon' => 'chat', 'value' => 'Chat with us', 'label' => 'Ask anything on Rezlify before you buy'],
        ]], $anim];

        $categories = ['categories', 'tall', [
            'title' => 'Shop by category',
            'intro' => '',
            'items' => array_map(fn ($n) => ['name' => "[Category {$n}]", 'text' => '', 'photo' => ''], range(1, 4)),
        ], $anim];

        $sale = ['sale', 'default', [
            'title' => 'Flash sale!',
            'text' => '[What is on sale and why people should hurry.]',
            'endsAt' => '',
            'buttonLabel' => 'Shop the sale',
            'photo' => '',
        ], $anim];

        $products = ['products', 'shop', [
            'title' => 'Our products',
            'intro' => 'Pick what you like and order in one tap. Chat with us on Rezlify if you need help choosing.',
            'count' => 60,
        ], $anim];

        $promos = ['promos', 'default', ['items' => [
            ['title' => 'Up to 40% off', 'text' => '[What is on offer this week.]', 'label' => 'Shop now', 'link' => '', 'photo' => ''],
            ['title' => 'New arrivals', 'text' => '[What just landed.]', 'label' => 'See what is new', 'link' => '', 'photo' => ''],
        ]], $anim];

        $logos = ['logos', 'default', [
            'title' => 'Brands we sell',
            'items' => array_map(fn ($n) => ['name' => "[Brand {$n}]", 'photo' => ''], range(1, 6)),
        ], $anim];

        $reviews = ['reviews', 'cards', [
            'title' => 'What customers say',
            'intro' => 'Kind words from people who shopped with us.',
            'items' => array_map(fn ($n) => ['name' => '[Customer name]', 'text' => '[A short, honest review from a real customer.]', 'role' => '[City]'], range(1, 3)),
        ], $anim];

        $faq = ['faq', 'list', [
            'title' => 'Good to know',
            'items' => [
                ['q' => 'Are your items new?', 'a' => '[Your answer, e.g. Yes. Everything we sell is brand new.]'],
                ['q' => 'How do I find my size?', 'a' => '[Your answer, e.g. Each product shows its sizes. Chat with us on Rezlify and we will help you choose.]'],
                ['q' => 'Do you deliver?', 'a' => '[Your answer, e.g. Yes, within Akure the same day. Other states take 2 to 4 days.]'],
            ],
        ], $anim];

        $cta = ['cta', 'band', ['title' => 'Ready to shop?', 'text' => 'Browse everything, or ask us a question on Rezlify.', 'buttonLabel' => 'Shop now'], $anim];

        $story = ['about', 'split', [
            'title' => 'About us',
            'text' => "[Tell customers who you are and how the shop started. Two or three short sentences are enough.]\n\n[Then say what makes you different, e.g. original products only, honest prices, or fast repairs.]",
        ], $anim];

        $statement = ['about', 'statement', [
            'before' => 'We sell ',
            'highlight' => '[what you are known for]',
            'after' => '. [Add one sentence on what every customer can count on.]',
        ], $anim];

        $contact = ['contact', 'find', ['title' => 'Talk to us', 'buttonLabel' => 'Chat on Rezlify', 'note' => 'We usually reply within the hour.'], $anim];

        $deliverySteps = ['steps', 'cards', [
            'title' => 'How delivery works',
            'items' => [
                ['icon' => 'cart', 'title' => 'Place your order', 'text' => 'Add what you like to your basket and check out, or chat with us on Rezlify.'],
                ['icon' => 'phone', 'title' => 'We confirm', 'text' => 'We confirm the price, the stock and your delivery details with you.'],
                ['icon' => 'truck', 'title' => 'We deliver', 'text' => '[Say how and when, e.g. Same day in Akure, 2 to 4 days to other states.]'],
                ['icon' => 'smile', 'title' => 'You confirm', 'text' => 'Check your order, then confirm on Rezlify so we get paid.'],
            ],
        ], $anim];

        $returns = ['faq', 'list', [
            'title' => 'Delivery and returns',
            'items' => [
                ['q' => 'How much is delivery?', 'a' => '[Your answer, e.g. It depends on your area. Chat with us for the exact price before you pay.]'],
                ['q' => 'How long does delivery take?', 'a' => '[Your answer, e.g. Same day in Akure. Other states take 2 to 4 days.]'],
                ['q' => 'Can I return something?', 'a' => '[Your answer, e.g. Yes, within 7 days if it is unused and in its box.]'],
                ['q' => 'What if it arrives damaged?', 'a' => 'Tell us on Rezlify straight away, with a photo. We will make it right.'],
            ],
        ], $anim];

        $allQuestions = ['faq', 'list', [
            'title' => 'Questions people ask',
            'items' => array_merge($faq[2]['items'], [
                ['q' => 'How do I pay?', 'a' => 'Pay safely on Rezlify when you check out. Your money is held until you confirm your order.'],
                ['q' => 'Can I change or cancel an order?', 'a' => 'Yes, before we send it out. Chat with us on Rezlify as soon as you can.'],
                ['q' => 'How do I check on my order?', 'a' => 'Use "Check an order" at the bottom of any page, with your order number and phone number.'],
            ]),
        ], $anim];

        $shopAll = ['products', 'shop', [
            'title' => 'Shop everything',
            'intro' => 'Search, pick a category, or filter by price.',
            'count' => 60,
        ], $anim];

        return [
            ['key' => 'home', 'slug' => '', 'title' => 'Home', 'sections' => [$hero, $perks, $categories, $sale, $products, $promos, $logos, $reviews, $faq, $cta]],
            ['key' => 'shop', 'slug' => 'shop', 'title' => 'Shop', 'sections' => [$categories, $shopAll, $cta]],
            ['key' => 'about', 'slug' => 'about', 'title' => 'About', 'sections' => [$story, $statement, $perks, $reviews]],
            ['key' => 'delivery', 'slug' => 'delivery', 'title' => 'Delivery and returns', 'sections' => [$deliverySteps, $perks, $returns]],
            ['key' => 'reviews', 'slug' => 'reviews', 'title' => 'Reviews', 'sections' => [$reviews, $cta]],
            ['key' => 'faq', 'slug' => 'faq', 'title' => 'Questions', 'sections' => [$allQuestions, $cta]],
            ['key' => 'contact', 'slug' => 'contact', 'title' => 'Contact', 'sections' => [$contact, $faq]],
        ];
    }

    /** Hush: a dark, warm website for restaurants and kitchens that take orders. Five pages, with a menu people order from. */
    private static function forHush(): array
    {
        $anim = ['animations' => true];

        $hero = ['hero', 'plate', [
            'eyebrow' => '[Kind of food] · [City]',
            'headline' => 'Made fresh. Made your way.',
            'intro' => '[One or two sentences on what you cook, e.g. Smoky jollof, grilled suya and fresh rolls, made to order and delivered across Akure.]',
            'primaryLabel' => 'See the menu',
            'secondaryLabel' => 'Chat on Rezlify',
            'photo' => '',
            'photos' => ['', '', ''],
            'items' => [
                ['tag' => '[Today only]', 'title' => '[Our best seller, fresh from the grill.]', 'text' => '[Say what it is and what makes it good.]', 'label' => 'Order now', 'link' => '', 'photo' => ''],
                ['tag' => '[New on the menu]', 'title' => '[Something you have not tried yet.]', 'text' => '[Say what is new and when it is available.]', 'label' => 'See the menu', 'link' => '', 'photo' => ''],
                ['tag' => '[Weekend special]', 'title' => '[A meal for the whole table.]', 'text' => '[Say what is included and the price.]', 'label' => 'Order now', 'link' => '', 'photo' => ''],
            ],
        ], $anim];

        $perks = ['stats', 'strip', ['items' => [
            ['icon' => 'smile', 'value' => 'Made to order', 'label' => 'Pick your protein, size and extras'],
            ['icon' => 'truck', 'value' => 'Delivery or pickup', 'label' => '[Where you deliver and how long it takes]'],
            ['icon' => 'card', 'value' => 'Easy payment', 'label' => 'Pay online when you order'],
            ['icon' => 'chat', 'value' => 'Chat with us', 'label' => 'Ask anything on Rezlify before you order'],
        ]], $anim];

        $categories = ['categories', 'default', [
            'title' => 'What we cook',
            'intro' => '',
            'items' => array_map(fn ($n) => ['name' => "[Menu group {$n}]", 'text' => '', 'photo' => ''], range(1, 4)),
        ], $anim];

        $menu = ['products', 'shop', [
            'title' => 'Our menu',
            'intro' => 'Tap a dish to choose your protein, size and extras. The price updates as you pick.',
            'count' => 12,
        ], $anim];

        $menuAll = ['products', 'shop', [
            'title' => 'The full menu',
            'intro' => 'Search, or pick a group. Tap a dish to choose how you want it.',
            'count' => 60,
        ], $anim];

        $steps = ['steps', 'cards', [
            'title' => 'How ordering works',
            'items' => [
                ['icon' => 'cart', 'title' => 'Choose your dish', 'text' => 'Pick your protein, size and extras. Add a note if you want it a certain way.'],
                ['icon' => 'phone', 'title' => 'We confirm', 'text' => 'We check your order and your delivery details with you.'],
                ['icon' => 'truck', 'title' => 'We cook and deliver', 'text' => '[Say how long it takes, e.g. Ready in 30 to 45 minutes. Delivery within Akure.]'],
                ['icon' => 'smile', 'title' => 'You enjoy', 'text' => 'Track your order any time with "Check an order".'],
            ],
        ], $anim];

        $reviews = ['reviews', 'cards', [
            'title' => 'What our guests say',
            'intro' => 'Kind words from people who ordered from us.',
            'items' => array_map(fn ($n) => ['name' => '[Customer name]', 'text' => '[A short, honest review from a real customer.]', 'role' => '[City]'], range(1, 3)),
        ], $anim];

        $gallery = ['gallery', 'mosaic', ['title' => 'From our kitchen', 'intro' => '', 'items' => array_map(fn ($n) => ['title' => "[Dish {$n}]", 'photo' => ''], range(1, 6))], $anim];

        $faq = ['faq', 'list', [
            'title' => 'Good to know',
            'items' => [
                ['q' => 'How long does an order take?', 'a' => '[Your answer, e.g. Most orders are ready in 30 to 45 minutes.]'],
                ['q' => 'Do you deliver?', 'a' => '[Your answer, e.g. Yes, across Akure. The delivery fee depends on where you are.]'],
                ['q' => 'Can I change my order?', 'a' => 'Yes, before we start cooking. Chat with us on Rezlify as soon as you can.'],
                ['q' => 'How do I check on my order?', 'a' => 'Use "Check an order" at the bottom of any page, with your order number and phone number.'],
            ],
        ], $anim];

        $cta = ['cta', 'band', ['title' => 'Hungry?', 'text' => 'Look at the menu, or ask us a question on Rezlify.', 'buttonLabel' => 'Order now'], $anim];

        $story = ['about', 'split', [
            'title' => 'Our story',
            'text' => "[Tell guests who you are and how the kitchen started. Two or three short sentences are enough.]\n\n[Then say what makes your food different, e.g. a family recipe, fresh ingredients every morning, or cooking over firewood.]",
        ], $anim];

        $statement = ['about', 'statement', [
            'before' => 'We cook ',
            'highlight' => '[what you are known for]',
            'after' => '. [Add one sentence on what every guest can count on.]',
        ], $anim];

        $contact = ['contact', 'find', ['title' => 'Find us', 'buttonLabel' => 'Chat on Rezlify', 'note' => 'We usually reply within the hour.'], $anim];

        return [
            ['key' => 'home', 'slug' => '', 'title' => 'Home', 'sections' => [$hero, $perks, $categories, $menu, $steps, $reviews, $cta]],
            ['key' => 'menu', 'slug' => 'menu', 'title' => 'Menu', 'sections' => [$menuAll, $cta]],
            ['key' => 'about', 'slug' => 'about', 'title' => 'Our story', 'sections' => [$story, $statement, $gallery, $reviews]],
            ['key' => 'faq', 'slug' => 'faq', 'title' => 'Questions', 'sections' => [$faq, $cta]],
            ['key' => 'contact', 'slug' => 'contact', 'title' => 'Contact', 'sections' => [$contact, $faq]],
        ];
    }

    /** Swift: a phone-first website for kitchens that deliver. Five pages, with a menu people order from in a few taps. */
    private static function forSwift(): array
    {
        $anim = ['animations' => true];

        $hero = ['hero', 'compact', [
            'eyebrow' => '[30 to 45 minutes]',
            'headline' => 'Hot food, at your door.',
            'intro' => '[One or two sentences, e.g. Smoky jollof, grilled suya and fresh rolls, made to order and delivered across Akure.]',
            'primaryLabel' => 'See the menu',
            'secondaryLabel' => 'Chat on Rezlify',
            'photo' => '',
            'photos' => ['', '', ''],
            'items' => [
                ['tag' => '[Today only]', 'title' => '[Our best seller, fresh from the grill.]', 'text' => '[Say what it is and what makes it good.]', 'label' => 'Order now', 'link' => '', 'photo' => ''],
                ['tag' => '[New on the menu]', 'title' => '[Something you have not tried yet.]', 'text' => '[Say what is new and when it is available.]', 'label' => 'See the menu', 'link' => '', 'photo' => ''],
                ['tag' => '[Weekend special]', 'title' => '[A meal for the whole table.]', 'text' => '[Say what is included and the price.]', 'label' => 'Order now', 'link' => '', 'photo' => ''],
            ],
        ], $anim];

        $perks = ['stats', 'strip', ['items' => [
            ['icon' => 'smile', 'value' => 'Made to order', 'label' => 'Pick your protein, size and extras'],
            ['icon' => 'truck', 'value' => 'Delivery or pickup', 'label' => '[Where you deliver and how long it takes]'],
            ['icon' => 'card', 'value' => 'Easy payment', 'label' => 'Pay online when you order'],
            ['icon' => 'chat', 'value' => 'Chat with us', 'label' => 'Ask anything on Rezlify before you order'],
        ]], $anim];

        $categories = ['categories', 'default', [
            'title' => 'What we cook',
            'intro' => '',
            'items' => array_map(fn ($n) => ['name' => "[Menu group {$n}]", 'text' => '', 'photo' => ''], range(1, 4)),
        ], $anim];

        $menu = ['products', 'shop', [
            'title' => 'Order now',
            'intro' => 'Pick a group, tap a dish, choose your protein, size and extras. The price updates as you pick.',
            'count' => 12,
        ], $anim];

        $menuAll = ['products', 'shop', [
            'title' => 'The full menu',
            'intro' => 'Search, or pick a group. Tap a dish to choose how you want it.',
            'count' => 60,
        ], $anim];

        $steps = ['steps', 'cards', [
            'title' => 'How ordering works',
            'items' => [
                ['icon' => 'cart', 'title' => 'Choose your dish', 'text' => 'Pick your protein, size and extras. Add a note if you want it a certain way.'],
                ['icon' => 'phone', 'title' => 'We confirm', 'text' => 'We check your order and your delivery details with you.'],
                ['icon' => 'truck', 'title' => 'We cook and deliver', 'text' => '[Say how long it takes, e.g. Ready in 30 to 45 minutes. Delivery within Akure.]'],
                ['icon' => 'smile', 'title' => 'You enjoy', 'text' => 'Track your order any time with "Check an order".'],
            ],
        ], $anim];

        $reviews = ['reviews', 'cards', [
            'title' => 'What our guests say',
            'intro' => 'Kind words from people who ordered from us.',
            'items' => array_map(fn ($n) => ['name' => '[Customer name]', 'text' => '[A short, honest review from a real customer.]', 'role' => '[City]'], range(1, 3)),
        ], $anim];

        $gallery = ['gallery', 'mosaic', ['title' => 'From our kitchen', 'intro' => '', 'items' => array_map(fn ($n) => ['title' => "[Dish {$n}]", 'photo' => ''], range(1, 6))], $anim];

        $faq = ['faq', 'list', [
            'title' => 'Good to know',
            'items' => [
                ['q' => 'How long does an order take?', 'a' => '[Your answer, e.g. Most orders are ready in 30 to 45 minutes.]'],
                ['q' => 'Do you deliver?', 'a' => '[Your answer, e.g. Yes, across Akure. The delivery fee depends on where you are.]'],
                ['q' => 'Can I change my order?', 'a' => 'Yes, before we start cooking. Chat with us on Rezlify as soon as you can.'],
                ['q' => 'How do I check on my order?', 'a' => 'Use "Check an order" at the bottom of any page, with your order number and phone number.'],
            ],
        ], $anim];

        $cta = ['cta', 'band', ['title' => 'Hungry?', 'text' => 'Look at the menu, or ask us a question on Rezlify.', 'buttonLabel' => 'Order now'], $anim];

        $story = ['about', 'split', [
            'title' => 'Our story',
            'text' => "[Tell guests who you are and how the kitchen started. Two or three short sentences are enough.]\n\n[Then say what makes your food different, e.g. a family recipe, fresh ingredients every morning, or cooking over firewood.]",
        ], $anim];

        $statement = ['about', 'statement', [
            'before' => 'We cook ',
            'highlight' => '[what you are known for]',
            'after' => '. [Add one sentence on what every guest can count on.]',
        ], $anim];

        $contact = ['contact', 'find', ['title' => 'Find us', 'buttonLabel' => 'Chat on Rezlify', 'note' => 'We usually reply within the hour.'], $anim];

        return [
            ['key' => 'home', 'slug' => '', 'title' => 'Home', 'sections' => [$hero, $perks, $menu, $steps, $reviews, $cta]],
            ['key' => 'menu', 'slug' => 'menu', 'title' => 'Menu', 'sections' => [$menuAll, $cta]],
            ['key' => 'about', 'slug' => 'about', 'title' => 'Our story', 'sections' => [$story, $statement, $gallery, $reviews]],
            ['key' => 'faq', 'slug' => 'faq', 'title' => 'Questions', 'sections' => [$faq, $cta]],
            ['key' => 'contact', 'slug' => 'contact', 'title' => 'Contact', 'sections' => [$contact, $faq]],
        ];
    }

    /** Bakery: a soft website for bakeries and cake shops. Five pages, ready-made treats to add in one tap and custom cakes made to a date. */
    private static function forBakery(): array
    {
        $anim = ['animations' => true];

        $hero = ['hero', 'split', [
            'eyebrow' => '[Cakes and bakes] · [City]',
            'headline' => 'Baked fresh. Made for your day.',
            'intro' => '[One or two sentences, e.g. Birthday and wedding cakes made to order, plus fresh pastries every morning in Akure.]',
            'primaryLabel' => 'Order a cake',
            'secondaryLabel' => 'Chat on Rezlify',
            'photo' => '',
            'photos' => ['', '', ''],
            'items' => [
                ['tag' => '[Made to order]', 'title' => '[Cakes for the days you remember.]', 'text' => '[Say what you make and how far ahead to order.]', 'label' => 'Order a cake', 'link' => '', 'photo' => ''],
                ['tag' => '[Fresh every morning]', 'title' => '[Pastries, pies and treats.]', 'text' => '[Say what is baked daily.]', 'label' => 'See what is fresh', 'link' => '', 'photo' => ''],
                ['tag' => '[Weekend special]', 'title' => '[Something sweet for the table.]', 'text' => '[Say what is included and the price.]', 'label' => 'Order now', 'link' => '', 'photo' => ''],
            ],
        ], $anim];

        $perks = ['stats', 'strip', ['items' => [
            ['icon' => 'gift', 'value' => 'Custom cakes', 'label' => '[Order a few days ahead, e.g. 2 days]'],
            ['icon' => 'smile', 'value' => 'Baked fresh', 'label' => 'Made with care, not a day old'],
            ['icon' => 'truck', 'value' => 'Delivery or pickup', 'label' => '[Where you deliver and how long it takes]'],
            ['icon' => 'chat', 'value' => 'Chat with us', 'label' => 'Ask anything on Rezlify before you order'],
        ]], $anim];

        $categories = ['categories', 'tall', [
            'title' => 'What we bake',
            'intro' => '',
            'items' => array_map(fn ($n) => ['name' => "[Bake {$n}]", 'text' => '', 'photo' => ''], range(1, 4)),
        ], $anim];

        $shop = ['products', 'shop', [
            'title' => 'Our bakes',
            'intro' => 'Add ready-made treats in one tap. For cakes, choose the size, flavour and the date you need it.',
            'count' => 8,
        ], $anim];

        $shopAll = ['products', 'shop', [
            'title' => 'Everything we bake',
            'intro' => 'Search, or pick a group. Cakes are made to order, so you choose the date at checkout.',
            'count' => 60,
        ], $anim];

        $steps = ['steps', 'cards', [
            'title' => 'How to order a custom cake',
            'items' => [
                ['icon' => 'cart', 'title' => 'Choose your cake', 'text' => 'Pick the size, flavour and layers. Add the message you want on it.'],
                ['icon' => 'gift', 'title' => 'Pick your date', 'text' => '[Say how much notice you need, e.g. Order at least 2 days before you need it.]'],
                ['icon' => 'phone', 'title' => 'We confirm', 'text' => 'We check the details and the date with you.'],
                ['icon' => 'smile', 'title' => 'Collect or deliver', 'text' => '[Say where to collect it, and whether you deliver.]'],
            ],
        ], $anim];

        $reviews = ['reviews', 'cards', [
            'title' => 'What our customers say',
            'intro' => 'Kind words from people we baked for.',
            'items' => array_map(fn ($n) => ['name' => '[Customer name]', 'text' => '[A short, honest review from a real customer.]', 'role' => '[City]'], range(1, 3)),
        ], $anim];

        $gallery = ['gallery', 'mosaic', ['title' => 'From our bakery', 'intro' => '', 'items' => array_map(fn ($n) => ['title' => "[Cake {$n}]", 'photo' => ''], range(1, 6))], $anim];

        $faq = ['faq', 'list', [
            'title' => 'Good to know',
            'items' => [
                ['q' => 'How far ahead should I order a cake?', 'a' => '[Your answer, e.g. At least 2 days. For weddings, a week or more.]'],
                ['q' => 'Can you write a message on the cake?', 'a' => 'Yes. Type it in the box when you order, and we will write it for you.'],
                ['q' => 'Do you deliver?', 'a' => '[Your answer, e.g. Yes, across Akure. The fee depends on where you are.]'],
                ['q' => 'Can I change my order?', 'a' => 'Yes, before we start baking. Chat with us on Rezlify as soon as you can.'],
            ],
        ], $anim];

        $cta = ['cta', 'band', ['title' => 'Something sweet?', 'text' => 'Choose a cake, or ask us a question on Rezlify.', 'buttonLabel' => 'Order a cake'], $anim];

        $story = ['about', 'split', [
            'title' => 'Our story',
            'text' => "[Tell customers who you are and how the bakery started. Two or three short sentences are enough.]\n\n[Then say what makes your cakes different, e.g. a family recipe, fresh butter, or everything made by hand.]",
        ], $anim];

        $statement = ['about', 'statement', [
            'before' => 'We bake ',
            'highlight' => '[what you are known for]',
            'after' => '. [Add one sentence on what every customer can count on.]',
        ], $anim];

        $contact = ['contact', 'find', ['title' => 'Find us', 'buttonLabel' => 'Chat on Rezlify', 'note' => 'We usually reply within the hour.'], $anim];

        return [
            ['key' => 'home', 'slug' => '', 'title' => 'Home', 'sections' => [$hero, $perks, $categories, $shop, $steps, $reviews, $cta]],
            ['key' => 'shop', 'slug' => 'shop', 'title' => 'Shop', 'sections' => [$shopAll, $cta]],
            ['key' => 'about', 'slug' => 'about', 'title' => 'Our story', 'sections' => [$story, $statement, $gallery, $reviews]],
            ['key' => 'faq', 'slug' => 'faq', 'title' => 'Questions', 'sections' => [$faq, $cta]],
            ['key' => 'contact', 'slug' => 'contact', 'title' => 'Contact', 'sections' => [$contact, $faq]],
        ];
    }

    /** Market: a fresh, plain website for grocers and farm-produce shops. Five pages, produce sold by weight, and a delivery slot at checkout. */
    private static function forMarket(): array
    {
        $anim = ['animations' => true];

        $hero = ['hero', 'split', [
            'eyebrow' => '[Farm fresh] · [City]',
            'headline' => 'From the farm to your kitchen.',
            'intro' => '[One or two sentences, e.g. Vegetables, fruit, grains and eggs, picked this morning and weighed the way you like it.]',
            'primaryLabel' => 'Shop fresh produce',
            'secondaryLabel' => 'Chat on Rezlify',
            'badge' => '[Order by 10am, delivered today]',
            'photo' => '',
            'photos' => ['', '', ''],
            'items' => [
                ['tag' => '[Picked this morning]', 'title' => '[Fresh from the farm.]', 'text' => '[Say what is fresh today.]', 'label' => 'Shop now', 'link' => '', 'photo' => ''],
                ['tag' => '[Weekly box]', 'title' => '[A box for the week.]', 'text' => '[Say what is in the box and the price.]', 'label' => 'See the box', 'link' => '', 'photo' => ''],
                ['tag' => '[In season]', 'title' => '[What is best this month.]', 'text' => '[Say what is in season.]', 'label' => 'Order now', 'link' => '', 'photo' => ''],
            ],
        ], $anim];

        $perks = ['stats', 'strip', ['items' => [
            ['icon' => 'smile', 'value' => 'Picked fresh', 'label' => '[Say when you harvest, e.g. every morning]'],
            ['icon' => 'gift', 'value' => 'Weighed to order', 'label' => 'Choose 500 g, 1 kg or more'],
            ['icon' => 'truck', 'value' => 'Pick a delivery time', 'label' => 'Morning, afternoon or evening'],
            ['icon' => 'chat', 'value' => 'Chat with us', 'label' => 'Ask anything on Rezlify before you order'],
        ]], $anim];

        $categories = ['categories', 'default', [
            'title' => 'Shop by aisle',
            'intro' => '',
            'items' => array_map(fn ($n) => ['name' => "[Aisle {$n}]", 'text' => '', 'photo' => ''], range(1, 5)),
        ], $anim];

        $shop = ['products', 'shop', [
            'title' => 'Fresh today',
            'intro' => 'Choose how much you want. Prices are per kilogram, per bunch or per tray, as shown.',
            'count' => 8,
        ], $anim];

        $shopAll = ['products', 'shop', [
            'title' => 'Everything we sell',
            'intro' => 'Search, or pick an aisle. Choose a delivery time at checkout.',
            'count' => 60,
        ], $anim];

        $steps = ['steps', 'cards', [
            'title' => 'How it works',
            'items' => [
                ['icon' => 'cart', 'title' => 'Fill your basket', 'text' => 'Choose what you need and how much of it.'],
                ['icon' => 'gift', 'title' => 'Pick a delivery time', 'text' => '[Say your cut-off, e.g. Order before 10am for delivery the same day.]'],
                ['icon' => 'phone', 'title' => 'We confirm', 'text' => 'We check your order and call if anything is out of stock.'],
                ['icon' => 'smile', 'title' => 'Fresh at your door', 'text' => '[Say where you deliver, and where to collect.]'],
            ],
        ], $anim];

        $reviews = ['reviews', 'cards', [
            'title' => 'What our customers say',
            'intro' => 'Kind words from people we deliver to.',
            'items' => array_map(fn ($n) => ['name' => '[Customer name]', 'text' => '[A short, honest review from a real customer.]', 'role' => '[City]'], range(1, 3)),
        ], $anim];

        $gallery = ['gallery', 'mosaic', ['title' => 'From our farm', 'intro' => '', 'items' => array_map(fn ($n) => ['title' => "[Photo {$n}]", 'photo' => ''], range(1, 6))], $anim];

        $faq = ['faq', 'list', [
            'title' => 'Good to know',
            'items' => [
                ['q' => 'How fresh is it?', 'a' => '[Your answer, e.g. Picked the same day or the day before.]'],
                ['q' => 'Can I choose when it arrives?', 'a' => 'Yes. Choose morning, afternoon or evening at checkout.'],
                ['q' => 'Do you deliver?', 'a' => '[Your answer, e.g. Yes, across Akure. The fee depends on where you are.]'],
                ['q' => 'What if something is not right?', 'a' => '[Your answer, e.g. Tell us within a day and we will replace it or refund you.]'],
            ],
        ], $anim];

        $cta = ['cta', 'band', ['title' => 'Hungry for something fresh?', 'text' => 'Fill your basket, or ask us a question on Rezlify.', 'buttonLabel' => 'Shop fresh produce'], $anim];

        $story = ['about', 'split', [
            'title' => 'Our story',
            'text' => "[Tell customers who you are and where your produce comes from. Two or three short sentences are enough.]\n\n[Then say what makes it different, e.g. grown without chemicals, bought straight from farmers, or delivered the same day.]",
        ], $anim];

        $statement = ['about', 'statement', [
            'before' => 'We grow and sell ',
            'highlight' => '[what you are known for]',
            'after' => '. [Add one sentence on what every customer can count on.]',
        ], $anim];

        $contact = ['contact', 'find', ['title' => 'Find us', 'buttonLabel' => 'Chat on Rezlify', 'note' => 'We usually reply within the hour.'], $anim];

        return [
            ['key' => 'home', 'slug' => '', 'title' => 'Home', 'sections' => [$hero, $perks, $categories, $shop, $steps, $reviews, $cta]],
            ['key' => 'shop', 'slug' => 'shop', 'title' => 'Shop', 'sections' => [$shopAll, $cta]],
            ['key' => 'about', 'slug' => 'about', 'title' => 'Our story', 'sections' => [$story, $statement, $gallery, $reviews]],
            ['key' => 'faq', 'slug' => 'faq', 'title' => 'Questions', 'sections' => [$faq, $cta]],
            ['key' => 'contact', 'slug' => 'contact', 'title' => 'Contact', 'sections' => [$contact, $faq]],
        ];
    }

    /** Glow: a soft, clean website for skincare and cosmetics shops. Five pages, a hero with a promise, shop by concern, and a gentle story. */
    private static function forGlow(): array
    {
        $anim = ['animations' => true];

        $hero = ['hero', 'split', [
            'eyebrow' => '[Skincare] · [City]',
            'headline' => 'Skin that glows, naturally.',
            'intro' => '[One or two sentences, e.g. Gentle cleansers, serums and creams made for African skin, with ingredients you can pronounce.]',
            'primaryLabel' => 'Shop skincare',
            'secondaryLabel' => 'Chat on Rezlify',
            'badge' => '[Free delivery on orders over ₦30,000]',
            'photo' => '',
            'photos' => ['', '', ''],
            'items' => [
                ['tag' => '[New in]', 'title' => '[Meet the new serum.]', 'text' => '[Say what is new and who it is for.]', 'label' => 'Shop now', 'link' => '', 'photo' => ''],
                ['tag' => '[Gift set]', 'title' => '[A routine in a box.]', 'text' => '[Say what is in the set and the price.]', 'label' => 'See the set', 'link' => '', 'photo' => ''],
                ['tag' => '[Best sellers]', 'title' => '[What customers love most.]', 'text' => '[Say what they are and why.]', 'label' => 'Order now', 'link' => '', 'photo' => ''],
            ],
        ], $anim];

        $perks = ['stats', 'strip', ['items' => [
            ['icon' => 'smile', 'value' => 'Gentle on skin', 'label' => '[Say what you leave out, e.g. no harsh perfumes]'],
            ['icon' => 'gift', 'value' => 'Made in small batches', 'label' => '[Say where and how, e.g. made fresh in Akure]'],
            ['icon' => 'truck', 'value' => 'Fast delivery', 'label' => '[Say how fast, e.g. same day in Akure]'],
            ['icon' => 'chat', 'value' => 'Chat with us', 'label' => 'Ask anything on Rezlify before you order'],
        ]], $anim];

        $categories = ['categories', 'default', [
            'title' => 'Shop by concern',
            'intro' => '',
            'items' => array_map(fn ($n) => ['name' => "[Concern {$n}]", 'text' => '', 'photo' => ''], range(1, 5)),
        ], $anim];

        $shop = ['products', 'shop', [
            'title' => 'Our favourites',
            'intro' => 'Cleansers, serums, creams and more. Tap a product to see what is in it and how to use it.',
            'count' => 8,
        ], $anim];

        $shopAll = ['products', 'shop', [
            'title' => 'Everything we sell',
            'intro' => 'Search, or pick a concern. Delivery or pickup at checkout.',
            'count' => 60,
        ], $anim];

        $steps = ['steps', 'cards', [
            'title' => 'How it works',
            'items' => [
                ['icon' => 'cart', 'title' => 'Choose your products', 'text' => 'Pick what your skin needs. Ask us if you are not sure.'],
                ['icon' => 'gift', 'title' => 'Fast delivery', 'text' => '[Say how delivery works, e.g. Order before 2pm for same-day delivery.]'],
                ['icon' => 'phone', 'title' => 'We confirm', 'text' => 'We check your order and message you if anything is out of stock.'],
                ['icon' => 'smile', 'title' => 'Glow at your door', 'text' => '[Say where you deliver, and where to collect.]'],
            ],
        ], $anim];

        $reviews = ['reviews', 'cards', [
            'title' => 'What our customers say',
            'intro' => 'Kind words from people who use our products.',
            'items' => array_map(fn ($n) => ['name' => '[Customer name]', 'text' => '[A short, honest review from a real customer.]', 'role' => '[City]'], range(1, 3)),
        ], $anim];

        $gallery = ['gallery', 'mosaic', ['title' => 'Our work', 'intro' => '', 'items' => array_map(fn ($n) => ['title' => "[Photo {$n}]", 'photo' => ''], range(1, 6))], $anim];

        $faq = ['faq', 'list', [
            'title' => 'Good to know',
            'items' => [
                ['q' => 'Is it safe for sensitive skin?', 'a' => '[Your answer, e.g. Our products are gentle and patch-tested. Ask us if you have a skin condition.]'],
                ['q' => 'How long does delivery take?', 'a' => '[Your answer, e.g. Same day in Akure, 2 to 3 days elsewhere.]'],
                ['q' => 'Do you deliver?', 'a' => '[Your answer, e.g. Yes, across Akure. The fee depends on where you are.]'],
                ['q' => 'What if something is not right?', 'a' => '[Your answer, e.g. Tell us within a day and we will replace it or refund you.]'],
            ],
        ], $anim];

        $cta = ['cta', 'band', ['title' => 'Ready to glow?', 'text' => 'Choose your products, or ask us a question on Rezlify.', 'buttonLabel' => 'Shop skincare'], $anim];

        $story = ['about', 'split', [
            'title' => 'Our story',
            'text' => "[Tell customers who you are and why you started. Two or three short sentences are enough.]\n\n[Then say what makes it different, e.g. natural ingredients, made in small batches, or tested on real skin.]",
        ], $anim];

        $statement = ['about', 'statement', [
            'before' => 'We make and sell ',
            'highlight' => '[what you are known for]',
            'after' => '. [Add one sentence on what every customer can count on.]',
        ], $anim];

        $contact = ['contact', 'find', ['title' => 'Find us', 'buttonLabel' => 'Chat on Rezlify', 'note' => 'We usually reply within the hour.'], $anim];

        return [
            ['key' => 'home', 'slug' => '', 'title' => 'Home', 'sections' => [$hero, $perks, $categories, $shop, $steps, $reviews, $cta]],
            ['key' => 'shop', 'slug' => 'shop', 'title' => 'Shop', 'sections' => [$shopAll, $cta]],
            ['key' => 'about', 'slug' => 'about', 'title' => 'Our story', 'sections' => [$story, $statement, $gallery, $reviews]],
            ['key' => 'faq', 'slug' => 'faq', 'title' => 'Questions', 'sections' => [$faq, $cta]],
            ['key' => 'contact', 'slug' => 'contact', 'title' => 'Contact', 'sections' => [$contact, $faq]],
        ];
    }

    /** Salon: a booking-led website for hair, nails and makeup. Six pages, services with prices and times, and a booking panel with a day and a time. */
    private static function forSalon(): array
    {
        $anim = ['animations' => true];

        $hero = ['hero', 'bar', [
            'eyebrow' => '[Hair] · [Nails] · [Makeup] · [City]',
            'headline' => 'Look good. Book in a minute.',
            'intro' => '[One or two sentences, e.g. Braids, silk press, nails and bridal makeup in Akure. Pick a service, a day and a time, and we confirm.]',
            'primaryLabel' => 'Book now',
            'secondaryLabel' => 'See prices',
            'photo' => '',
            'photos' => ['', '', ''],
        ], $anim];

        $trust = ['stats', 'strip', ['items' => [
            ['icon' => 'clock', 'value' => 'On time', 'label' => 'We keep to your booked time'],
            ['icon' => 'sparkle', 'value' => 'Clean tools', 'label' => 'Cleaned after every client'],
            ['icon' => 'heart', 'value' => '[5+ years]', 'label' => 'Doing this every day'],
            ['icon' => 'chat', 'value' => 'Reply fast', 'label' => 'We answer on WhatsApp'],
        ]], $anim];

        $services = ['pricing', 'list', [
            'title' => 'Services and prices',
            'intro' => 'Tap Book on a service and choose your day and time.',
            'items' => [
                ['name' => 'Knotless braids', 'text' => 'About 4 hours', 'price' => '[₦35,000]'],
                ['name' => 'Silk press', 'text' => 'About 2 hours', 'price' => '[₦20,000]'],
                ['name' => 'Wash and blow-dry', 'text' => 'About 1 hour', 'price' => '[₦8,000]'],
                ['name' => 'Gel manicure', 'text' => 'About 1 hour', 'price' => '[₦10,000]'],
                ['name' => 'Full-face makeup', 'text' => 'About 1 hour 30 minutes', 'price' => '[₦25,000]'],
                ['name' => 'Bridal makeup', 'text' => 'About 3 hours. Ask us for a trial.', 'price' => '[From ₦80,000]'],
            ],
        ], $anim];

        $story = ['about', 'split', [
            'title' => 'About us',
            'text' => "[Tell people who you are and how you started. Two or three short sentences are enough.]\n\n[Then say what makes your salon different, e.g. trained stylists, a calm room, or products that are gentle on your hair.]",
        ], $anim];

        $statement = ['about', 'statement', [
            'before' => 'We care about ',
            'highlight' => '[what you are proud of]',
            'after' => '. [Add one sentence on what every client can count on.]',
        ], $anim];

        $team = ['team', 'cards', [
            'title' => 'Meet the team',
            'intro' => 'The people who will look after you.',
            'items' => array_map(fn ($n) => ['name' => '[Name]', 'role' => '[Hair, nails or makeup]', 'text' => '[One friendly line about them.]'], range(1, 3)),
        ], $anim];

        $steps = ['steps', 'cards', [
            'title' => 'How booking works',
            'items' => [
                ['icon' => 'cart', 'title' => 'Pick a service', 'text' => 'Choose what you want from the price list.'],
                ['icon' => 'clock', 'title' => 'Choose a day and time', 'text' => 'Tell us when suits you best.'],
                ['icon' => 'phone', 'title' => 'We confirm', 'text' => 'We call or message you to confirm your time.'],
                ['icon' => 'smile', 'title' => 'Come and relax', 'text' => '[Say where you are and what to bring.]'],
            ],
        ], $anim];

        $reviews = ['reviews', 'cards', [
            'title' => 'What clients say',
            'intro' => 'Real words from people we have looked after.',
            'items' => array_map(fn ($n) => ['name' => '[Client name]', 'text' => '[A short, honest review from a real client.]', 'role' => '[City]'], range(1, 3)),
        ], $anim];

        $gallery = ['gallery', 'grid', ['title' => 'Our work', 'intro' => '[@yoursalon]'], $anim];

        $faq = ['faq', 'list', [
            'title' => 'Good to know',
            'items' => [
                ['q' => 'How do I book?', 'a' => 'Pick a service, a day and a time on this page. We confirm with you.'],
                ['q' => 'Do I pay a deposit?', 'a' => '[Your answer, e.g. For braids and bridal makeup we ask for a deposit. Everything else, you pay after.]'],
                ['q' => 'What if I am late or need to move my time?', 'a' => '[Your answer, e.g. Tell us a day before and we will move it. After 20 minutes late we may need to rebook.]'],
            ],
        ], $anim];

        $booking = ['booking', 'form', [
            'title' => 'Book your visit',
            'intro' => 'Choose your service, day and time. We will confirm with you.',
            'buttonLabel' => 'Request this time',
            'thanks' => 'Thank you! We will confirm your time soon.',
            'services' => "Knotless braids\nSilk press\nWash and blow-dry\nGel manicure\nFull-face makeup\nBridal makeup",
            'opens' => '09:00',
            'closes' => '18:00',
        ], $anim];

        $contact = ['contact', 'find', ['title' => 'Find us', 'buttonLabel' => 'Chat with us', 'note' => 'We usually reply within the hour.'], $anim];

        return [
            ['key' => 'home', 'slug' => '', 'title' => 'Home', 'sections' => [$hero, $trust, $services, $team, $story, $reviews, $booking]],
            ['key' => 'services', 'slug' => 'services', 'title' => 'Services', 'sections' => [$services, $steps, $faq]],
            ['key' => 'gallery', 'slug' => 'gallery', 'title' => 'Our work', 'sections' => [$gallery, $reviews]],
            ['key' => 'about', 'slug' => 'about', 'title' => 'About', 'sections' => [$story, $statement, $team]],
            ['key' => 'book', 'slug' => 'book', 'title' => 'Book', 'sections' => [$booking, $contact, $faq]],
            ['key' => 'contact', 'slug' => 'contact', 'title' => 'Contact', 'sections' => [$contact, $faq]],
        ];
    }
}
