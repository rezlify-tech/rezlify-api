<?php

namespace App\Services\Hosting;

use App\Models\HostedSite;
use App\Support\Emails;
use DOMDocument;
use DOMXPath;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\ValidationException;

/**
 * Looks at a website before it goes live. The clear cases (asking for card or bank secrets, posing as a bank's
 * sign-in) are refused. Doubtful ones go live and are put in front of Rezlify with the visitors' reports.
 */
class Safety
{
    /** What no website here may ask a visitor to type. Matched against what a box is called. */
    private const SECRETS = [
        'card numbers' => '/card[\s_-]*(number|no\b|num\b)|\bcc-?(number|num)\b|\b(cvv2?|cvc2?|cc-csc)\b/i',
        'card or bank PINs' => '/\b(atm|card|transaction|bank|transfer)[\s_-]*pin\b|^pin$/i',
        'one-time codes' => '/\botp\b|one[\s_-]*time[\s_-]*(code|pass)/i',
        'BVN or NIN' => '/\b(bvn|nin)\b|bank verification number|national identi(ty|fication) number/i',
        'wallet recovery phrases' => '/(seed|recovery|secret)[\s_-]*phrase|private[\s_-]*key/i',
    ];

    private const POSED_AS = '/\b(gt ?bank|guaranty trust|access ?bank|zenith ?bank|first ?bank|firstmonie|uba|fidelity bank|union bank|wema|alat|stanbic|opay|palm ?pay|moniepoint|kuda|paystack|flutterwave|paypal|binance|facebook|instagram|whatsapp|google|gmail|microsoft|outlook|office ?365|apple|icloud|netflix|rezlify)\b/i';

    /** @return array{refused: list<string>, flags: list<string>} */
    public static function inspect(string $folder): array
    {
        $refused = [];
        $flags = [];
        $password = $telegram = $posing = false;

        foreach (File::allFiles($folder) as $file) {
            $kind = strtolower($file->getExtension());
            if (! in_array($kind, ['html', 'htm', 'js', 'mjs', 'svg'], true) || $file->getSize() > 3 * 1024 * 1024) {
                continue;
            }
            $body = File::get($file->getPathname());
            $telegram = $telegram || str_contains($body, 'api.telegram.org/bot');
            foreach (self::parts($body, in_array($kind, ['js', 'mjs'], true)) as $part) {
                $page = self::read($part);
                foreach ($page['boxes'] as $name) {
                    foreach (self::SECRETS as $what => $pattern) {
                        if (preg_match($pattern, $name)) {
                            $refused[$what] = $what;
                        }
                    }
                }
                if ($page['password']) {
                    $password = true;
                    if ($page['posts_away']) {
                        $refused['away'] = 'passwords that are sent to another server';
                    }
                }
                $posing = $posing || (bool) preg_match(self::POSED_AS, $page['headings']);

                if (preg_match('/\b(verify|update|unlock|confirm|reactivate|restore)\s+(your\s+)?(bank\s+)?(account|wallet|card|bvn)\b/i', $page['text'])) {
                    $flags['verify'] = 'Asks visitors to verify or unlock an account or card.';
                }
                if (preg_match('/double your (money|investment)|\b\d{1,3}\s?%\s+(daily|per day|weekly)\s+(returns?|profit|roi|interest)|guaranteed\s+(daily\s+|weekly\s+)?returns/i', $page['text'])) {
                    $flags['money'] = 'Promises returns on money.';
                }
            }
        }

        if ($password && $posing) {
            $refused['posing'] = 'a password on a page carrying another company\'s name';
        }
        if ($password && $telegram) {
            $refused['telegram'] = 'passwords that are sent to a chat app';
        }
        if ($password) {
            $flags['password'] = 'Has a password box.';
        }
        if ($telegram) {
            $flags['telegram'] = 'Sends messages to a Telegram bot.';
        }

        return ['refused' => array_values($refused), 'flags' => array_values($flags)];
    }

    /**
     * What to read as a page: the file itself, and any script that writes boxes onto one.
     *
     * @return list<string>
     */
    private static function parts(string $body, bool $script): array
    {
        preg_match_all('#<script\b[^>]*>(.*?)</script>#is', $script ? '' : $body, $inline);
        $parts = $script ? [] : [$body];
        foreach ($script ? [$body] : $inline[1] as $code) {
            if (stripos($code, '<input') !== false) {
                $parts[] = str_replace(['\\"', "\\'"], ['"', "'"], $code);
            }
        }

        return $parts;
    }

    /** Refuses the folder, and tells Rezlify, when it holds one of the clear cases. */
    public static function guard(HostedSite $site, string $folder): array
    {
        $found = self::inspect($folder);
        if ($found['refused']) {
            $what = implode(', ', $found['refused']);
            Emails::hostedSiteFlagged($site, "Publishing was refused: it asks for {$what}.", true);

            throw ValidationException::withMessages(['file' => "This website asks visitors for {$what}, so it cannot be published here. Take that out and try again. If this is a mistake, contact support."]);
        }

        return $found['flags'];
    }

    /** Puts a doubt on the admin's list, once: one that was read and dismissed does not come back. */
    public static function flag(HostedSite $site, string $doubt): bool
    {
        $report = $site->reports()->firstOrCreate(['reason' => 'Automatic check: '.$doubt]);
        if ($report->wasRecentlyCreated) {
            Emails::hostedSiteFlagged($site, $doubt, false);
        }

        return $report->wasRecentlyCreated;
    }

    /** @return array{boxes: list<string>, password: bool, posts_away: bool, headings: string, text: string} */
    private static function read(string $html): array
    {
        $found = ['boxes' => [], 'password' => false, 'posts_away' => false, 'headings' => '', 'text' => ''];
        $document = new DOMDocument;
        if (trim($html) === '' || ! @$document->loadHTML('<?xml encoding="utf-8">'.$html, LIBXML_NOWARNING | LIBXML_NOERROR)) {
            return $found;
        }
        $page = new DOMXPath($document);

        $typed = false;
        foreach ($page->query('//input|//textarea|//select') as $box) {
            $type = strtolower($box->getAttribute('type'));
            if (in_array($type, ['hidden', 'submit', 'button', 'checkbox', 'radio', 'reset', 'image', 'file'], true)) {
                continue;
            }
            $typed = true;
            $found['password'] = $found['password'] || $type === 'password';
            foreach (['name', 'id', 'placeholder', 'autocomplete', 'aria-label'] as $attribute) {
                if (($value = trim($box->getAttribute($attribute))) !== '') {
                    $found['boxes'][] = str_replace(['_', '-'], ' ', $value) === 'pin' ? 'pin' : str_replace('_', ' ', $value);
                }
            }
        }
        if ($typed) {
            foreach ($page->query('//label') as $label) {
                $found['boxes'][] = trim(preg_replace('/\s+/', ' ', $label->textContent));
            }
        }
        foreach ($page->query('//form[@action]') as $form) {
            if (preg_match('#^\s*(https?:)?//#i', $form->getAttribute('action'))) {
                $found['posts_away'] = true;
            }
        }
        foreach ($page->query('//title|//h1|//h2|//img/@alt') as $node) {
            $found['headings'] .= ' '.$node->textContent;
        }
        foreach ($page->query('//body//text()[not(ancestor::script) and not(ancestor::style)]') as $node) {
            $found['text'] .= ' '.$node->textContent;
        }
        $found['text'] = preg_replace('/\s+/', ' ', $found['text']);

        return $found;
    }
}
