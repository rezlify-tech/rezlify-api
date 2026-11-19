<?php

namespace App\Support;

use Illuminate\Validation\Rule;

/**
 * What a customer fills in to book each trade. A tailor needs the garment, who it's for and
 * the fabric; a mechanic needs the car; a caterer needs the event and how many guests.
 *
 * Every form also has: what they need (note), photos, when, and how they'll meet (the artisan's
 * ways of working). Fields here are the extra, trade-specific questions.
 *
 * Field: key, label, type (select | text | number | textarea), required, options (select),
 * placeholder, min/max (number), hint, showIf ([otherKey => value]: only asked when that answer is given).
 * The website reads this through GET /api/shops/{slug}/booking-form, so it's the only copy.
 */
class BookingForms
{
    public const MAX_PHOTOS = 5;

    /** Defaults for each group; a trade can replace any part (see TRADES). */
    private const GROUPS = [
        'home-building' => [
            'note' => ['label' => 'What needs doing?', 'placeholder' => 'e.g. Two sockets in the sitting room stopped working and one sparks when I plug in.'],
            'photos' => 'Photos of the problem or the place (optional)',
            'when' => ['type' => 'date', 'label' => 'When do you want it done?'],
            'fields' => [
                ['key' => 'property', 'label' => 'Type of place', 'type' => 'select', 'required' => true, 'options' => ['Flat', 'House', 'Shop or office', 'Building site', 'Other']],
                ['key' => 'urgency', 'label' => 'How urgent is it?', 'type' => 'select', 'required' => true, 'options' => ['Emergency, today', 'This week', 'I can wait']],
            ],
        ],
        'vehicles' => [
            'note' => ['label' => "What's wrong?", 'placeholder' => 'e.g. The car makes a noise when I brake, and the AC is not cooling.'],
            'photos' => 'Photos or a picture of the dashboard warning (optional)',
            'when' => ['type' => 'date', 'label' => 'When can you bring it, or when do you need them?'],
            'fields' => [
                ['key' => 'vehicle', 'label' => 'Make and model', 'type' => 'text', 'required' => true, 'placeholder' => 'e.g. Toyota Corolla'],
                ['key' => 'year', 'label' => 'Year', 'type' => 'number', 'min' => 1970, 'max' => 2030, 'placeholder' => 'e.g. 2012'],
                ['key' => 'drivable', 'label' => 'Can it move?', 'type' => 'select', 'required' => true, 'options' => ['Yes, I can drive it there', "No, it can't move"]],
            ],
        ],
        'phones-appliances' => [
            'note' => ['label' => "What's wrong with it?", 'placeholder' => "e.g. The screen is cracked and it doesn't charge."],
            'photos' => 'Photos of the device or the fault (optional)',
            'when' => ['type' => 'date', 'label' => 'When can you bring it, or when do you need them?'],
            'fields' => [
                ['key' => 'device', 'label' => 'Device and model', 'type' => 'text', 'required' => true, 'placeholder' => 'e.g. iPhone 12, HP laptop, LG 43" TV'],
            ],
        ],
        'fashion' => [
            'note' => ['label' => 'Tell them what you want', 'placeholder' => 'e.g. Senator for my brother\'s wedding, long sleeves, slim fit.'],
            'photos' => 'Pictures of the style you want',
            'when' => ['type' => 'date', 'label' => 'When do you need it ready?'],
            'fields' => [],
        ],
        'beauty' => [
            'note' => ['label' => 'Anything they should know?', 'placeholder' => 'e.g. Low cut with a clean line-up.'],
            'photos' => 'Picture of the style you want (optional)',
            'when' => ['type' => 'datetime', 'label' => 'When?'],
            'fields' => [],
        ],
        'home-care' => [
            'note' => ['label' => 'What needs doing?', 'placeholder' => 'e.g. Deep clean of a 3-bedroom flat before we move in.'],
            'photos' => 'Photos of the place (optional)',
            'when' => ['type' => 'datetime', 'label' => 'When?'],
            'fields' => [
                ['key' => 'property', 'label' => 'Type of place', 'type' => 'select', 'required' => true, 'options' => ['Flat', 'House', 'Shop or office', 'Other']],
            ],
        ],
        'events-food' => [
            'note' => ['label' => 'Tell them about the event', 'placeholder' => "e.g. My mother's 60th birthday. Jollof, fried rice, small chops and drinks."],
            'photos' => 'Pictures of what you like (optional)',
            'when' => ['type' => 'date', 'label' => 'Event date'],
            'fields' => [
                ['key' => 'event', 'label' => 'Type of event', 'type' => 'select', 'required' => true, 'options' => ['Wedding', 'Birthday', 'Burial', 'Naming', 'Church or mosque', 'Office or company', 'Other']],
                ['key' => 'guests', 'label' => 'About how many guests?', 'type' => 'number', 'required' => true, 'min' => 1, 'max' => 5000, 'placeholder' => 'e.g. 150'],
                ['key' => 'venue', 'label' => 'Venue or area', 'type' => 'text', 'placeholder' => 'e.g. Dome Event Centre, Alagbaka'],
            ],
        ],
    ];

