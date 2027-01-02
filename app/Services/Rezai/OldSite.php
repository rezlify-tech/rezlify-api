<?php

namespace App\Services\Rezai;

use Closure;
use DOMDocument;
use DOMXPath;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Reads the words of a person's present website: the page they give and a few of its other pages.
 * The address comes from a stranger, so only public web servers are ever contacted.
 */
class OldSite
{
    public const MARK = 'From their present website';

    private const LARGEST = 2_000_000;

    private const MORE_PAGES = 3;

    /** Set in tests: host name in, list of IPv4 addresses out. */
    public static ?Closure $resolver = null;

    /** @return array{host: string, words: string} */
    public static function read(string $address): array
    {
        $address = trim($address);
        if (! preg_match('#^[a-z][a-z0-9+.-]*://#i', $address)) {
            $address = 'https://'.$address;
        }
        [$url, $html] = self::fetch($address) ?? throw new RezaiProblem('We could not open that website. Check the address and try again.');
        $host = (string) parse_url($url, PHP_URL_HOST);
        [$words, $links] = self::words($html, $url);
        $pages = ["PAGE {$url}\n{$words}"];

        $wanted = array_slice(array_values(array_unique(array_filter($links, fn (string $link) => parse_url($link, PHP_URL_HOST) === $host
            && rtrim($link, '/') !== rtrim($url, '/')
            && preg_match('/about|service|contact|price|pricing|product|menu|team|faq/i', (string) parse_url($link, PHP_URL_PATH))))), 0, self::MORE_PAGES);
        foreach ($wanted as $link) {
            // One page that will not open does not spoil the rest.
            try {
                $more = self::fetch($link);
            } catch (RezaiProblem) {
                $more = null;
            }
            if ($more) {
                $words .= $text = self::words($more[1], $more[0])[0];
                $pages[] = "PAGE {$more[0]}\n{$text}";
            }
        }
        if (mb_strlen(trim($words)) < 80) {
            throw new RezaiProblem('We could not find words on that website. Attach a file or type the details instead.');
        }

        return ['host' => Str::after($host, 'www.'), 'words' => self::MARK." ({$host}):\n\n".implode("\n\n", $pages)];
    }

    /** @return array{0: string, 1: string}|null the address it ended at, and the page */
    private static function fetch(string $url): ?array
    {
        for ($hop = 0; $hop < 4; $hop++) {
            [$host, $port, $ip] = self::check($url);
            $options = ['allow_redirects' => false];
            if (defined('CURLOPT_RESOLVE')) {
                // Connect to the address that was just checked, whatever the name says a moment later.
                $options['curl'] = [
                    CURLOPT_RESOLVE => ["{$host}:{$port}:{$ip}"],
                    CURLOPT_PROXY => '',
                    CURLOPT_NOPROGRESS => false,
                    CURLOPT_PROGRESSFUNCTION => fn ($handle, $total, $got) => $got > self::LARGEST ? 1 : 0,
                ];
            }
            try {
                $res = Http::withOptions($options)->timeout(8)->connectTimeout(5)
                    ->withHeaders(['User-Agent' => 'RezlifyAI (+https://ai.rezlify.com)', 'Accept' => 'text/html'])->get($url);
            } catch (\Throwable) {
                return null;
            }
            if ($res->redirect() && $res->header('Location') !== '') {
                $url = self::absolute($res->header('Location'), $url);

                continue;
            }
            if (! $res->successful() || ! str_contains(strtolower($res->header('Content-Type')), 'html')) {
                return null;
            }

            return [$url, substr($res->body(), 0, self::LARGEST)];
        }

        return null;
    }

    /** @return array{0: string, 1: int, 2: string} host, port and a public address for it */
    private static function check(string $url): array
    {
        $bad = new RezaiProblem('Use the address of a public website, like yourname.com.');
        $part = parse_url($url);
        $scheme = strtolower($part['scheme'] ?? '');
        $host = strtolower($part['host'] ?? '');
        $port = $part['port'] ?? ($scheme === 'http' ? 80 : 443);
        if (! in_array($scheme, ['http', 'https'], true) || isset($part['user']) || isset($part['pass']) || ! in_array($port, [80, 443], true)
            || ! preg_match('/^([a-z0-9-]+\.)+([a-z]{2,}|xn--[a-z0-9-]+)$/', $host)) {
            throw $bad;
        }
        $found = self::$resolver ? (self::$resolver)($host) : (gethostbynamel($host) ?: []);
        if ($found === []) {
            throw new RezaiProblem('We could not find that website. Check the spelling.');
        }
        foreach ($found as $ip) {
            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE | FILTER_FLAG_GLOBAL_RANGE)) {
                throw $bad;
            }
        }

        return [$host, $port, $found[0]];
    }

    private static function absolute(string $link, string $from): string
    {
        $link = trim(Str::before($link, '#'));
        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $link)) {
            return $link;
        }
        $base = parse_url($from);
        $root = ($base['scheme'] ?? 'https').'://'.($base['host'] ?? '');
        if (str_starts_with($link, '//')) {
            return ($base['scheme'] ?? 'https').':'.$link;
        }
        if (str_starts_with($link, '/')) {
            return $root.$link;
        }

        return $root.preg_replace('#[^/]*$#', '', $base['path'] ?? '/').preg_replace('#^\./#', '', $link);
    }

    /** @return array{0: string, 1: list<string>} the words of a page, and where it links to */
    private static function words(string $html, string $url): array
    {
        $page = new DOMDocument;
        @$page->loadHTML('<?xml encoding="utf-8"?>'.mb_scrub($html), LIBXML_NOERROR | LIBXML_NOWARNING);
        $find = new DOMXPath($page);
        $links = $contacts = [];
        foreach ($find->query('//a[@href]') as $a) {
            $href = trim($a->getAttribute('href'));
            if (preg_match('#^(tel:|mailto:)|wa\.me/|api\.whatsapp\.com|(facebook|instagram|tiktok|twitter|x|linkedin|youtube)\.com/#i', $href)) {
                $contacts[] = $href;
            } elseif ($href !== '' && $href[0] !== '#') {
                $links[] = self::absolute($href, $url);
            }
        }
        $lines = [];
        foreach ($find->query('//title|//meta[@name="description"]/@content|//h1|//h2|//h3|//h4|//p|//li|//td|//address|//blockquote|//figcaption') as $node) {
            $lines[] = Str::squish($node->textContent);
        }
        // Pages built only of blocks still have their words in the body.
        if (mb_strlen(implode('', $lines)) < 200) {
            foreach ($find->query('//body//text()[not(ancestor::script) and not(ancestor::style) and not(ancestor::noscript)]') as $node) {
                $lines[] = Str::squish($node->textContent);
            }
        }
        $words = implode("\n", array_unique(array_filter([...$lines, ...array_unique($contacts)])));

        return [mb_substr($words, 0, 8000), $links];
    }
}
