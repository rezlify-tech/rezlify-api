<?php

namespace App\Support;

/** What a new Orbit website starts with. Photos start empty; the owner adds their own or picks free ones. */
trait OrbitStarter
{
    /** Orbit: a calm, photo-led website for companies and tech businesses. */
    private static function forOrbit(): array
    {
        $anim = ['animations' => true];

        $hero = ['hero', 'slides', [
            'headline' => 'We turn ideas into software people enjoy using',
            'intro' => 'Websites and web apps, designed and built in [your city].',
            'primaryLabel' => 'Start a project',
            'secondaryLabel' => 'See what we do',
            'photos' => [],
            'items' => [['label' => 'Strategy'], ['label' => 'Design'], ['label' => 'Build']],
        ], ['animations' => true, 'slides' => true]];

        $cards = ['services', 'titled', [
            'title' => 'What we can do for you',
            'intro' => 'Pick the kind of work you need, or talk to us if you are not sure.',
            'items' => [
                ['name' => '[Product or service]', 'title' => "Web\napps", 'text' => 'Tools your team and customers use in the browser, on any phone or laptop.', 'photo' => '', 'link' => ''],
                ['name' => '[Product or service]', 'title' => "Mobile\napps", 'text' => 'Apps for Android and iPhone that stay easy to use.', 'photo' => '', 'link' => ''],
                ['name' => '[Product or service]', 'title' => "Online\nshops", 'text' => 'Show your products, take orders and get paid.', 'photo' => '', 'link' => ''],
            ],
        ], $anim];

        $logos = ['logos', 'strip', [
            'title' => 'Top organisations and products',
            'items' => array_fill(0, 4, ['name' => '', 'photo' => '']),
        ], $anim];

        $showcase = ['services', 'showcase', [
            'title' => 'We help you bring a difficult idea to life, one clear step at a time',
            'intro' => 'We plan it with you, design it, build it and stay with you after it goes live.',
            'items' => [
                ['name' => '[Your first product or project]', 'text' => 'Say what it does, who it is for and what it has changed for them.', 'photo' => '', 'shot' => '', 'link' => ''],
                ['name' => '[Your second product or project]', 'text' => 'Say what it does, who it is for and what it has changed for them.', 'photo' => '', 'shot' => '', 'link' => ''],
            ],
        ], $anim];

        $feature = ['about', 'feature', [
            'title' => 'The team you can rely on for your projects',
            'intro' => 'People who know how to get the work finished.',
            'heading' => 'Build web and mobile apps that can grow',
            'text' => 'One team takes your idea from the first sketch to the day your customers use it.',
            'buttonLabel' => 'See what we do',
            'photo' => '',
        ], $anim];

        $statement = ['text', 'statement', [
            'text' => 'We turn research into solutions, and craft thoughtful, unified brands, apps, websites, interfaces and systems.',
        ], $anim];

        $rows = ['about', 'rows', ['items' => [
            ['title' => 'Why should you redesign your website?', 'text' => 'A clear, fresh website helps people find you, trust you and get in touch.', 'photo' => '', 'label' => 'Read more', 'link' => '', 'pull' => 'A good website brings the right people to you, and gives them a reason to stay.'],
            ['title' => 'What can you sell online?', 'text' => 'Goods you deliver, services you book and files people download can all start on one page.', 'photo' => '', 'label' => 'Read more', 'link' => '', 'pull' => 'Start with one thing you can sell or book today, and grow from there.'],
        ]], $anim];

        $band = ['cta', 'photo', [
            'title' => "Have a project in mind?\nLet’s make it brilliant together.",
            'buttonLabel' => 'Contact us',
            'photo' => '',
            'items' => array_fill(0, 8, ['name' => '', 'photo' => '']),
        ], $anim];

        $talk = ['cta', 'centered', [
            'title' => "How can we work together?\nLet’s talk and see.",
            'text' => 'Tell us what you need and we will tell you what it takes.',
            'buttonLabel' => 'Contact us',
        ], $anim];

        $opening = ['about', 'intro', [
            'title' => 'We build software made for your business',
            'intro' => 'Designed around the way you work, so it stays easy to use as you grow.',
            'photo' => '',
        ], $anim];

        $lead = ['text', 'lead', [
            'text' => "We take care of the whole product, from shaping the idea to putting it in your customers’ hands.\n\nStart something new with us, or bring the project you already have and we will help you finish it.",
        ], $anim];

        $screens = ['about', 'screens', ['items' => [
            ['title' => 'Sell from your own page', 'text' => 'Put your products online, share one link and take orders.', 'photo' => '', 'label' => 'Talk to us', 'link' => ''],
            ['title' => 'Fill your next event', 'text' => 'Share one link, collect registrations and check guests in at the door.', 'photo' => '', 'label' => 'Ask us about events', 'link' => ''],
        ]], $anim];

        $signup = ['signup', 'footer', [
            'title' => 'Get our news by email',
            'buttonLabel' => 'Subscribe',
            'thanks' => 'Thank you. You are on the list.',
        ], $anim];

        $growing = ['about', 'intro', [
            'title' => 'We help your business grow with products people enjoy',
            'intro' => 'Whether you are starting from nothing or growing what you have.',
            'photo' => '',
        ], $anim];

        $steps = ['steps', 'photos', [
            'title' => 'How we work',
            'intro' => 'Four steps we follow on every project.',
            'items' => [
                ['title' => 'Understanding', 'text' => 'We listen first. Who your customers are, what slows you down and what success looks like.', 'points' => "Your customers\nThe problem\nWhat others offer\nYour budget and date", 'photo' => ''],
                ['title' => 'Designing', 'text' => 'You see the screens before anything is built, and we change them until they feel right.', 'points' => "Simple screens\nYour colours and logo\nPhone first", 'photo' => ''],
                ['title' => 'Developing', 'text' => 'We build in small pieces so you can try each one and tell us what to change.', 'points' => "Small releases\nTested on real phones\nSafe payments", 'photo' => ''],
                ['title' => 'Launching and looking after', 'text' => 'We put it live, watch how it is used and keep improving it with you.', 'points' => "Going live\nTraining your team\nFixes and updates", 'photo' => ''],
            ],
        ], $anim];

        $faq = ['faq', 'lift', [
            'title' => 'Frequently asked questions',
            'items' => [
                ['q' => 'What do you build?', 'a' => 'Websites, online shops and web and mobile apps.'],
                ['q' => 'How long does a project take?', 'a' => 'It depends on the size. We agree a date with you before we start.'],
                ['q' => 'I only have an idea. Can you help?', 'a' => 'Yes. The first step is turning it into a clear plan together.'],
                ['q' => 'Do you look after it after launch?', 'a' => '[Your answer, e.g. Yes, with fixes and updates.]'],
            ],
        ], $anim];

        $contact = ['contact', 'card', [
            'title' => 'Get in touch',
            'text' => 'Tell us what you want to build.',
            'buttonLabel' => 'Send message',
            'thanks' => 'Thank you. We will get back to you soon.',
            'photo' => '',
        ], $anim];

        return [
            ['key' => 'home', 'slug' => '', 'title' => 'Home', 'sections' => [$hero, $logos, $showcase, $feature, $statement, $rows, $band, $talk, $signup]],
            ['key' => 'what-we-do', 'slug' => 'what-we-do', 'title' => 'What we do', 'sections' => [$opening, $lead, $cards, $screens, $talk]],
            ['key' => 'how-we-work', 'slug' => 'how-we-work', 'title' => 'How we work', 'sections' => [$growing, $steps, $talk]],
            ['key' => 'contact', 'slug' => 'contact', 'title' => 'Contact us', 'menu' => false, 'sections' => [$contact, $faq, $talk]],
        ];
    }
}