    /**
     * Extra questions (and other changes) for single trades. 'fields' here are added after the
     * group's; 'drop' leaves out group questions that don't fit.
     */
    private const TRADES = [
        'painter' => ['fields' => [
            ['key' => 'rooms', 'label' => 'How many rooms or areas?', 'type' => 'number', 'min' => 1, 'max' => 100, 'placeholder' => 'e.g. 3'],
            ['key' => 'paint', 'label' => 'Paint', 'type' => 'select', 'required' => true, 'options' => ["I'll buy the paint", 'The painter should get it']],
        ]],
        'tiler' => ['fields' => [
            ['key' => 'tiles', 'label' => 'Tiles', 'type' => 'select', 'required' => true, 'options' => ["I've bought the tiles", 'The tiler should get them']],
        ]],
        'tailor' => ['fields' => [
            ['key' => 'garment', 'label' => 'What should they sew?', 'type' => 'select', 'required' => true, 'options' => ['Agbada', 'Senator or kaftan', 'Buba and sokoto', 'Iro and buba', 'Gown', 'Skirt and blouse', 'Shirt', 'Trousers', 'Suit', 'Wedding dress', 'School uniform', 'Adjustment or repair', 'Other']],
            ['key' => 'for_whom', 'label' => "Who's it for?", 'type' => 'select', 'required' => true, 'options' => ['Man', 'Woman', 'Boy', 'Girl']],
            ['key' => 'how_many', 'label' => 'How many pieces?', 'type' => 'number', 'required' => true, 'min' => 1, 'max' => 200, 'placeholder' => 'e.g. 1'],
            ['key' => 'fabric', 'label' => 'Fabric', 'type' => 'select', 'required' => true, 'options' => ["I'll bring the fabric", 'The tailor should get it']],
            ['key' => 'measure', 'label' => 'Measurements', 'type' => 'select', 'required' => true, 'options' => ['Measure me', "I'll send my measurements"]],
            ['key' => 'measurements', 'label' => 'Your measurements', 'type' => 'textarea', 'required' => true, 'showIf' => ['measure' => "I'll send my measurements"], 'placeholder' => 'e.g. Chest 40, waist 34, shoulder 18, sleeve 25, trouser length 41 (inches)'],
        ]],
        'shoemaker' => [
            'photos' => 'Pictures of the shoe or the style you want',
            'fields' => [
                ['key' => 'job', 'label' => 'What do you need?', 'type' => 'select', 'required' => true, 'options' => ['New shoes made', 'Repair', 'Cleaning or polishing']],
                ['key' => 'size', 'label' => 'Shoe size', 'type' => 'text', 'placeholder' => 'e.g. 43'],
            ],
        ],
        'gele-beads' => [
            'when' => ['type' => 'datetime', 'label' => 'When?'],
            'fields' => [
                ['key' => 'occasion', 'label' => 'Occasion', 'type' => 'select', 'required' => true, 'options' => ['Wedding', 'Party', 'Church or mosque', 'Photoshoot', 'Other']],
                ['key' => 'people', 'label' => 'How many people?', 'type' => 'number', 'required' => true, 'min' => 1, 'max' => 100, 'placeholder' => 'e.g. 1'],
            ],
        ],
        'barber' => ['fields' => [
            ['key' => 'for_whom', 'label' => "Who's it for?", 'type' => 'select', 'required' => true, 'options' => ['Man', 'Boy', 'Man and boy(s)']],
            ['key' => 'style', 'label' => 'Style', 'type' => 'text', 'placeholder' => 'e.g. Low cut, fade, beard trim'],
        ]],
        'hairstylist' => ['fields' => [
            ['key' => 'style', 'label' => 'What do you want done?', 'type' => 'select', 'required' => true, 'options' => ['Braids', 'Cornrows', 'Weaving', 'Wig making or install', 'Relaxing', 'Natural hair', 'Locs', 'Other']],
            ['key' => 'for_whom', 'label' => "Who's it for?", 'type' => 'select', 'required' => true, 'options' => ['Woman', 'Girl', 'Man']],
            ['key' => 'hair', 'label' => 'Attachments / hair', 'type' => 'select', 'required' => true, 'options' => ["I'll bring them", 'The stylist should get them', 'Not needed']],
        ]],
        'makeup-artist' => ['fields' => [
            ['key' => 'occasion', 'label' => 'Occasion', 'type' => 'select', 'required' => true, 'options' => ['Wedding (bride)', 'Wedding (guest)', 'Party', 'Photoshoot', 'Birthday', 'Other']],
            ['key' => 'people', 'label' => 'How many faces?', 'type' => 'number', 'required' => true, 'min' => 1, 'max' => 50, 'placeholder' => 'e.g. 1'],
            ['key' => 'gele', 'label' => 'Gele tying too?', 'type' => 'select', 'options' => ['Yes', 'No']],
        ]],
        'cleaner' => ['fields' => [
            ['key' => 'cleaning', 'label' => 'Kind of cleaning', 'type' => 'select', 'required' => true, 'options' => ['Regular cleaning', 'Deep cleaning', 'After building work', 'Moving in or out']],
            ['key' => 'rooms', 'label' => 'How many rooms?', 'type' => 'number', 'min' => 1, 'max' => 100, 'placeholder' => 'e.g. 3'],
        ]],
        'gardener' => ['drop' => ['property']],
        'fumigation' => ['fields' => [
            ['key' => 'pests', 'label' => 'What pests?', 'type' => 'text', 'required' => true, 'placeholder' => 'e.g. Cockroaches and rats'],
        ]],
        'laundry' => [
            'drop' => ['property'],
            'when' => ['type' => 'date', 'label' => 'When do you want it picked up or dropped?'],
            'fields' => [
                ['key' => 'items', 'label' => 'About how many clothes?', 'type' => 'number', 'min' => 1, 'max' => 1000, 'placeholder' => 'e.g. 20'],
            ],
        ],
        'baker' => [
            'drop' => ['event', 'guests', 'venue'],
            'when' => ['type' => 'date', 'label' => 'When do you need it?'],
            'fields' => [
                ['key' => 'cake', 'label' => 'What do you want?', 'type' => 'select', 'required' => true, 'options' => ['Birthday cake', 'Wedding cake', 'Small chops or pastries', 'Bread', 'Other']],
            ],
        ],
    ];

