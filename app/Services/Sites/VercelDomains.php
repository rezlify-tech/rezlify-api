<?php

namespace App\Services\Sites;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * A business's own domain on the website's Vercel project (where every webpage is drawn).
 * Vercel issues the certificate once the DNS records point at it.
 *
 *   add()    adds the domain (and www., redirecting to it, for a bare domain)
 *   status() what DNS records to add, whether Vercel sees them, and whether it's working
 *   remove() takes it off the project
 */
class VercelDomains
{
    public function configured(): bool
    {
        return filled(config('services.vercel.token')) && filled(config('services.vercel.project_id'));
    }

    /**
     * @return array{ok: bool, message?: string}
     */
    public function add(string $domain): array
    {
        $res = $this->http()->post($this->project('/domains', 'v10'), ['name' => $domain]);
        if (! $res->successful() && ! $this->alreadyOnProject($res)) {
            return ['ok' => false, 'message' => $this->problem($res)];
        }

        if (self::isApex($domain)) {
            // www.example.com goes to example.com. Not fatal if it fails: the main domain still works.
            $www = $this->http()->post($this->project('/domains', 'v10'), ['name' => "www.{$domain}", 'redirect' => $domain, 'redirectStatusCode' => 308]);
            if (! $www->successful() && ! $this->alreadyOnProject($www)) {
                report(new \RuntimeException("Vercel: couldn't add www.{$domain}: ".$www->body()));
            }
        }

        return ['ok' => true];
    }

    public function remove(string $domain): void
    {
        foreach (self::isApex($domain) ? ["www.{$domain}", $domain] : [$domain] as $name) {
            $res = $this->http()->delete($this->project("/domains/{$name}", 'v9'));
            if (! $res->successful() && $res->status() !== 404) {
                report(new \RuntimeException("Vercel: couldn't remove {$name}: ".$res->body()));
            }
        }
    }

    /**
     * The records to add at their domain provider, and where things stand.
     *
     * @return array{connected: bool, records: list<array{type: string, name: string, value: string, purpose: string}>, error: ?string}
     */
    public function status(string $domain): array
    {
        $project = $this->http()->get($this->project("/domains/{$domain}", 'v9'));
        if ($project->status() === 404) {
            return ['connected' => false, 'records' => [], 'error' => 'missing'];
        }
        if (! $project->successful()) {
            return ['connected' => false, 'records' => [], 'error' => 'unavailable'];
        }

        $config = $this->http()->get("https://api.vercel.com/v6/domains/{$domain}/config", array_filter([
            'projectIdOrName' => config('services.vercel.project_id'),
            'teamId' => config('services.vercel.team_id'),
        ]));

        $records = [];
        $host = self::isApex($domain) ? '@' : self::hostPart($domain);
        if (self::isApex($domain)) {
            $ip = $this->recommended($config->json('recommendedIPv4') ?? [], '76.76.21.21');
            $records[] = ['type' => 'A', 'name' => '@', 'value' => is_array($ip) ? (string) ($ip[0] ?? '76.76.21.21') : (string) $ip, 'purpose' => 'Points your domain at your webpage'];
            $cname = $this->recommended($this->wwwConfig($domain)->json('recommendedCNAME') ?? [], 'cname.vercel-dns.com');
            $records[] = ['type' => 'CNAME', 'name' => 'www', 'value' => rtrim((string) $cname, '.'), 'purpose' => 'Sends www. to the same page'];
        } else {
            $cname = $this->recommended($config->json('recommendedCNAME') ?? [], 'cname.vercel-dns.com');
            $records[] = ['type' => 'CNAME', 'name' => $host, 'value' => rtrim((string) $cname, '.'), 'purpose' => 'Points this address at your webpage'];
        }

        // Domains used on another Vercel account need a TXT record to prove they're theirs.
        foreach ($project->json('verification') ?? [] as $v) {
            if (($v['type'] ?? null) === 'TXT') {
                $records[] = ['type' => 'TXT', 'name' => self::relative((string) $v['domain'], $domain), 'value' => (string) $v['value'], 'purpose' => 'Proves the domain is yours'];
            }
        }

        $verified = (bool) $project->json('verified');
        if (! $verified) {
            $check = $this->http()->post($this->project("/domains/{$domain}/verify", 'v9'));
            $verified = $check->successful() && (bool) $check->json('verified');
        }

        $connected = $verified && $config->successful() && $config->json('misconfigured') === false;

        return ['connected' => $connected, 'records' => $records, 'error' => null];
    }

    /* -------------------------------- helpers -------------------------------- */

    /** example.com, example.com.ng, example.co.uk: no subdomain in front. */
    public static function isApex(string $domain): bool
    {
        $parts = explode('.', $domain);
        $twoPartEnding = (bool) preg_match('/\.(com|org|net|gov|edu|co|ac|sch|mil|name)\.[a-z]{2}$/', $domain);

        return count($parts) === ($twoPartEnding ? 3 : 2);
    }

    /** shop.example.com → shop */
    private static function hostPart(string $domain): string
    {
        $parts = explode('.', $domain);
        $twoPartEnding = (bool) preg_match('/\.(com|org|net|gov|edu|co|ac|sch|mil|name)\.[a-z]{2}$/', $domain);

        return implode('.', array_slice($parts, 0, count($parts) - ($twoPartEnding ? 3 : 2)));
    }

    /** _vercel.example.com, for example.com → _vercel */
    private static function relative(string $name, string $domain): string
    {
        $apex = self::isApex($domain) ? $domain : implode('.', array_slice(explode('.', $domain), -(preg_match('/\.(com|org|net|gov|edu|co|ac|sch|mil|name)\.[a-z]{2}$/', $domain) ? 3 : 2)));

        return str_ends_with($name, ".{$apex}") ? substr($name, 0, -strlen(".{$apex}")) : $name;
    }

    private function wwwConfig(string $domain): Response
    {
        return $this->http()->get("https://api.vercel.com/v6/domains/www.{$domain}/config", array_filter([
            'projectIdOrName' => config('services.vercel.project_id'),
            'teamId' => config('services.vercel.team_id'),
        ]));
    }

    /** The top-ranked recommended value. */
    private function recommended(array $list, mixed $fallback): mixed
    {
        usort($list, fn ($a, $b) => ($a['rank'] ?? 99) <=> ($b['rank'] ?? 99));

        return $list[0]['value'] ?? $fallback;
    }

    private function alreadyOnProject(Response $res): bool
    {
        // Adding a domain the project already has is fine.
        return $res->status() === 409 && in_array($res->json('error.code'), ['domain_already_in_use_by_project', 'domain_already_exists'], true)
            && ! str_contains((string) $res->json('error.message'), 'another project');
    }

    private function problem(Response $res): string
    {
        $code = (string) $res->json('error.code');

        return match (true) {
            str_contains($code, 'already_in_use'), $code === 'domain_taken' => 'That domain is already connected to another website. Remove it there first, or contact support.',
            $code === 'invalid_domain', $code === 'forbidden_domain' => "That domain can't be used. Check it's spelt right.",
            default => "We couldn't connect that domain right now. Please try again in a few minutes.",
        };
    }

    private function project(string $path, string $version): string
    {
        $url = "https://api.vercel.com/{$version}/projects/".config('services.vercel.project_id').$path;
        $team = config('services.vercel.team_id');

        return $team ? $url.'?teamId='.urlencode($team) : $url;
    }

    private function http(): PendingRequest
    {
        return Http::withToken((string) config('services.vercel.token'))->acceptJson()->timeout(15);
    }
}
