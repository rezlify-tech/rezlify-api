<?php

namespace App\Support;

/**
 * Folio: the author website. It is built from the same sections as the church designs (books, reviews, signup, FAQ and so on),
 * with its own hero layouts and sample words for a writer. Four pages, filled with sample words the owner replaces or deletes.
 *
 * The first book on the shelf is the book the hero shows, so the owner keeps one list of books.
 */
trait FolioStarter
{
    private static function forFolio(): array
    {
        $anim = ['animations' => true];

        $hero = ['hero', 'book', [
            'eyebrow' => 'Author and teacher',
            'headlineStart' => 'Ada Obi',
            'headlineEnd' => '',
            'intro' => 'Practical books on faith, money and building something that lasts.',
            'primaryLabel' => 'Buy the book',
            'secondaryLabel' => 'Read a free sample',
            'photo' => '',
            'videoUrl' => '',
            'videoLabel' => 'Watch the welcome',
        ], $anim];

        $facts = ['services', 'facts', ['items' => [
            ['label' => 'Read', 'value' => 'Online, on any phone'],
            ['label' => 'Keep', 'value' => 'Download the PDF'],
            ['label' => 'Pay', 'value' => 'Securely, by Paystack'],
            ['label' => 'Start', 'value' => 'With a free sample'],
        ]], $anim];

        $books = ['books', 'shelf', [
            'title' => 'The books',
            'intro' => 'Read online, or download a copy to keep.',
            'items' => [
                ['title' => 'A Plan for the Year', 'series' => 'Purpose', 'text' => 'Ten short chapters to help you turn good intentions into a year you can look back on.', 'photo' => '', 'price' => '₦1,500', 'pages' => '96 pages', 'readUrl' => '', 'pdfUrl' => '', 'buyUrl' => ''],
                ['title' => 'Small Steps, Big Faith', 'series' => 'Faith', 'text' => 'A gentle guide to trusting God one step at a time.', 'photo' => '', 'price' => '₦1,000', 'pages' => '72 pages', 'readUrl' => '', 'pdfUrl' => '', 'buyUrl' => ''],
                ['title' => 'The Quiet Work', 'series' => 'Growth', 'text' => 'On the habits nobody applauds, and why they matter most.', 'photo' => '', 'price' => 'Free', 'pages' => '48 pages', 'readUrl' => '', 'pdfUrl' => '', 'buyUrl' => ''],
                ['title' => 'Money and Meaning', 'series' => 'Money', 'text' => 'A plain talk about earning, saving and giving well.', 'photo' => '', 'price' => '₦2,000', 'pages' => '120 pages', 'readUrl' => '', 'pdfUrl' => '', 'buyUrl' => ''],
            ],
        ], $anim];

        $inside = ['steps', 'list', [
            'title' => 'What is inside',
            'intro' => 'Short chapters you can finish in one sitting.',
            'items' => [
                ['icon' => '', 'title' => 'Start with what you have', 'text' => ''],
                ['icon' => '', 'title' => 'Write the year down', 'text' => ''],
                ['icon' => '', 'title' => 'Money is a tool', 'text' => ''],
                ['icon' => '', 'title' => 'Protect your time', 'text' => ''],
                ['icon' => '', 'title' => 'Choose your people', 'text' => ''],
                ['icon' => '', 'title' => 'Small steps, every week', 'text' => ''],
                ['icon' => '', 'title' => 'When it gets hard', 'text' => ''],
                ['icon' => '', 'title' => 'Finish the year well', 'text' => ''],
            ],
        ], $anim];

        $readers = ['reviews', 'cards', [
            'title' => 'What readers say',
            'items' => [
                ['name' => 'Reader name', 'text' => 'A short review from a reader, in their own words. Replace these with real ones, or delete this section.', 'role' => 'Lagos'],
                ['name' => 'Reader name', 'text' => 'Another short review about how the book helped them.', 'role' => 'Akure'],
                ['name' => 'Reader name', 'text' => 'A third short review. Real reviews on your books also show as stars on the shelf.', 'role' => 'Abuja'],
            ],
        ], $anim];

        $about = ['about', 'split', [
            'eyebrow' => 'About the author',
            'title' => 'Hello, I am Ada.',
            'text' => 'A short paragraph about you: who you are, what you write about and why. Readers like to know the person behind the book.',
            'byline' => '',
            'buttonLabel' => 'More about me',
            'photo' => '',
        ], $anim];

        $faq = ['faq', 'list', [
            'title' => 'Questions',
            'items' => [
                ['q' => 'How do I get a book?', 'a' => 'Tap Buy on the book, pay securely, and you can read it online straight away and download the PDF.'],
                ['q' => 'Can I read it on my phone?', 'a' => 'Yes. The online reader works on any phone, tablet or computer.'],
                ['q' => 'Can I try a book first?', 'a' => 'Many books have a free sample. Look for the Read a sample button.'],
            ],
        ], $anim];

        $signup = ['signup', 'split', [
            'title' => 'Get a free sample by email',
            'intro' => 'Join the list and we send you a free sample of the latest book, if it has one, then a note when there is a new book. Nothing else.',
            'buttonLabel' => 'Subscribe',
            'thanks' => 'Thank you. You are on the list.',
            'note' => 'We only use your email to share news about the books.',
        ], $anim];

        $banner = ['cta', 'banner', [
            'eyebrow' => 'Start reading',
            'title' => 'Your next book is one tap away.',
            'text' => 'Read a free sample, or get the whole book today.',
            'buttonLabel' => 'See the books',
        ], $anim];

        $social = ['social', 'pills', ['title' => 'Follow along', 'intro' => 'News, quotes and behind the scenes.'], $anim];

        $contact = ['contact', 'form', [
            'title' => 'Get in touch',
            'buttonLabel' => 'Send message',
            'note' => 'Questions about a book, an invitation to speak, or just hello.',
        ], $anim];

        return [
            ['key' => 'home', 'slug' => '', 'title' => 'Home', 'sections' => [$hero, $facts, $books, $inside, $readers, $about, $faq, $signup, $banner, $social]],
            ['key' => 'books', 'slug' => 'books', 'title' => 'Books', 'sections' => [$books, $faq, $signup]],
            ['key' => 'about', 'slug' => 'about', 'title' => 'About', 'sections' => [$about, $readers, $social]],
            ['key' => 'contact', 'slug' => 'contact', 'title' => 'Contact', 'sections' => [$contact, $signup]],
        ];
    }