    /**
     * The form for one trade.
     *
     * @return array{note: array, photos: array{label: string, max: int}, when: array{type: string, label: string}, fields: list<array>}
     */
    public static function for(string $trade): array
    {
        $info = Trades::find($trade);
        $group = self::GROUPS[$info['group'] ?? ''] ?? self::GROUPS['home-building'];
        $own = self::TRADES[$trade] ?? [];

        // Some trades skip group questions that don't fit them (a baker doesn't need the venue).
        $drop = $own['drop'] ?? [];
        $groupFields = array_values(array_filter($group['fields'], fn ($f) => ! in_array($f['key'], $drop, true)));

        return [
            'note' => $own['note'] ?? $group['note'],
            'photos' => ['label' => $own['photos'] ?? $group['photos'], 'max' => self::MAX_PHOTOS],
            'when' => $own['when'] ?? $group['when'],
            'fields' => array_values(array_merge($groupFields, $own['fields'] ?? [])),
        ];
    }

    /** Laravel validation rules for the trade's own answers (sent as details[key]). */
    public static function rules(string $trade, array $answers): array
    {
        $rules = ['details' => ['nullable', 'array']];
        foreach (self::for($trade)['fields'] as $f) {
            $asked = ! isset($f['showIf']) || collect($f['showIf'])->every(fn ($v, $k) => ($answers[$k] ?? null) === $v);
            $base = [($f['required'] ?? false) && $asked ? 'required' : 'nullable'];

            $rules["details.{$f['key']}"] = array_merge($base, match ($f['type']) {
                'select' => ['string', Rule::in($f['options'])],
                'number' => ['integer', 'min:'.($f['min'] ?? 0), 'max:'.($f['max'] ?? 100000)],
                'textarea' => ['string', 'max:1000'],
                default => ['string', 'max:120'],
            });
        }

        return $rules;
    }

    /** Labels for error messages: "details.garment" → "What should they sew?". */
    public static function attributes(string $trade): array
    {
        return collect(self::for($trade)['fields'])
            ->mapWithKeys(fn ($f) => ["details.{$f['key']}" => mb_strtolower(rtrim($f['label'], '?'))])
            ->all();
    }

    /**
     * The answers to keep, in form order, with their labels (so old bookings still read right
     * if the form changes later): [['key', 'label', 'value'], …]. Questions not asked are dropped.
     */
    public static function answers(string $trade, array $answers): array
    {
        $out = [];
        foreach (self::for($trade)['fields'] as $f) {
            $value = $answers[$f['key']] ?? null;
            if ($value === null || $value === '') {
                continue;
            }
            if (isset($f['showIf']) && ! collect($f['showIf'])->every(fn ($v, $k) => ($answers[$k] ?? null) === $v)) {
                continue;
            }
            $out[] = ['key' => $f['key'], 'label' => $f['label'], 'value' => $f['type'] === 'number' ? (int) $value : trim((string) $value)];
        }

        return $out;
    }
}
