<?php

namespace App\Support;

/** The kinds of short video the maker can write a script for, and what the writer must and must not do for each. */
class VideoKinds
{
    /** Seconds in all, and how many scenes that gives (the closing card takes three seconds of the total). */
    public const LENGTHS = [15 => 4, 30 => 6, 60 => 10];

    public const ALL = [
        'tip' => ['label' => 'Tip or how-to', 'rule' => 'Give useful, true, practical advice in plain words. Do not invent statistics or claims.'],
        'promo' => ['label' => 'Product or menu promo', 'rule' => 'Use only the products, prices, dates, places, phone numbers and offers written in the idea. Never invent any. If something is missing, leave it out. Make the product sound good without false claims.'],
        'announcement' => ['label' => 'Announcement or event invite', 'rule' => 'Use only the event name, date, time, place and details written in the idea. Never invent any. End by saying how to join or where to find out more, if the idea says.'],
        'testimony' => ['label' => 'Testimony or customer review', 'rule' => "Use only the facts and words the person gave. Never invent what happened or what anyone said. Keep the person's own voice."],
        'scripture' => ['label' => 'Scripture and encouragement', 'rule' => 'Choose one short, well-known Bible passage (one or two verses) that fits the idea and give only its reference in "reference", for example John 3:16. NEVER write out the verse: our system adds the King James text. Then write short, warm encouragement lines that follow from the verse.'],
        'quote' => ['label' => 'Quote or motivation', 'rule' => 'Write original, encouraging lines. Do not attribute quotes to real people and do not copy famous quotes.'],
        'story' => ['label' => 'Story', 'rule' => 'Tell a short story in the order it happens, one moment per scene, in simple vivid sentences. Keep to the idea; do not add graphic or harmful content.'],
        'excerpt' => ['label' => 'Book trailer or excerpt', 'rule' => "Use the author's own words. Pick the most gripping lines, split them into scenes and trim for length, but never change their meaning or add new content. Finish with the book's title and an invitation to read it."],
        'greeting' => ['label' => 'Birthday or greeting', 'rule' => 'Write a warm greeting in the voice of the sender, using only the names and details in the idea.'],
        'fact' => ['label' => 'Did you know', 'rule' => 'Use only well-known, true facts. If you are not sure a fact is true, leave it out. Never invent numbers.'],
    ];

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::ALL);
    }
}
