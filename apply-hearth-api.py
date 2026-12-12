#!/usr/bin/env python3
"""Adds the Hearth church design and its sample content. Safe to run twice. Run from the rezlify-api folder."""
import sys
from pathlib import Path

def put(path, guard, anchor, new, before=True):
    p = Path(path)
    s = p.read_text()
    if guard in s:
        print("already done " + path)
        return
    if anchor not in s:
        print(f"FAILED: {path}: could not find: {anchor[:70]!r}")
        sys.exit(1)
    s = s.replace(anchor, new + anchor if before else anchor + new, 1)
    p.write_text(s)
    print("changed " + path)

DESIGN = """        'hearth' => [
            'name' => 'Hearth',
            'category' => 'Church',
            'blurb' => 'Calm and modern, in light or dark with a soft film grain: a welcome beside two photos, start-here cards, messages to watch or listen to with thumbnails, events, ways to get involved, your pastors, giving and a prayer request form.',
            'accent' => '#8FB3E0',
            'mode' => 'dark',
            'sample_title' => 'Hearth Church',
            'sample_tagline' => 'Come as you are.',
        ],
"""
put("app/Support/SiteTemplates.php", "'hearth' => [", "        'anchor' => [\n", DESIGN)

STARTER = r"""    /**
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

        $photos = ['gallery', 'grid', ['title' => 'Photos', 'intro' => 'Moments from our services and events.', 'photos' => []], $anim];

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

        $visit = ['contact', 'visit', [
            'title' => 'Plan your visit',
            'buttonLabel' => 'Get directions',
            'note' => '',
        ], $anim];

        return [
            ['key' => 'home', 'slug' => '', 'title' => 'Home', 'sections' => [$hero, $start, $mission, $messages, $events, $involved, $pastors, $photos, $give, $prayer, $stories, $faq, $visit]],
            ['key' => 'about', 'slug' => 'about', 'title' => 'About', 'sections' => [$mission, $pastors, $stories, $faq]],
            ['key' => 'messages', 'slug' => 'messages', 'title' => 'Messages', 'sections' => [$messages]],
            ['key' => 'groups', 'slug' => 'get-involved', 'title' => 'Get involved', 'sections' => [$involved]],
            ['key' => 'events', 'slug' => 'events', 'title' => 'Events', 'sections' => [$events, $times]],
            ['key' => 'give', 'slug' => 'give', 'title' => 'Give', 'sections' => [$give, $faq]],
            ['key' => 'visit', 'slug' => 'visit', 'title' => 'Visit', 'sections' => [$times, $visit, $prayer]],
        ];
    }

"""
put("app/Support/SiteStarter.php", "private static function forHearth()", "    /** Grace: a warm, rounded church website. Seven pages. */\n", STARTER)
