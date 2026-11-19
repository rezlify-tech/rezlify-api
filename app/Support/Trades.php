<?php

namespace App\Support;

/**
 * Everyone people can hire, grouped the way customers look for help. Two sides:
 *   artisan       hands-on work near you (barber, plumber, mechanic)
 *   professional  skilled work that can often be done from anywhere (designer, developer, HR)
 * Both use the same booking, payment, review and ranking flow.
 *
 * Each trade lists the ways it usually works (pre-ticked on the form; they can change them):
 *   home      "I come to you"         plumber, home makeup, cleaner
 *   walk_in   "Customers come to me"  barber's shop, salon, tailor
 *   drop_off  "Drop off and pick up"  phone repair, mechanic, shoemaker
 *   online    "Online, from anywhere" graphic designer, web developer, CV writer
 *
 * Slugs are stored on businesses and used for rankings: never rename one, only add.
 * The website keeps the same list in src/lib/trades.ts. Change both together.
 */
class Trades
{
    public const MODES = ['home', 'walk_in', 'drop_off', 'online'];

    public const SIDES = ['artisan', 'professional'];

    /**
     * Most services a business can offer: the main one plus this many more, from either side
     * (a tailor who also designs logos, a CAC agent who also writes business plans).
     */
    public const MAX_EXTRA = 4;

