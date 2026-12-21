<?php

namespace App\Support;

/** The five starting points. Each opens already filled in, so nobody starts from a blank page. */
class MailTemplates
{
    /** @return array<string, array{label: string, hint: string, subject: string, preheader: string, options: array, blocks: list<array>}> */
    public static function all(): array
    {
        $step = fn (string $title, string $text) => ['title' => $title, 'text' => $text];

        return [
            'books' => [
                'label' => 'Books',
                'hint' => 'Tell people about Rezlify Books, with a small book preview.',
                'subject' => 'Turn your sermon into a book',
                'preheader' => 'Upload the message and Rezlify writes the chapters.',
                'options' => ['header' => true],
                'blocks' => [
                    ['type' => 'heading', 'tag' => 'New in Books', 'text' => 'Turn your sermon into a book.'],
                    ['type' => 'text', 'text' => 'Upload the message, and Rezlify writes the chapters. You edit, add scripture, then share or sell it.'],
                    ['type' => 'button', 'label' => 'Start my book', 'url' => '/account/website/books'],
                    ['type' => 'book', 'title' => 'Your book title here', 'author' => 'By you', 'chapters' => "A word before the telling\nThe road to the hill\nWhat the cross says\nWalking it out"],
                    ['type' => 'steps', 'items' => [
                        $step('Upload or paste', 'An audio message or your text.'),
                        $step('Edit your chapters', 'AI helps on any chapter.'),
                        $step('Share or sell', 'One link, paid to your bank.'),
                    ]],
                ],
            ],
            'offer' => [
                'label' => 'Offer',
                'hint' => 'A deal or a deadline, with a highlighted box for the date.',
                'subject' => 'Publish your book this week',
                'preheader' => 'Finish the book you started and share it with one link.',
                'options' => ['header' => true],
                'blocks' => [
                    ['type' => 'heading', 'tag' => 'Limited offer', 'text' => 'Publish your book this week.'],
                    ['type' => 'text', 'text' => 'Finish the book you started and share it with a link people can read or buy.'],
                    ['type' => 'panel', 'label' => 'Offer ends', 'value' => 'Friday, 25 December'],
                    ['type' => 'button', 'label' => 'Claim the offer', 'url' => '/account/website/books'],
                ],
            ],
            'newsletter' => [
                'label' => 'Newsletter',
                'hint' => 'A monthly roundup with one featured story and short updates.',
                'subject' => 'What is new on Rezlify this month',
                'preheader' => 'Scripture in books, faster payouts and more.',
                'options' => ['header' => true],
                'blocks' => [
                    ['type' => 'heading', 'tag' => '', 'text' => 'What is new this month'],
                    ['type' => 'featured', 'tag' => 'Featured', 'title' => 'Add scripture to your book', 'text' => 'Type a reference and the verse appears in your chapter.', 'link_label' => 'Read more', 'url' => '/account/website/books'],
                    ['type' => 'list', 'items' => [
                        ['title' => 'Faster payouts', 'text' => 'Sales go straight to your bank account.', 'link_label' => 'View', 'url' => '/earnings'],
                        ['title' => 'Arrange my book', 'text' => 'Paste it once and get chapters.', 'link_label' => 'View', 'url' => '/account/website/books'],
                        ['title' => 'Cleaner printing', 'text' => 'Better PDFs with quotes and writing lines.', 'link_label' => 'View', 'url' => '/account/website/books'],
                    ]],
                ],
            ],
            'website' => [
                'label' => 'Website',
                'hint' => 'Promote the website builder, with a small preview of a site.',
                'subject' => 'Your own website, live in minutes',
                'preheader' => 'Books, sermons, galleries and a shop in one place.',
                'options' => ['header' => true],
                'blocks' => [
                    ['type' => 'heading', 'tag' => 'Your website', 'text' => 'Your own website, live in minutes.'],
                    ['type' => 'text', 'text' => 'Put your books, sermons, galleries and shop in one place that is yours.'],
                    ['type' => 'button', 'label' => 'Build my website', 'url' => '/account/website'],
                    ['type' => 'site', 'address' => 'yourname.rezlify.com', 'name' => 'Pastor Ada Johnson', 'tagline' => 'Messages, books and resources', 'tiles' => "Books | Read and buy\nGalleries | Photos\nShop | Products"],
                    ['type' => 'steps', 'items' => [
                        $step('Pick your address', 'Short and easy to share.'),
                        $step('Add what you offer', 'Books, galleries, products.'),
                        $step('Publish', 'Share one link everywhere.'),
                    ]],
                ],
            ],
            'note' => [
                'label' => 'Personal note',
                'hint' => 'Looks like a letter from you. No header and no big button.',
                'subject' => 'A quick note from Olumide',
                'preheader' => 'If you want a hand getting started, just reply.',
                'options' => ['header' => false, 'plain' => true],
                'blocks' => [
                    ['type' => 'text', 'strong' => true, 'text' => 'Hello {first_name},'],
                    ['type' => 'text', 'text' => 'I built a small tool this month that helps you turn a sermon into a book. If you have a message sitting in a notebook or a recording, it might help.'],
                    ['type' => 'text', 'text' => 'If you want a hand getting started, just reply to this email and I will help you myself.'],
                    ['type' => 'signature', 'name' => 'Olumide', 'role' => 'Founder, Rezlify'],
                ],
            ],
        ];
    }

    public static function find(string $key): ?array
    {
        return self::all()[$key] ?? null;
    }
}
