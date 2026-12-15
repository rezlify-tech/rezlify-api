<?php

namespace App\Support;

/**
 * Shelf: the author website. Built from the same sections as the other Hearth designs (books, reviews, signup, FAQ and so on),
 * with its own hero, a trust strip, a best sellers grid and a "find your next book" block. Four pages filled with sample words
 * the owner replaces or deletes.
 *
 * The first list of books on a page is the shelf: the hero's covers and the "find your next book" block read from it, so the
 * owner keeps one list of books.
 */
trait ShelfStarter
{
    private static function forShelf(): array
    {
        $anim = ['animations' => true];

        $hero = ['hero', 'stack', [
            'eyebrow' => 'New release',
            'headlineStart' => 'Read the book that',
            'headlineEnd' => 'changes how you lead',
            'intro' => 'Practical lessons from twenty years of building teams. Pay securely and download it at once.',
            'primaryLabel' => 'Buy now',
            'secondaryLabel' => 'Read free sample',
            'photo' => '',
            'videoUrl' => '',
            'videoLabel' => '',
        ], $anim];

        $trust = ['services', 'trust', ['items' => [
            ['icon' => '', 'title' => 'Secure payment', 'text' => 'Cards and bank transfer'],
            ['icon' => '', 'title' => 'Instant download', 'text' => 'The PDF, once you have paid'],
            ['icon' => '', 'title' => 'Free sample', 'text' => 'Read before you buy'],
            ['icon' => '', 'title' => 'Discount codes', 'text' => 'Save on bundles'],
        ]], $anim];

        $items = [
            ['title' => 'Leading from the Middle', 'series' => 'Leadership', 'text' => 'How to lead a team when you are not the one at the top.', 'photo' => '', 'price' => '₦4,500', 'pages' => '120 pages', 'readUrl' => '', 'pdfUrl' => '', 'buyUrl' => ''],
            ['title' => 'The Quiet Team', 'series' => 'Teams', 'text' => 'On the habits nobody applauds, and why they matter most.', 'photo' => '', 'price' => '₦3,000', 'pages' => '96 pages', 'readUrl' => '', 'pdfUrl' => '', 'buyUrl' => ''],
            ['title' => 'First Hire', 'series' => 'Hiring', 'text' => 'A plain guide to choosing, training and keeping your first people.', 'photo' => '', 'price' => '₦3,000', 'pages' => '88 pages', 'readUrl' => '', 'pdfUrl' => '', 'buyUrl' => ''],
            ['title' => 'Ask Better', 'series' => 'Growth', 'text' => 'Better questions, better decisions, a better year.', 'photo' => '', 'price' => 'Free', 'pages' => '48 pages', 'readUrl' => '', 'pdfUrl' => '', 'buyUrl' => ''],
        ];

        $best = ['books', 'grid', [
            'title' => 'Best sellers',
            'intro' => 'The books readers pick up first.',
            'items' => $items,
        ], $anim];

        $favourites = ['books', 'showcase', [
            'title' => 'Find your next book here',
            'intro' => 'Short books on leadership, hiring and growing a small business. Read a free sample of any of them first.',
            'buttonLabel' => 'See all books',
        ], $anim];

        $bundle = ['cta', 'bundle', [
            'eyebrow' => 'Bundle',
            'title' => 'All the books, one price',
            'text' => 'Use your discount code at checkout to save on the whole set.',
            'buttonLabel' => 'See the books',
        ], $anim];

        $readers = ['reviews', 'cards', [
            'title' => 'What readers say',
            'items' => [
                ['name' => 'Reader name', 'text' => 'A short review from a reader, in their own words. Replace these with real ones, or delete this section.', 'role' => 'Lagos'],
                ['name' => 'Reader name', 'text' => 'Another short review about how the book helped them.', 'role' => 'Abuja'],
                ['name' => 'Reader name', 'text' => 'A third short review. Real reviews on your books also show as stars on each book.', 'role' => 'Akure'],
            ],
        ], $anim];

        $about = ['about', 'split', [
            'eyebrow' => 'About the author',
            'title' => 'Hello, I am Tunde.',
            'text' => 'A short paragraph about you: who you are, what you write about and why. Readers like to know the person behind the book.',
            'byline' => '',
            'buttonLabel' => 'More about me',
            'photo' => '',
        ], $anim];

        $faq = ['faq', 'list', [
            'title' => 'Questions',
            'items' => [
                ['q' => 'How do I get a book?', 'a' => 'Tap Buy on the book, pay securely, and download it straight away.'],
                ['q' => 'Can I try a book first?', 'a' => 'Yes. Tap Read free sample on a book to read its first chapters before you buy.'],
                ['q' => 'Can I read it on my phone?', 'a' => 'Yes. The online reader and the PDF both work on any phone, tablet or computer.'],
                ['q' => 'Do you have a discount code?', 'a' => 'Readers on the email list get codes first. Enter yours at checkout.'],
            ],
        ], $anim];

        $signup = ['signup', 'band', [
            'title' => 'Get a free chapter by email',
            'intro' => 'Join the list and we send you a free sample of the latest book, if it has one, then a note when there is a new book. Nothing else.',
            'buttonLabel' => 'Send it',
            'thanks' => 'Thank you. You are on the list.',
            'note' => 'We only use your email to share news about the books.',
        ], $anim];

        $social = ['social', 'pills', ['title' => 'Follow along', 'intro' => 'News, quotes and behind the scenes.'], $anim];

        $contact = ['contact', 'form', [
            'title' => 'Get in touch',
            'buttonLabel' => 'Send message',
            'note' => 'Questions about a book, an invitation to speak, or just hello.',
        ], $anim];

        $allBooks = ['books', 'grid', [
            'title' => 'All books',
            'intro' => 'Read a free sample, or get the whole book.',
            'items' => $items,
        ], $anim];

        return [
            ['key' => 'home', 'slug' => '', 'title' => 'Home', 'sections' => [$hero, $trust, $best, $favourites, $bundle, $readers, $about, $faq, $signup, $social]],
            ['key' => 'books', 'slug' => 'books', 'title' => 'Books', 'sections' => [$allBooks, $bundle, $faq, $signup]],
            ['key' => 'about', 'slug' => 'about', 'title' => 'About', 'sections' => [$about, $readers, $social]],
            ['key' => 'contact', 'slug' => 'contact', 'title' => 'Contact', 'sections' => [$contact, $signup]],
        ];
    }
}