    /** Quire: the shelf. A welcome, then the books in a row. The row is the shelf, so the home page has no second list of books. */
    private static function forQuire(): array
    {
        return self::foFamily(['hero', 'services', 'steps', 'reviews', 'about', 'faq', 'signup', 'cta', 'social'], 'shelf', 'Author and teacher');
    }

    /** Opus: one book, sold like a launch page. The latest book is the whole opening, then what is inside and what readers say. */
    private static function forOpus(): array
    {
        return self::foFamily(['hero', 'services', 'steps', 'reviews', 'books', 'about', 'faq', 'signup', 'cta'], 'launch', 'New book', 'More books');
    }

    /** Vellum: editorial, in paper tones. A welcome with a photo or video and numbered books, then a quieter page. */
    private static function forVellum(): array
    {
        return self::foFamily(['hero', 'about', 'steps', 'reviews', 'faq', 'signup', 'social'], 'editorial', 'Welcome');
    }

    /** Folio's pages with the home page rebuilt in a new order and opened with another hero layout. */
    private static function foFamily(array $order, string $hero, string $eyebrow, ?string $booksTitle = null): array
    {
        $pages = self::forFolio();
        foreach ($pages as &$page) {
            if ($page['key'] !== 'home') {
                continue;
            }
            $byType = [];
            foreach ($page['sections'] as $section) {
                $byType[$section[0]] ??= $section;
            }
            $byType['hero'][1] = $hero;
            $byType['hero'][2]['eyebrow'] = $eyebrow;
            if ($booksTitle !== null && isset($byType['books'])) {
                $byType['books'][2]['title'] = $booksTitle;
            }
            $page['sections'] = array_values(array_filter(array_map(fn (string $type) => $byType[$type] ?? null, $order)));
        }

        return $pages;
    }
}