    public const GROUPS = [
        'home-building' => [
            'name' => 'Home repairs and building',
            'trades' => [
                'electrician' => ['Electrician', ['home']],
                'plumber' => ['Plumber', ['home']],
                'carpenter' => ['Carpenter', ['home', 'walk_in']],
                'mason' => ['Mason / bricklayer', ['home']],
                'painter' => ['Painter', ['home']],
                'tiler' => ['Tiler', ['home']],
                'pop-installer' => ['POP ceiling installer', ['home']],
                'welder' => ['Welder', ['home', 'walk_in']],
                'aluminium-glass' => ['Aluminium and glass', ['home', 'walk_in']],
                'solar-inverter' => ['Solar and inverter installer', ['home']],
                'ac-fridge' => ['AC and fridge technician', ['home', 'drop_off']],
            ],
        ],
        'phones-appliances' => [
            'name' => 'Phones and appliances',
            'trades' => [
                'phone-repair' => ['Phone repair', ['drop_off', 'walk_in']],
                'laptop-repair' => ['Laptop repair', ['drop_off', 'walk_in']],
                'appliance-repair' => ['TV and appliance repair', ['drop_off', 'home']],
                'generator-repair' => ['Generator repair', ['home', 'drop_off']],
            ],
        ],
        'fashion' => [
            'name' => 'Fashion',
            'trades' => [
                'tailor' => ['Tailor / fashion designer', ['walk_in', 'home']],
                'shoemaker' => ['Shoemaker / cobbler', ['walk_in', 'drop_off']],
                'gele-beads' => ['Gele and beads', ['home', 'walk_in']],
            ],
        ],
        'beauty' => [
            'name' => 'Beauty and grooming',
            'trades' => [
                'barber' => ['Barber', ['walk_in', 'home']],
                'hairstylist' => ['Hairstylist and braider', ['walk_in', 'home']],
                'makeup-artist' => ['Makeup artist', ['home', 'walk_in']],
                'nail-technician' => ['Nail technician', ['walk_in', 'home']],
                'lash-technician' => ['Lash technician', ['walk_in', 'home']],
            ],
        ],
        'home-care' => [
            'name' => 'Home care',
            'trades' => [
                'cleaner' => ['Cleaner', ['home']],
                'fumigation' => ['Fumigation and pest control', ['home']],
                'laundry' => ['Laundry and dry cleaning', ['drop_off', 'home']],
                'gardener' => ['Gardener', ['home']],
            ],
        ],
        'events-food' => [
            'name' => 'Events and food',
            'trades' => [
                'event-planner' => ['Event planner', ['home', 'walk_in']],
                'event-decorator' => ['Event decorator', ['home']],
                'caterer' => ['Caterer', ['home']],
                'private-chef' => ['Private chef', ['home']],
                'baker' => ['Baker', ['walk_in', 'home']],
            ],
        ],
        'vehicles' => [
            'name' => 'Vehicles',
            'trades' => [
                'auto-mechanic' => ['Auto mechanic', ['drop_off', 'home']],
                'auto-electrician' => ['Auto electrician', ['drop_off', 'home']],
                'panel-beater' => ['Panel beater', ['drop_off']],
                'vulcanizer' => ['Vulcanizer', ['walk_in', 'home']],
                'motorcycle-mechanic' => ['Motorcycle mechanic', ['drop_off']],
                'car-wash' => ['Car wash and detailing', ['walk_in', 'home']],
            ],
        ],

        /* ------------------------------ professionals ------------------------------ */

        'design-creative' => [
            'name' => 'Design and creative',
            'side' => 'professional',
            'trades' => [
                'graphic-designer' => ['Graphic designer', ['online']],
                'ui-ux-designer' => ['UI/UX designer', ['online']],
                'video-editor' => ['Video editor', ['online']],
                'animator' => ['Animator and motion designer', ['online']],
                'photographer' => ['Photographer', ['home', 'walk_in']],
                'videographer' => ['Videographer', ['home']],
                'ai-video-creator' => ['AI video creator', ['online']],
                'ai-content-creator' => ['AI image and content creator', ['online']],
            ],
        ],
        'tech' => [
            'name' => 'Tech and IT',
            'side' => 'professional',
            'trades' => [
                'web-developer' => ['Web developer', ['online']],
                'app-developer' => ['Mobile app developer', ['online']],
                'it-support' => ['IT support and networking', ['home', 'online']],
                'data-analyst' => ['Data analyst', ['online']],
                'cybersecurity' => ['Cybersecurity consultant', ['online']],
            ],
        ],
        'business' => [
            'name' => 'Business and marketing',
            'side' => 'professional',
            'trades' => [
                'hr-consultant' => ['HR consultant', ['online', 'walk_in']],
                'accountant' => ['Accountant and bookkeeper', ['online', 'walk_in']],
                'tax-consultant' => ['Tax consultant', ['online', 'walk_in']],
                'business-plan-writer' => ['Business plan writer', ['online']],
                'digital-marketer' => ['Digital marketer', ['online']],
                'social-media-manager' => ['Social media manager', ['online']],
            ],
        ],
        'legal-compliance' => [
            'name' => 'Legal and compliance',
            'side' => 'professional',
            'trades' => [
                'cac-agent' => ['Business registration (CAC)', ['online', 'walk_in']],
                'scuml-agent' => ['SCUML registration', ['online', 'walk_in']],
                'trademark-agent' => ['Trademark and patent registration', ['online', 'walk_in']],
                'nafdac-agent' => ['NAFDAC and SON registration', ['online', 'walk_in']],
                'compliance-consultant' => ['Compliance consultant', ['online', 'walk_in']],
                'company-secretary' => ['Company secretary', ['online', 'walk_in']],
            ],
        ],
        'writing' => [
            'name' => 'Writing and translation',
            'side' => 'professional',
            'trades' => [
                'copywriter' => ['Copywriter and content writer', ['online']],
                'cv-writer' => ['CV and cover letter writer', ['online']],
                'translator' => ['Translator', ['online']],
            ],
        ],
        'learning' => [
            'name' => 'Lessons and tutoring',
            'side' => 'professional',
            'trades' => [
                'home-tutor' => ['Home tutor', ['home', 'online']],
                'music-teacher' => ['Music teacher', ['home', 'walk_in', 'online']],
                'coding-teacher' => ['Coding teacher', ['online', 'walk_in']],
            ],
        ],
    ];

    /** @return list<string> every trade slug */
    public static function slugs(): array
    {
        return array_merge(...array_map(fn ($g) => array_keys($g['trades']), array_values(self::GROUPS)));
    }

    /** @return array{slug:string, name:string, group:string, groupName:string, side:string, modes:list<string>}|null */
    public static function find(?string $slug): ?array
    {
        foreach (self::GROUPS as $groupSlug => $group) {
            if ($slug !== null && isset($group['trades'][$slug])) {
                [$name, $modes] = $group['trades'][$slug];

                return ['slug' => $slug, 'name' => $name, 'group' => $groupSlug, 'groupName' => $group['name'], 'side' => $group['side'] ?? 'artisan', 'modes' => $modes];
            }
        }

        return null;
    }

    /** For the website: groups with their trades. */
    public static function catalog(): array
    {
        return array_map(
            fn ($slug, $g) => [
                'slug' => $slug,
                'name' => $g['name'],
                'side' => $g['side'] ?? 'artisan',
                'trades' => array_map(fn ($t, $info) => ['slug' => $t, 'name' => $info[0], 'modes' => $info[1]], array_keys($g['trades']), $g['trades']),
            ],
            array_keys(self::GROUPS),
            self::GROUPS,
        );
    }
}
